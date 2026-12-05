<?php
/**
 * Plugin Name: AEG — AI Entity Graph
 * Description: AEG for WordPress — the first applied implementation of the AI Entity Graph platform: manages entities, builds knowledge graphs and generates AI-ready Schema.org structured data.
 * Version: 1.0.0-rc2
 * Author: Andrey Chernenko
 * Requires at least: 6.8
 * Requires PHP: 8.2
 * Text Domain: aeg-ai-entity-graph
 * Domain Path: /languages
 */
/**
 * AEG (AI Entity Graph) for WordPress
 * Copyright (c) 2026 Андрей Черненко aka 4SEO.
 *
 * License: GPL-2.0-or-later
 * Свободное программное обеспечение.
 * Платформа бесплатна для использования и модификации согласно условиям лицензии.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 1.0.0-rc2: the plugin was renamed — folder and main file aeg-for-wordpress → aeg-ai-entity-graph
 * (WordPress.org does not allow the word "wordpress" in a plugin slug). WordPress sees the new
 * folder as another plugin, and both copies at once would declare the same classes. While the
 * old copy is still active, this copy stays dormant for the request and takes the old one off
 * the list of active plugins: the old copy finishes this request alone, from the next request
 * only this copy runs. Data (aeg_* tables, options, post meta) is shared and kept. This copy
 * loads first: plugins load in the sorted order of their paths.
 */
if ( 'aeg-for-wordpress/aeg-for-wordpress.php' !== plugin_basename( __FILE__ ) ) {
	$aeg_active_plugins = (array) get_option( 'active_plugins', [] );
	if ( in_array( 'aeg-for-wordpress/aeg-for-wordpress.php', $aeg_active_plugins, true ) ) {
		update_option( 'active_plugins', array_values( array_diff( $aeg_active_plugins, [ 'aeg-for-wordpress/aeg-for-wordpress.php' ] ) ) );
		return;
	}
	unset( $aeg_active_plugins );
}

/**
 * AEG Constants
 */
define( 'AEG_VERSION', '1.0.0-rc2' );
define( 'AEG_MINIMUM_PHP', '8.2' );
define( 'AEG_MINIMUM_WP', '6.8' );
define( 'AEG_PLUGIN_FILE', __FILE__ );
define( 'AEG_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );
define( 'AEG_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'AEG_TEXT_DOMAIN', 'aeg-ai-entity-graph' );

/**
 * Runtime PHP guard.
 *
 * The plugin classes need PHP 8.2+ (readonly properties and other
 * 8.1/8.2 syntax). WordPress checks the "Requires PHP" header only on
 * activation; when the plugin is already active and the code runs on
 * an older PHP (a hosting PHP switch, WP-CLI or a cron job using
 * another PHP binary), loading the classes would be a fatal parse
 * error for the whole site. Below the minimum the plugin stays
 * dormant: nothing else is loaded, an admin notice and a WP-CLI
 * warning explain why. With a supported PHP it resumes by itself.
 *
 * This file itself must stay parseable on old PHP (no 8.x-only syntax
 * above this point).
 */
if ( version_compare( PHP_VERSION, AEG_MINIMUM_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: required PHP version, 2: current PHP version. */
						__( 'AEG — AI Entity Graph is paused: it needs PHP %1$s or higher, this site runs PHP %2$s. Switch the site to a newer PHP version in the hosting panel; the plugin resumes by itself.', 'aeg-ai-entity-graph' ),
						AEG_MINIMUM_PHP,
						PHP_VERSION
					)
				)
			);
		}
	);

	if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
		WP_CLI::warning(
			sprintf(
				'AEG — AI Entity Graph is not loaded: it needs PHP %1$s or higher, WP-CLI runs PHP %2$s.',
				AEG_MINIMUM_PHP,
				PHP_VERSION
			)
		);
	}

	return;
}

/**
 * Debug flags.
 */
if ( ! defined( 'AEG_DEBUG_PLUGINS' ) ) {
	define( 'AEG_DEBUG_PLUGINS', false );
}
if ( ! defined( 'AEG_DEBUG_TAXONOMY_TERMS' ) ) {
	define( 'AEG_DEBUG_TAXONOMY_TERMS', false );
}
if ( ! defined( 'AEG_DEBUG' ) ) {
	define( 'AEG_DEBUG', false );
}
if ( ! defined( 'AEG_DEBUG_REWRITE_SUMMARY' ) ) {
	define( 'AEG_DEBUG_REWRITE_SUMMARY', false );
}
if ( ! defined( 'AEG_DEBUG_REWRITE_RULES' ) ) {
	define( 'AEG_DEBUG_REWRITE_RULES', false );
}

/**
 * Class loading (M10.3): Composer PSR-4 autoloader, generated locally
 * and bundled in vendor/; legacy require-list fallback when vendor/
 * is missing (deploy safety net).
 */
if ( is_readable( AEG_PLUGIN_PATH . 'vendor/autoload.php' ) ) {
	require_once AEG_PLUGIN_PATH . 'vendor/autoload.php';
} else {
	require_once AEG_PLUGIN_PATH . 'src/legacy-autoload.php';
}

/**
 * WordPress lifecycle hooks.
 */
register_activation_hook(
	AEG_PLUGIN_FILE,
	[ '\AEG\Activator', 'activate' ]
);
register_deactivation_hook(
	AEG_PLUGIN_FILE,
	[ '\AEG\Deactivator', 'deactivate' ]
);

/**
 * Schema upgrade without re-activation: replacing the plugin files
 * does not fire the activation hook, so missing tables / columns are
 * added on the next admin request when the schema version changed
 * (Activator::DB_VERSION vs option aeg_db_version).
 */
add_action( 'admin_init', [ '\AEG\Activator', 'maybeUpgrade' ] );

/**
 * Graph/Schema loaders: procedural functions (aeg_graph_get and
 * friends) plus idempotent class requires (harmless under autoload).
 */
require_once AEG_PLUGIN_PATH . 'src/Graph/loader.php';
require_once AEG_PLUGIN_PATH . 'src/Schema/loader.php';
require_once AEG_PLUGIN_PATH . 'src/Validator/Schema/AuthorSchemaValidator.php';

/**
 * Translations bundled in /languages (ru_RU: Site Dictionary and the
 * post editor box), loaded on init by absolute path: no dependency on
 * the textdomain path registry / just-in-time loading. load_textdomain()
 * prefers the .l10n.php file next to the .mo (WP 6.5+) and falls back
 * to the compiled .mo (e.g. when the PHP format is turned off by a
 * translation_file_format filter).
 */
add_action(
	'init',
	static function (): void {
		$locale = (string) apply_filters( 'plugin_locale', determine_locale(), AEG_TEXT_DOMAIN );
		load_textdomain(
			AEG_TEXT_DOMAIN,
			AEG_PLUGIN_PATH . 'languages/' . AEG_TEXT_DOMAIN . '-' . $locale . '.mo',
			$locale
		);
	}
);

/**
 * 1.0.0-rc2 rename, the old copy left on the server:
 * - deleting it with the Plugins screen button runs its uninstall.php, which would remove the
 *   shared data; while this copy is active that uninstall runs as a dry run (inventory only);
 * - an admin notice asks to delete the old folder until it is gone.
 */
add_action(
	'pre_uninstall_plugin',
	static function ( $plugin ): void {
		if ( 'aeg-for-wordpress/aeg-for-wordpress.php' === $plugin && ! defined( 'AEG_UNINSTALL_DRY_RUN' ) ) {
			define( 'AEG_UNINSTALL_DRY_RUN', true );
		}
	}
);
add_action(
	'admin_notices',
	static function (): void {
		if ( ! current_user_can( 'activate_plugins' ) || ! file_exists( WP_PLUGIN_DIR . '/aeg-for-wordpress/aeg-for-wordpress.php' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'AEG — AI Entity Graph has replaced the old copy of the plugin (folder aeg-for-wordpress), which is now turned off. Delete the old copy: the data stays, it is shared by both copies.', 'aeg-ai-entity-graph' )
		);
	}
);

/**
 * Start AEG.
 */
use AEG\Bootstrap;

$bootstrap = new Bootstrap();
$bootstrap->run(); 