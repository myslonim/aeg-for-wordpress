<?php
declare(strict_types=1);

namespace AEG\Diagnostics;

use AEG\Support\Logger;

/**
 * Runs all AEG diagnostic modules.
 */
final class DebugRunner
{
    /**
     * Run diagnostics.
     *
     * @return void
     */
    public static function run(): void
    {
        if (
            ! defined( 'AEG_DEBUG' )
            || ! AEG_DEBUG
        ) {
            return;
        }

        Logger::debug('Diagnostics started');

        EnvironmentDebugger::dump();
        ThemeDebugger::dump();
        PluginDebugger::dump();
        PostTypeDebugger::dump();
        TaxonomyDebugger::dump();
        RewriteDebugger::dump();

        /**
         * Future diagnostics.
         *
         * EntityDebugger::dump();
         */

        Logger::debug('Diagnostics finished');
    }
} 