<?php
declare(strict_types=1);

namespace AEG\Diagnostics;

use AEG\Support\Logger;

/**
 * Outputs WordPress environment diagnostics.
 */
final class EnvironmentDebugger
{
    /**
     * Dump environment diagnostics through AEG Logger.
     *
     * @return void
     */
    public static function dump(): void
    {
        global $wpdb;

        $environment = [
            'wordpress'           => get_bloginfo('version'),
            'php'                 => PHP_VERSION,
            'database'            => $wpdb->db_version(),
            'server'              => isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : 'unknown',
            'site_url'            => get_site_url(),
            'home_url'            => get_home_url(),
            'language'            => get_locale(),
            'timezone'            => wp_timezone_string() ?: 'UTC',
            'permalink_structure' => get_option('permalink_structure') ?: '(default)',
            'memory_limit'        => ini_get('memory_limit'),
            'max_execution_time'  => ini_get('max_execution_time'),
            'https'               => is_ssl(),
            'multisite'           => is_multisite(),
            'wp_debug'            => defined('WP_DEBUG') && WP_DEBUG,
            'aeg_debug'           => defined('AEG_DEBUG') && AEG_DEBUG,
        ];

        Logger::debug('Environment diagnostics', $environment);
    }
} 