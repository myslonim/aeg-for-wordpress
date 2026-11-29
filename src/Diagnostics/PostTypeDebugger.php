<?php
declare(strict_types=1);

namespace AEG\Diagnostics;

use AEG\Support\Logger;

/**
 * Outputs WordPress post type diagnostics.
 */
final class PostTypeDebugger
{
    /**
     * Dump post type diagnostics through AEG Logger.
     *
     * @return void
     */
    public static function dump(): void
    {
        $postTypes = get_post_types(
            [
                'public' => true,
            ],
            'objects'
        );

        $postTypeList = [];

        foreach ($postTypes as $postType) {
            $item = [
                'name'         => $postType->name,
                'label'        => $postType->label,
                'public'       => (bool) $postType->public,
                'hierarchical' => (bool) $postType->hierarchical,
                'rewrite_slug' => null,
            ];

            if (! empty($postType->rewrite) && is_array($postType->rewrite)) {
                $item['rewrite_slug'] = $postType->rewrite['slug'] ?? null;
            }

            if (! empty($postType->supports) && is_array($postType->supports)) {
                $item['supports'] = array_keys($postType->supports);
            }

            $postTypeList[] = $item;
        }

        Logger::debug(
            'Post type diagnostics',
            [
                'public_count' => count($postTypes),
                'post_types'   => $postTypeList,
            ]
        );
    }
} 