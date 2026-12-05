<?php
/**
 * AEG — AI Entity Graph — uninstall handler (M10.2 audit).
 *
 * Runs ONLY on plugin deletion (WordPress defines WP_UNINSTALL_PLUGIN).
 * Full cleanup by default: aeg_* options, graph/schema cache transients,
 * _aeg_* post meta, log storage candidates and all DB tables (per-site on
 * multisite), then the AEG user screen option and the AEG object cache
 * groups (once).
 *
 * alpha26: the tables aeg_logs / aeg_settings / aeg_dictionary (created by
 * the Activator, missed by the M10.2 list), the post meta _aeg_page_type /
 * _aeg_canonical_url / _aeg_html_lang (and any future _aeg_* key, by a
 * prefix sweep), the user option aeg_entities_per_page and the object
 * cache groups aeg / aeg_schema are removed too.
 *
 * Escape hatches (wp-config.php):
 *   AEG_UNINSTALL_DRY_RUN     — audit mode: inventory to PHP error_log,
 *                               nothing is deleted (plugin files still
 *                               removed by WordPress — data survives);
 *   AEG_UNINSTALL_KEEP_TABLES — delete everything except DB tables.
 *
 * Deactivation (Deactivator) keeps all data — unchanged by design.
 * No plugin classes are required here: uninstall must not depend on
 * the plugin being loadable.
 *
 * @package AEG
 */

/*
 * Justified exceptions (SECURITY-AUDIT.md §8), checked by hand:
 * - direct queries: the plugin's own aeg_* tables and set-based reads of core tables that the
 *   WordPress API cannot express; results are used once per request or batch, not cached;
 * - interpolated SQL: only table names ($wpdb->prefix . 'aeg_*', $wpdb->posts, ...) and
 *   placeholder lists built as implode(',', array_fill(..., '%s')); every value goes through
 *   $wpdb->prepare(), so the placeholder-count sniffs misread the spread arguments.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Recursively remove a directory, restricted to trusted roots
 * (WP_CONTENT_DIR subtree or the plugin directory itself).
 *
 * @param string $dir Absolute directory path.
 * @return bool Whether a directory was removed.
 */
function aeg_uninstall_remove_directory( string $dir ): bool {
	$roots = [
		trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ),
		trailingslashit( wp_normalize_path( dirname( WP_UNINSTALL_PLUGIN ) ) ),
	];
	$dir = wp_normalize_path( $dir );
	$allowed = false;
	foreach ( $roots as $root ) {
		if ( 0 === strpos( $dir, $root ) ) {
			$allowed = true;
			break;
		}
	}
	if ( ! $allowed || ! is_dir( $dir ) ) {
		return false;
	}
	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $items as $item ) {
		if ( $item->isDir() ) {
			rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removes only the plugin's own log folders (aeg-logs, logs/) on deletion, inside wp-content or the plugin folder.
		} else {
			unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes only files inside the plugin's own log folders (aeg-logs, logs/) on deletion.
		}
	}
	return rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removes only the plugin's own log folders (aeg-logs, logs/) on deletion, inside wp-content or the plugin folder.
}

/**
 * Collect inventory and clean one site's worth of AEG artifacts.
 *
 * @param bool $dry_run     Audit mode: collect only.
 * @param bool $keep_tables Skip DROP TABLE statements.
 * @return array<string, array<int, string>> Inventory by category.
 */
function aeg_uninstall_collect_and_clean( bool $dry_run, bool $keep_tables ): array {
	global $wpdb;
	$inventory = [
		'options'         => [],
		'options_sweep'   => [],
		'transients'      => [],
		'post_meta'       => [],
		'log_directories' => [],
		'tables'          => [],
	];

	// 1. Explicit options + prefix sweep.
	$inventory['options'][] = 'aeg_bulk_report=' . ( null === get_option( 'aeg_bulk_report', null ) ? 'absent' : 'present' );
	if ( ! $dry_run ) {
		delete_option( 'aeg_bulk_report' );
	}
	$like = $wpdb->esc_like( 'aeg_' ) . '%';
	$opts = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
	foreach ( (array) $opts as $option_name ) {
		$inventory['options_sweep'][] = (string) $option_name;
		if ( ! $dry_run ) {
			delete_option( (string) $option_name );
		}
	}

	// 2. Transients: graph/schema caches of ANY version key.
	$tlike = $wpdb->esc_like( '_transient_aeg_' ) . '%';
	$trans = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $tlike ) );
	foreach ( (array) $trans as $transient ) {
		$inventory['transients'][] = (string) $transient;
	}
	if ( ! $dry_run && ! empty( $trans ) ) {
		$timeout_like = $wpdb->esc_like( '_transient_timeout_aeg_' ) . '%';
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$tlike,
				$timeout_like
			)
		);
	}

	// 2b. Post meta: every _aeg_* key — editorial about/mentions choices
	// (M10.8.1), page type (alpha23), repaired canonical URL and html lang
	// (Repair Engine), and any later key with the prefix.
	$meta_like = $wpdb->esc_like( '_aeg_' ) . '%';
	$meta_keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $meta_like ) );
	foreach ( (array) $meta_keys as $meta_key ) {
		$meta_key   = (string) $meta_key;
		$meta_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", $meta_key ) );
		$inventory['post_meta'][] = $meta_key . '=' . $meta_count;
		if ( ! $dry_run && $meta_count > 0 ) {
			delete_post_meta_by_key( $meta_key );
		}
	}

	// 3. Log storage candidates (heuristic; extend when Logger path is confirmed).
	$plugin_dir = dirname( WP_UNINSTALL_PLUGIN );
	$candidates = [
		WP_CONTENT_DIR . '/aeg-logs',
		WP_CONTENT_DIR . '/uploads/aeg-logs',
		$plugin_dir . '/logs',
	];
	// alpha26: the folder the Logger really uses (uploads base dir of the
	// current site — moved uploads, multisite sites/N).
	$uploads = function_exists( 'wp_get_upload_dir' ) ? wp_get_upload_dir() : [];
	if ( ! empty( $uploads['basedir'] ) ) {
		$candidates[] = trailingslashit( (string) $uploads['basedir'] ) . 'aeg-logs';
	}
	$candidates = array_values( array_unique( array_map( 'wp_normalize_path', $candidates ) ) );
	foreach ( $candidates as $candidate ) {
		$present = is_dir( $candidate );
		$inventory['log_directories'][] = $candidate . '=' . ( $present ? 'present' : 'absent' );
		if ( $present && ! $dry_run ) {
			aeg_uninstall_remove_directory( $candidate );
		}
	}

	// 4. Tables (per-site prefix; multisite handled by caller).
	$tables = [
		$wpdb->prefix . 'aeg_entities',
		$wpdb->prefix . 'aeg_relations',
		$wpdb->prefix . 'aeg_entity_links',
		$wpdb->prefix . 'aeg_logs',
		$wpdb->prefix . 'aeg_settings',
		$wpdb->prefix . 'aeg_dictionary',
	];
	foreach ( $tables as $table ) {
		$exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		$inventory['tables'][] = $table . '=' . ( $exists ? 'present' : 'absent' );
		if ( $exists && ! $dry_run && ! $keep_tables ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}
	}

	return $inventory;
}

/**
 * Network-wide leftovers, once (user meta is one table on multisite):
 * the Entities screen option aeg_entities_per_page (also the per-site
 * {prefix}aeg_entities_per_page form) and the AEG object cache groups.
 *
 * @param bool $dry_run Audit mode: collect only.
 * @return array<string, array<int, string>> Inventory by category.
 */
function aeg_uninstall_clean_global( bool $dry_run ): array {
	global $wpdb;
	$inventory = [
		'user_meta'    => [],
		'cache_groups' => [],
	];

	$option    = 'aeg_entities_per_page';
	$user_like = '%' . $wpdb->esc_like( $option );
	$user_keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $user_like ) );
	foreach ( (array) $user_keys as $user_key ) {
		$user_key = (string) $user_key;
		if ( $user_key !== $option && substr( $user_key, -strlen( '_' . $option ) ) !== '_' . $option ) {
			continue;
		}
		$inventory['user_meta'][] = $user_key;
		if ( ! $dry_run ) {
			delete_metadata( 'user', 0, $user_key, '', true );
		}
	}

	foreach ( [ 'aeg', 'aeg_schema' ] as $group ) {
		$supported = function_exists( 'wp_cache_supports' ) && function_exists( 'wp_cache_flush_group' ) && wp_cache_supports( 'flush_group' );
		$inventory['cache_groups'][] = $group . '=' . ( $supported ? 'flush' : 'expires by TTL' );
		if ( $supported && ! $dry_run ) {
			wp_cache_flush_group( $group );
		}
	}

	return $inventory;
}

/**
 * Write dry-run inventory to the PHP error log.
 *
 * @param int                                   $site_id Site ID (0 = single site).
 * @param array<string, array<int, string>>     $inv     Inventory.
 * @return void
 */
function aeg_uninstall_log_inventory( int $site_id, array $inv ): void {
	error_log( 'AEG uninstall DRY-RUN site=' . $site_id . ' ' . wp_json_encode( $inv ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- SEC-09: the dry-run inventory goes to the server log; the plugin is being deleted, there is no screen to show it.
}

$dry_run     = defined( 'AEG_UNINSTALL_DRY_RUN' ) && AEG_UNINSTALL_DRY_RUN;
$keep_tables = defined( 'AEG_UNINSTALL_KEEP_TABLES' ) && AEG_UNINSTALL_KEEP_TABLES;

if ( is_multisite() ) {
	$site_ids = get_sites( [ 'fields' => 'ids', 'number' => 0 ] );
	foreach ( (array) $site_ids as $site_id ) {
		switch_to_blog( (int) $site_id );
		$inv = aeg_uninstall_collect_and_clean( $dry_run, $keep_tables );
		if ( $dry_run ) {
			aeg_uninstall_log_inventory( (int) $site_id, $inv );
		}
		restore_current_blog();
	}
} else {
	$inv = aeg_uninstall_collect_and_clean( $dry_run, $keep_tables );
	if ( $dry_run ) {
		aeg_uninstall_log_inventory( 0, $inv );
	}
}

$aeg_global_inv = aeg_uninstall_clean_global( $dry_run );
if ( $dry_run ) {
	aeg_uninstall_log_inventory( -1, $aeg_global_inv );
} 