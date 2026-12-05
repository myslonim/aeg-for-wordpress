<?php
/**
 * TECH-004 Canonical URL assisted repair (M10.4.1).
 *
 * Ensures a single absolute canonical URL is present in the post
 * meta. If multiple or relative canonicals exist, they are replaced
 * with the correct absolute URL derived from get_permalink().
 *
 * @package AEG\Repair\Strategies
 * @since   1.0.0-alpha14
 */

declare(strict_types=1);

namespace AEG\Repair\Strategies;

use AEG\Repair\RepairInstruction;
use AEG\Support\Logger;

final class CanonicalUrlStrategy extends AssistedStrategy
{
    public function supports(string $ruleId): bool
    {
        return 'AEG-TECH-004' === $ruleId;
    }

    protected function buildPreview(array $diagnostic, array $context): string
    {
        $postId = (int) ($context['post_id'] ?? 0);
        if ($postId <= 0) {
            return '<em>' . esc_html__('Preview unavailable: post context missing.', 'aeg-ai-entity-graph') . '</em>';
        }

        $permalink = \AEG\Support\PostPermalink::get($postId);
        if (false === $permalink) {
            return '<em>' . esc_html__('Preview unavailable: permalink not available.', 'aeg-ai-entity-graph') . '</em>';
        }

        return '<p>' . esc_html__('Proposed canonical URL:', 'aeg-ai-entity-graph') . ' <code>' . esc_html($permalink) . '</code></p>';
    }

    protected function doApply(RepairInstruction $instruction): array
    {
        $postId = (int) $instruction->postId;
        $permalink = \AEG\Support\PostPermalink::get($postId);
        if (false === $permalink) {
            throw new \RuntimeException('Permalink not available for post: ' . $postId); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
        }

        $before = (string) get_post_meta($postId, '_aeg_canonical_url', true);
        update_post_meta($postId, '_aeg_canonical_url', $permalink);

        /**
         * Fires after canonical URL repair so themes/plugins can
         * honor the value in <link rel="canonical"> output.
         *
         * @param int    $postId    Post ID.
         * @param string $permalink Absolute canonical URL.
         */
        do_action('aeg_repair_canonical_url', $postId, $permalink);

        Logger::info(
            'Canonical URL repair applied.',
            [
                'context' => 'repair_engine',
                'rule_id' => $instruction->ruleId,
                'post_id' => $postId,
                'url'     => $permalink,
            ]
        );

        return [
            'before' => $before,
            'after'  => $permalink,
        ];
    }
} 