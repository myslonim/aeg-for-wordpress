<?php
declare(strict_types=1);

namespace AEG\Diagnostics;

use AEG\Support\Logger;

/**
 * Outputs active WordPress theme diagnostics.
 */
final class ThemeDebugger
{
    /**
     * Dump theme diagnostics through AEG Logger.
     *
     * @return void
     */
    public static function dump(): void
    {
        $theme = wp_get_theme();

        $themeData = [
            'name'        => $theme->get('Name'),
            'version'     => $theme->get('Version'),
            'template'    => $theme->get_template(),
            'stylesheet'  => $theme->get_stylesheet(),
            'child_theme' => is_child_theme(),
        ];

        if (is_child_theme()) {
            $parent = $theme->parent();

            if ($parent) {
                $themeData['parent_theme']   = $parent->get('Name');
                $themeData['parent_version'] = $parent->get('Version');
            }
        }

        Logger::debug('Theme diagnostics', $themeData);
    }
} 