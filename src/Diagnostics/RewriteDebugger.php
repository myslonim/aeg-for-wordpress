<?php
declare(strict_types=1);

namespace AEG\Diagnostics;

use AEG\Support\Logger;

/**
 * Outputs WordPress rewrite diagnostics.
 */
final class RewriteDebugger
{
    /**
     * Dump rewrite diagnostics through AEG Logger.
     *
     * @return void
     */
    public static function dump(): void
    {
        global $wp_rewrite;

        if (! isset($wp_rewrite)) {
            Logger::warning('Rewrite diagnostics skipped: WP_Rewrite not initialized.');
            return;
        }

        $rules = $wp_rewrite->wp_rewrite_rules();

        if (empty($rules)) {
            Logger::warning('Rewrite diagnostics skipped: no rewrite rules found.');
            return;
        }

        $rewriteData = [];

        /*
         * Summary diagnostics.
         */
        if (
            defined('AEG_DEBUG_REWRITE_SUMMARY')
            && AEG_DEBUG_REWRITE_SUMMARY
        ) {
            $categoryRules = [];

            foreach ($rules as $rule => $query) {
                if (str_contains($query, 'category_name=')) {
                    $categoryRules[$rule] = $query;
                }
            }

            $rewriteData['permalink_structure'] = get_option('permalink_structure') ?: '(default)';
            $rewriteData['category_base']       = get_option('category_base') ?: '(default)';
            $rewriteData['tag_base']            = get_option('tag_base') ?: '(default)';
            $rewriteData['rewrite_rules_count'] = count($rules);
            $rewriteData['rewrite_option_size'] = strlen(maybe_serialize(get_option('rewrite_rules')));
            $rewriteData['active_theme']        = wp_get_theme()->get('Name');
            $rewriteData['public_post_types']   = array_values(get_post_types(['public' => true]));
            $rewriteData['public_taxonomies']   = array_values(get_taxonomies(['public' => true]));
            $rewriteData['category_rules']      = $categoryRules;
        }

        /*
         * Full rewrite rules.
         */
        if (
            defined('AEG_DEBUG_REWRITE_RULES')
            && AEG_DEBUG_REWRITE_RULES
        ) {
            $rewriteData['full_rules'] = $rules;
        }

        if ($rewriteData !== []) {
            Logger::debug('Rewrite diagnostics', $rewriteData);
        }
    }
} 