<?php
declare(strict_types=1);

namespace AEG\Diagnostics;

use AEG\Support\Logger;

/**
 * Outputs WordPress taxonomy diagnostics.
 */
final class TaxonomyDebugger
{
    /**
     * Dump taxonomy diagnostics through AEG Logger.
     *
     * @return void
     */
    public static function dump(): void
    {
        $taxonomies = get_taxonomies(
            [
                'public' => true,
            ],
            'objects'
        );

        $taxonomyList = [];

        foreach ($taxonomies as $taxonomy) {
            $item = [
                'name'                 => $taxonomy->name,
                'label'                => $taxonomy->label,
                'hierarchical'         => (bool) $taxonomy->hierarchical,
                'rewrite_slug'         => null,
                'rewrite_with_front'   => null,
                'rewrite_hierarchical' => null,
                'term_count'           => 0,
            ];

            if (
                isset($taxonomy->rewrite)
                && is_array($taxonomy->rewrite)
            ) {
                $item['rewrite_slug']         = $taxonomy->rewrite['slug'] ?? null;
                $item['rewrite_with_front']   = ! empty($taxonomy->rewrite['with_front']);
                $item['rewrite_hierarchical'] = ! empty($taxonomy->rewrite['hierarchical']);
            }

            $terms = get_terms(
                [
                    'taxonomy'   => $taxonomy->name,
                    'hide_empty' => false,
                ]
            );

            $item['term_count'] = is_array($terms) ? count($terms) : 0;

            if (
                defined('AEG_DEBUG_TAXONOMY_TERMS')
                && AEG_DEBUG_TAXONOMY_TERMS
                && is_array($terms)
            ) {
                $termList = [];

                foreach ($terms as $term) {
                    $link = get_term_link($term);

                    $termList[] = [
                        'term_id' => $term->term_id,
                        'name'    => $term->name,
                        'slug'    => $term->slug,
                        'parent'  => $term->parent,
                        'count'   => $term->count,
                        'url'     => is_wp_error($link) ? null : $link,
                    ];
                }

                $item['terms'] = $termList;
            }

            $taxonomyList[] = $item;
        }

        Logger::debug(
            'Taxonomy diagnostics',
            [
                'public_count' => count($taxonomies),
                'taxonomies'   => $taxonomyList,
            ]
        );
    }
} 