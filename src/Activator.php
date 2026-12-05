<?php
/**
 * AEG Plugin Activator.
 *
 * Handles plugin activation: environment checks,
 * storage preparation, database tables, and version registration.
 *
 * Schema upgrades without re-activation: replacing the plugin files
 * (FTP / WinSCP upload, manual update) does not fire the activation
 * hook. maybeUpgrade() (hooked on admin_init) compares the stored
 * schema version (option aeg_db_version) with DB_VERSION and, when
 * they differ, runs the same idempotent dbDelta() pass once: missing
 * tables, columns and indexes are added; data is kept.
 *
 * @package AEG
 * @since   1.0.0-alpha2
 */

declare(strict_types=1);

namespace AEG;

use AEG\Support\Logger;

/**
 * Plugin activation handler.
 */
class Activator
{
    /**
     * Database schema version (option aeg_db_version).
     *
     * Bump whenever a table definition in schemaSql() changes, so that
     * sites updated by replacing files get the change on the next admin
     * request (maybeUpgrade()).
     *
     * 2 (1.0.0-alpha23): {prefix}aeg_dictionary is created by the plugin
     * (before, the Site Dictionary needed an existing table).
     */
    public const DB_VERSION = '2';

    /**
     * Option holding the installed schema version.
     */
    private const DB_VERSION_OPTION = 'aeg_db_version';

    /**
     * Runs during plugin activation.
     *
     * @return void
     */
    public static function activate(): void
    {
        self::checkEnvironment();

        Logger::prepareStorage();

        self::createTables();

        self::registerVersion();
        self::setActivationTimestamp();

        Logger::info('Plugin activated', ['version' => AEG_VERSION]);

        /**
         * Fires after AEG activation.
         */
        do_action('aeg_activated');
    }

    /**
     * Applies schema changes after the plugin files were replaced
     * without re-activation (admin_init).
     *
     * Cheap on every admin request: one autoloaded option read; the
     * dbDelta() pass runs only when the stored schema version differs
     * from DB_VERSION.
     *
     * @return void
     */
    public static function maybeUpgrade(): void
    {
        if ((string) get_option(self::DB_VERSION_OPTION, '') === self::DB_VERSION) {
            return;
        }

        self::createTables();
        self::registerVersion();

        Logger::info('Database schema upgraded', ['db_version' => self::DB_VERSION]);
    }

    /**
     * Dry run: the changes dbDelta() would make to the AEG tables,
     * without executing anything.
     *
     * Diagnostics, e.g. via WP-CLI before an upgrade:
     * wp eval 'print_r(\AEG\Activator::pendingSchemaChanges());'
     *
     * @return array<int|string, string> Empty when the tables match the definitions.
     */
    public static function pendingSchemaChanges(): array
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        return dbDelta(array_values(self::schemaSql()), false);
    }

    /**
     * Checks minimum environment requirements.
     *
     * @return void
     */
    private static function checkEnvironment(): void
    {
        if (version_compare(PHP_VERSION, '8.2', '<')) {
            deactivate_plugins(plugin_basename(AEG_PLUGIN_FILE));
            wp_die(
                'AEG requires PHP 8.2 or higher. Current version: ' . PHP_VERSION,
                'AEG Activation Error',
                ['back_link' => true]
            );
        }

        global $wp_version;

        if (version_compare($wp_version, '6.8', '<')) {
            deactivate_plugins(plugin_basename(AEG_PLUGIN_FILE));
            wp_die(
                'AEG requires WordPress 6.8 or higher. Current version: ' . esc_html($wp_version),
                'AEG Activation Error',
                ['back_link' => true]
            );
        }
    }

    /**
     * Creates or synchronizes the AEG database tables.
     *
     * Uses WordPress dbDelta() for idempotent table creation.
     * Foreign keys are not created; referential integrity
     * is maintained at the repository level.
     *
     * @return void
     */
    private static function createTables(): void
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $tables = self::schemaSql();

        foreach ($tables as $sql) {
            dbDelta($sql);
        }

        Logger::info('Database schema synchronized', ['tables' => array_keys($tables)]);
    }

    /**
     * CREATE TABLE statements of all AEG tables, keyed by table name.
     *
     * Tables (ARCHITECTURE §8):
     * - {prefix}aeg_entities      Global entity registry.
     * - {prefix}aeg_relations     Entity-to-Entity links (Knowledge Graph).
     * - {prefix}aeg_entity_links  Post-to-Entity attribution.
     * - {prefix}aeg_logs          Platform logging (ARCHITECTURE compliance).
     * - {prefix}aeg_settings      Platform settings storage.
     * - {prefix}aeg_dictionary    Site Dictionary (M10.6).
     *
     * A definition must match the existing table column for column and
     * index for index: dbDelta() alters an existing table to match it.
     *
     * @return array<string, string>
     */
    private static function schemaSql(): array
    {
        global $wpdb;

        $charsetCollate = $wpdb->get_charset_collate();
        $tables         = [];

        /*
         * wp_aeg_entities — global entity registry.
         */
        $entitiesTable = $wpdb->prefix . 'aeg_entities';
        $tables[$entitiesTable] = "CREATE TABLE {$entitiesTable} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            entity_type VARCHAR(64) NOT NULL,
            name VARCHAR(255) NOT NULL,
            normalized_name VARCHAR(255) NOT NULL,
            slug VARCHAR(255) NOT NULL,
            description TEXT NULL,
            same_as LONGTEXT NULL,
            metadata LONGTEXT NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'detected',
            merged_into_entity_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY entity_identity (normalized_name, entity_type),
            KEY entity_type (entity_type),
            KEY status (status),
            KEY merged_into_entity_id (merged_into_entity_id)
        ) {$charsetCollate};";

        /*
         * wp_aeg_relations — Entity-to-Entity links (Knowledge Graph).
         */
        $relationsTable = $wpdb->prefix . 'aeg_relations';
        $tables[$relationsTable] = "CREATE TABLE {$relationsTable} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_entity_id BIGINT UNSIGNED NOT NULL,
            relation_type VARCHAR(100) NOT NULL,
            target_entity_id BIGINT UNSIGNED NOT NULL,
            confidence DECIMAL(3,2) NULL,
            source VARCHAR(32) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY relation_unique (source_entity_id, relation_type, target_entity_id),
            KEY source_entity_id (source_entity_id),
            KEY target_entity_id (target_entity_id),
            KEY relation_type (relation_type)
        ) {$charsetCollate};";

        /*
         * wp_aeg_entity_links — Post-to-Entity attribution.
         */
        $linksTable = $wpdb->prefix . 'aeg_entity_links';
        $tables[$linksTable] = "CREATE TABLE {$linksTable} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NOT NULL,
            entity_id BIGINT UNSIGNED NOT NULL,
            context VARCHAR(32) NOT NULL,
            confidence DECIMAL(3,2) NULL,
            source VARCHAR(32) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY link_unique (post_id, entity_id, context),
            KEY post_id (post_id),
            KEY entity_id (entity_id),
            KEY context (context),
            KEY entity_context (entity_id, context)
        ) {$charsetCollate};";

        /*
         * wp_aeg_logs — Platform logging (ARCHITECTURE §8 compliance).
         * Note: Current Logger.php writes to files, but table is created
         * for architectural completeness and future DB-logging support.
         */
        $logsTable = $wpdb->prefix . 'aeg_logs';
        $tables[$logsTable] = "CREATE TABLE {$logsTable} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            level VARCHAR(16) NOT NULL,
            message TEXT NOT NULL,
            context LONGTEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY level (level),
            KEY created_at (created_at)
        ) {$charsetCollate};";

        /*
         * wp_aeg_settings — Platform settings storage (ARCHITECTURE §8 compliance).
         */
        $settingsTable = $wpdb->prefix . 'aeg_settings';
        $tables[$settingsTable] = "CREATE TABLE {$settingsTable} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            setting_key VARCHAR(100) NOT NULL,
            setting_value LONGTEXT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY setting_key_unique (setting_key)
        ) {$charsetCollate};";

        /*
         * wp_aeg_dictionary — Site Dictionary (M10.6, DictionaryRepository).
         * Matches the table in production (SVU.by, 2026-11-09): signed
         * BIGINT id (unlike the other AEG tables), index names as is.
         */
        $dictionaryTable = $wpdb->prefix . 'aeg_dictionary';
        $tables[$dictionaryTable] = "CREATE TABLE {$dictionaryTable} (
            id bigint NOT NULL AUTO_INCREMENT,
            entity_type varchar(50) NOT NULL,
            canonical varchar(255) NOT NULL,
            variants longtext NULL,
            description text NULL,
            same_as longtext NULL,
            properties longtext NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY entity_type_canonical (entity_type,canonical),
            KEY entity_type (entity_type),
            KEY status (status)
        ) {$charsetCollate};";

        return $tables;
    }

    /**
     * Registers the current plugin and schema versions.
     *
     * @return void
     */
    private static function registerVersion(): void
    {
        update_option('aeg_version', AEG_VERSION);
        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    /**
     * Records the activation timestamp.
     *
     * @return void
     */
    private static function setActivationTimestamp(): void
    {
        if (! get_option('aeg_activated_at')) {
            update_option('aeg_activated_at', current_time('mysql'));
        }
    }
}
