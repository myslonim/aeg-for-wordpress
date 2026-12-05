<?php
/**
 * AEG Logger.
 *
 * Centralized logging API for the AEG platform.
 * Writes to wp-content/uploads/aeg-logs/.
 * The log directory is protected from direct web access.
 *
 * alpha26: the file names carry a random part of the site
 * (aeg-YYYY-MM-DD-<24 hex>.log, option aeg_log_token). index.php and
 * .htaccess keep working on Apache, but nginx without Apache ignores
 * .htaccess, and a name made of the date alone could be guessed and
 * opened. Files written before alpha26 are renamed once (secureExisting()).
 *
 * @package AEG
 * @since   1.0.0-alpha2
 */

declare(strict_types=1);

/*
 * Justified exception (SECURITY-AUDIT.md §8): the plugin writes its own log files in
 * uploads/aeg-logs (append with LOCK_EX, old file names renamed, index.php / .htaccess / web.config guards).
 * WP_Filesystem may ask for FTP credentials and cannot append, so it does not fit a log.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.WP.AlternativeFunctions.rename_rename

namespace AEG\Support;

/**
 * Writes log entries with level gating and protected storage.
 */
final class Logger
{
    public const LEVEL_DEBUG   = 'debug';
    public const LEVEL_INFO    = 'info';
    public const LEVEL_WARNING = 'warning';
    public const LEVEL_ERROR   = 'error';

    /**
     * Ordered level weights.
     *
     * @var array<string, int>
     */
    private const LEVELS = [
        self::LEVEL_DEBUG   => 0,
        self::LEVEL_INFO    => 1,
        self::LEVEL_WARNING => 2,
        self::LEVEL_ERROR   => 3,
    ];

    /**
     * Whether the log storage failed during the current request.
     *
     * @var bool
     */
    private static bool $storageFailed = false;

    /**
     * alpha26: option holding the random part of the log file names.
     */
    public const TOKEN_OPTION = 'aeg_log_token';

    /**
     * Random part of the log file names (one request).
     *
     * @var string
     */
    private static string $token = '';

    /**
     * Whether this request created the token (legacy files to rename).
     *
     * @var bool
     */
    private static bool $tokenCreated = false;

    /**
     * Logs a debug message.
     *
     * @param string               $message Log message.
     * @param array<string, mixed> $context Optional context data.
     *
     * @return void
     */
    public static function debug(string $message, array $context = []): void
    {
        self::write(self::LEVEL_DEBUG, $message, $context);
    }

    /**
     * Logs an informational message.
     *
     * @param string               $message Log message.
     * @param array<string, mixed> $context Optional context data.
     *
     * @return void
     */
    public static function info(string $message, array $context = []): void
    {
        self::write(self::LEVEL_INFO, $message, $context);
    }

    /**
     * Logs a warning message.
     *
     * @param string               $message Log message.
     * @param array<string, mixed> $context Optional context data.
     *
     * @return void
     */
    public static function warning(string $message, array $context = []): void
    {
        self::write(self::LEVEL_WARNING, $message, $context);
    }

    /**
     * Logs an error message.
     *
     * @param string               $message Log message.
     * @param array<string, mixed> $context Optional context data.
     *
     * @return void
     */
    public static function error(string $message, array $context = []): void
    {
        self::write(self::LEVEL_ERROR, $message, $context);
    }

    /**
     * Prepares and protects the log storage directory.
     * Called during plugin activation.
     *
     * @return void
     */
    public static function prepareStorage(): void
    {
        self::ensureStorage();
    }

    /**
     * alpha26: give the log files their random part once (admin_init).
     *
     * Creates the token on the first call and renames the files written
     * before alpha26 (aeg-YYYY-MM-DD.log → aeg-YYYY-MM-DD-<token>.log).
     * Later calls only read the (autoloaded) option.
     *
     * @return void
     */
    public static function secureExisting(): void
    {
        self::token();

        if (self::$tokenCreated) {
            self::$tokenCreated = false;
            self::renameLegacyFiles();
        }
    }

    /**
     * Reports whether the log storage is writable.
     *
     * @return bool
     */
    public static function isStorageAvailable(): bool
    {
        return ! self::$storageFailed;
    }

    /**
     * Writes a log entry when the level is enabled.
     *
     * Write failures are handled explicitly: the storage is marked
     * unavailable and further write attempts are skipped for the request.
     *
     * @param string               $level   Log level.
     * @param string               $message Log message.
     * @param array<string, mixed> $context Optional context data.
     *
     * @return void
     */
    private static function write(string $level, string $message, array $context): void
    {
        if (self::$storageFailed || ! self::isLevelEnabled($level)) {
            return;
        }

        self::ensureStorage();

        if (self::$storageFailed) {
            return;
        }

        $line = sprintf(
            "[%s] [AEG] [%s] %s%s\n",
            current_time('mysql'),
            strtoupper($level),
            $message,
            $context !== []
                ? ' ' . wp_json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : ''
        );

        $bytes = file_put_contents(self::getLogFilePath(), $line, FILE_APPEND | LOCK_EX);

        if ($bytes === false) {
            self::$storageFailed = true;
        }
    }

    /**
     * Checks whether a level passes the minimum threshold.
     *
     * @param string $level Log level.
     *
     * @return bool
     */
    private static function isLevelEnabled(string $level): bool
    {
        return self::LEVELS[$level] >= self::LEVELS[self::getMinimumLevel()];
    }

    /**
     * Returns the minimum enabled level.
     *
     * AEG_DEBUG = true  → debug (full logging).
     * AEG_DEBUG = false → error only (release mode).
     *
     * @return string
     */
    private static function getMinimumLevel(): string
    {
        if (defined('AEG_LOG_LEVEL') && isset(self::LEVELS[AEG_LOG_LEVEL])) {
            return AEG_LOG_LEVEL;
        }

        return (defined('AEG_DEBUG') && AEG_DEBUG)
            ? self::LEVEL_DEBUG
            : self::LEVEL_ERROR;
    }

    /**
     * Builds the current log file path.
     *
     * @return string
     */
    private static function getLogFilePath(): string
    {
        $prefix  = defined('AEG_LOG_PREFIX') ? AEG_LOG_PREFIX : 'aeg-';
        $uploads = wp_get_upload_dir();

        return trailingslashit($uploads['basedir'])
            . 'aeg-logs/'
            . $prefix
            . gmdate('Y-m-d')
            . '-' . self::token()
            . '.log';
    }

    /**
     * alpha26: random part of the log file names, created once per site
     * (24 hex characters, autoloaded option — no extra query per request).
     *
     * @return string
     */
    private static function token(): string
    {
        if (self::$token !== '') {
            return self::$token;
        }

        $token = (string) get_option(self::TOKEN_OPTION, '');

        if (1 !== preg_match('/^[a-f0-9]{24}$/', $token)) {
            try {
                $token = bin2hex(random_bytes(12));
            } catch (\Throwable $e) {
                $token = substr(md5(uniqid('', true)), 0, 24);
            }

            update_option(self::TOKEN_OPTION, $token, true);
            self::$tokenCreated = true;
        }

        self::$token = $token;

        return $token;
    }

    /**
     * alpha26: rename the files written before alpha26 (date-only names)
     * to names with the random part.
     *
     * @return void
     */
    private static function renameLegacyFiles(): void
    {
        $prefix  = defined('AEG_LOG_PREFIX') ? AEG_LOG_PREFIX : 'aeg-';
        $uploads = wp_get_upload_dir();
        $dir     = trailingslashit((string) ($uploads['basedir'] ?? '')) . 'aeg-logs';

        if (! is_dir($dir) || ! is_writable($dir)) {
            return;
        }

        $files = glob($dir . '/' . $prefix . '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].log');

        foreach (is_array($files) ? $files : [] as $file) {
            if (is_file($file) && is_writable($file)) {
                rename($file, substr($file, 0, -4) . '-' . self::$token . '.log');
            }
        }
    }

    /**
     * Creates and protects the log directory.
     *
     * @return void
     */
    private static function ensureStorage(): void
    {
        $dir = dirname(self::getLogFilePath());

        if (! is_dir($dir) && ! wp_mkdir_p($dir)) {
            self::$storageFailed = true;

            return;
        }

        self::protectDirectory($dir);

        // alpha26: the first write after the update also renames older files.
        if (self::$tokenCreated) {
            self::$tokenCreated = false;
            self::renameLegacyFiles();
        }
    }

    /**
     * Protects the log directory from direct web access.
     *
     * Creates index.php and .htaccess (Apache); on IIS additionally
     * creates web.config blocking .log files.
     *
     * @param string $dir Absolute directory path.
     *
     * @return void
     */
    private static function protectDirectory(string $dir): void
    {
        if (! file_exists($dir . '/index.php')) {
            file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }

        if (! file_exists($dir . '/.htaccess')) {
            $htaccess = "Options -Indexes\n"
                . "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";

            file_put_contents($dir . '/.htaccess', $htaccess);
        }

        if (self::isIis() && ! file_exists($dir . '/web.config')) {
            $webConfig = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
                . "<configuration>\n"
                . "    <system.webServer>\n"
                . "        <security>\n"
                . "            <requestFiltering>\n"
                . "                <fileExtensions>\n"
                . "                    <add fileExtension=\".log\" allowed=\"false\" />\n"
                . "                </fileExtensions>\n"
                . "            </requestFiltering>\n"
                . "        </security>\n"
                . "    </system.webServer>\n"
                . "</configuration>\n";

            file_put_contents($dir . '/web.config', $webConfig);
        }
    }

    /**
     * Detects an IIS web server.
     *
     * @return bool
     */
    private static function isIis(): bool
    {
        $serverSoftware = isset($_SERVER['SERVER_SOFTWARE'])
            ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE']))
            : '';

        return stripos($serverSoftware, 'iis') !== false;
    }
}
