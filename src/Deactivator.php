<?php
/**
 * AEG Plugin Deactivator.
 *
 * Handles plugin deactivation: cache cleanup
 * and scheduled event removal.
 *
 * @package AEG
 * @since   1.0.0-alpha1
 */

declare(strict_types=1);

/*
 * Justified exceptions (SECURITY-AUDIT.md §8), checked by hand:
 * - direct queries: the plugin's own aeg_* tables and set-based reads of core tables that the
 *   WordPress API cannot express; results are used once per request or batch, not cached;
 * - interpolated SQL: only table names ($wpdb->prefix . 'aeg_*', $wpdb->posts, ...) and
 *   placeholder lists built as implode(',', array_fill(..., '%s')); every value goes through
 *   $wpdb->prepare(), so the placeholder-count sniffs misread the spread arguments.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

namespace AEG;

use AEG\Support\Logger;

/**
 * Handles plugin deactivation.
 */
class Deactivator
{
    /**
     * Runs during plugin deactivation.
     *
     * @return void
     */
    public static function deactivate(): void
    {
        self::clearTransients();
        self::clearScheduledEvents();

        Logger::info('Plugin deactivated');

        /**
         * Fires after AEG deactivation.
         */
        do_action('aeg_deactivated');
    }

    /**
     * Removes temporary AEG transient data.
     *
     * Reserved for future cache layers (e.g., graph cache,
     * validation result cache). No AEG transients are created
     * in the current version.
     *
     * @return void
     */
    private static function clearTransients(): void
    {
        global $wpdb;

        $wpdb->query(
            "
            DELETE FROM {$wpdb->options}
            WHERE option_name LIKE '_transient_aeg_%'
            OR option_name LIKE '_transient_timeout_aeg_%'
            "
        );
    }

    /**
     * Clears scheduled AEG cron events.
     *
     * Currently clears:
     * - aeg_validate_post (post validation cron, planned).
     *
     * Legacy:
     * - aeg_scheduled_task (placeholder from early scaffolding).
     *
     * @return void
     */
    private static function clearScheduledEvents(): void
    {
        wp_clear_scheduled_hook('aeg_validate_post');
        wp_clear_scheduled_hook('aeg_scheduled_task');
    }
} 