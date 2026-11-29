<?php
declare(strict_types=1);

namespace AEG\Diagnostics;

use AEG\Support\Logger;

/**
 * Outputs WordPress plugin diagnostics.
 */
final class PluginDebugger
{
    /**
     * Dump plugin diagnostics through AEG Logger.
     *
     * @return void
     */
    public static function dump(): void
    {
        if (! function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $allPlugins    = get_plugins();
        $activePlugins = get_option('active_plugins', []);
        $muPlugins     = get_mu_plugins();

        $pluginData = [
            'installed_count' => count($allPlugins),
            'active_count'    => count($activePlugins),
            'mu_count'        => count($muPlugins),
        ];

        /*
         * Detailed plugin list.
         */
        if (defined('AEG_DEBUG_PLUGINS') && AEG_DEBUG_PLUGINS) {
            $activeList = [];

            foreach ($activePlugins as $pluginFile) {
                if (! isset($allPlugins[$pluginFile])) {
                    continue;
                }

                $plugin = $allPlugins[$pluginFile];

                $activeList[] = [
                    'name'    => $plugin['Name'],
                    'version' => $plugin['Version'],
                    'file'    => $pluginFile,
                ];
            }

            $pluginData['active_plugins'] = $activeList;

            if (! empty($muPlugins)) {
                $muList = [];

                foreach ($muPlugins as $file => $plugin) {
                    $muList[] = [
                        'name'    => $plugin['Name'] ?? basename($file),
                        'version' => $plugin['Version'] ?? 'unknown',
                        'file'    => $file,
                    ];
                }

                $pluginData['mu_plugins'] = $muList;
            }
        }

        Logger::debug('Plugin diagnostics', $pluginData);
    }
} 