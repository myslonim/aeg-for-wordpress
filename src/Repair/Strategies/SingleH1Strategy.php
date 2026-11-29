<?php
/**
 * TECH-001 Single H1 assisted repair (M10.4.1).
 *
 * Generates a preview of the proposed H1→H2 replacements and applies
 * them after admin confirmation. The strategy operates on the post
 * content stored in wp_posts.post_content.
 *
 * @package AEG\Repair\Strategies
 * @since   1.0.0-alpha14
 */

declare(strict_types=1);

namespace AEG\Repair\Strategies;

use AEG\Repair\RepairInstruction;
use AEG\Support\Logger;

final class SingleH1Strategy extends AssistedStrategy
{
    public function supports(string $ruleId): bool
    {
        return 'AEG-TECH-001' === $ruleId;
    }

    protected function buildPreview(array $diagnostic, array $context): string
    {
        $postId = (int) ($context['post_id'] ?? 0);
        if ($postId <= 0) {
            return '<em>' . esc_html__('Preview unavailable: post context missing.', 'aeg-for-wordpress') . '</em>';
        }

        $post = get_post($postId);
        if (null === $post) {
            return '<em>' . esc_html__('Preview unavailable: post not found.', 'aeg-for-wordpress') . '</em>';
        }

        $content = (string) $post->post_content;
        preg_match_all('/<h1\b[^>]*>/i', $content, $matches, PREG_OFFSET_CAPTURE);
        $h1Tags = $matches[0] ?? [];

        if (count($h1Tags) <= 1) {
            return '<em>' . esc_html__('No repair needed: 0 or 1 H1 found.', 'aeg-for-wordpress') . '</em>';
        }

        $preview = '<p>' . esc_html(sprintf(/* translators: %d: number of H1 headings in the post. */ __('Found %d H1 headings. Proposed changes:', 'aeg-for-wordpress'), count($h1Tags))) . '</p><ul>';
        for ($i = 1; $i < count($h1Tags); $i++) {
            $preview .= '<li>H1 #' . ($i + 1) . ' → H2</li>';
        }
        $preview .= '</ul>';

        return $preview;
    }

    protected function doApply(RepairInstruction $instruction): array
    {
        $postId = (int) $instruction->postId;
        $post = get_post($postId);
        if (null === $post) {
            throw new \RuntimeException('Post not found: ' . $postId);
        }

        $content = (string) $post->post_content;
        $before = $content;

        // Replace all H1 tags except the first one with H2.
        $count = 0;
        $content = preg_replace_callback(
            '/<h1\b([^>]*)>/i',
            function (array $matches) use (&$count): string {
                $count++;
                if ($count === 1) {
                    return $matches[0]; // Keep first H1.
                }
                return '<h2' . $matches[1] . '>';
            },
            $content
        );

        // Also replace closing tags.
        $content = preg_replace_callback(
            '/<\/h1>/i',
            function (array $matches) use (&$count): string {
                static $closeCount = 0;
                $closeCount++;
                if ($closeCount === 1) {
                    return $matches[0]; // Keep first closing H1.
                }
                return '</h2>';
            },
            $content
        );

        $result = wp_update_post([
            'ID'           => $postId,
            'post_content' => $content,
        ], true);

        if (is_wp_error($result)) {
            throw new \RuntimeException('wp_update_post failed: ' . $result->get_error_message());
        }

        Logger::info(
            'Single H1 repair applied.',
            [
                'context'   => 'repair_engine',
                'rule_id'   => $instruction->ruleId,
                'post_id'   => $postId,
                'h1_count'  => $count,
            ]
        );

        return [
            'before'   => $before,
            'after'    => $content,
            'h1_count' => $count,
        ];
    }
} 