<?php
/**
 * TECH-001 Single H1 assisted repair (M10.4.1).
 *
 * Generates a preview of the proposed H1→H2 replacements and applies
 * them after admin confirmation. The strategy operates on the post
 * content stored in wp_posts.post_content.
 *
 * 1.0.0-beta4 (RC-1, defect Д3): the rule counts the H1 headings of the
 * rendered page, and most themes print the post title as an H1 there.
 * The strategy counted the post text only and kept its first H1, so a
 * page "theme H1 + one H1 in the text" was flagged (h1_count=2) while
 * the preview said "No repair needed". Now the page count is read from
 * the rule's evidence ("h1_count=N"): the H1 headings the page has
 * beyond the post text come from the theme, and when there is one, every
 * H1 of the text becomes H2. Block-editor headings get "level":2 in the
 * block comment as well, so the editor does not report a changed block.
 * Like TECH-011, the repair runs only with revisions enabled (rollback
 * from the Revisions screen), and every branch with nothing to change
 * carries class="aeg-repair-noop" so the Confirm button is hidden.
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
    /** Context key carrying the page H1 count from the rule evidence. */
    private const PAGE_COUNT_KEY = 'page_h1_count';

    public function supports(string $ruleId): bool
    {
        return 'AEG-TECH-001' === $ruleId;
    }

    /**
     * Carries the page H1 count of the diagnostic into the instruction,
     * so apply works on the same numbers as the preview.
     */
    public function propose(array $diagnostic, array $context): RepairInstruction
    {
        $pageCount = self::pageCountFrom((string) ($diagnostic['message'] ?? ''));
        if (null !== $pageCount) {
            $context[self::PAGE_COUNT_KEY] = $pageCount;
        }

        return parent::propose($diagnostic, $context);
    }

    protected function buildPreview(array $diagnostic, array $context): string
    {
        $postId = (int) ($context['post_id'] ?? 0);
        $post   = $postId > 0 ? get_post($postId) : null;
        if (null === $post) {
            return '<em class="aeg-repair-noop">' . esc_html__('Preview unavailable: post not found.', 'aeg-ai-entity-graph') . '</em>';
        }

        if (! self::revisionsEnabled($post)) {
            return '<em class="aeg-repair-noop">' . esc_html__('Rollback safety missing: enable WP_POST_REVISIONS to allow this repair.', 'aeg-ai-entity-graph') . '</em>';
        }

        $contentCount = self::countH1((string) $post->post_content);
        $pageCount    = isset($context[self::PAGE_COUNT_KEY]) ? (int) $context[self::PAGE_COUNT_KEY] : null;
        $keep         = self::keepCount($contentCount, $pageCount);
        $changes      = $contentCount - $keep;

        if ($changes <= 0) {
            if (null !== $pageCount && $pageCount > 1 && 0 === $contentCount) {
                return '<em class="aeg-repair-noop">' . esc_html__('The post text has no H1: the extra H1 headings come from the theme or a block outside the text. Fix them in the theme.', 'aeg-ai-entity-graph') . '</em>';
            }

            return '<em class="aeg-repair-noop">' . esc_html__('No repair needed: 0 or 1 H1 found.', 'aeg-ai-entity-graph') . '</em>';
        }

        $preview = '';
        if (0 === $keep) {
            $preview .= '<p>' . esc_html__('The theme already shows the post title as H1, so every H1 in the post text becomes H2.', 'aeg-ai-entity-graph') . '</p>';
        }
        $preview .= '<p>' . esc_html(sprintf(/* translators: %d: number of H1 headings in the post. */ __('Found %d H1 headings. Proposed changes:', 'aeg-ai-entity-graph'), $contentCount)) . '</p><ul>';
        for ($i = $keep; $i < $contentCount; $i++) {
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
            throw new \RuntimeException('Post not found: ' . $postId); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
        }
        if (! self::revisionsEnabled($post)) {
            throw new \RuntimeException('Revisions are disabled: the repair could not be rolled back.');
        }

        $content   = (string) $post->post_content;
        $before    = $content;
        $pageCount = isset($instruction->parameters[self::PAGE_COUNT_KEY]) ? (int) $instruction->parameters[self::PAGE_COUNT_KEY] : null;
        $keep      = self::keepCount(self::countH1($content), $pageCount);

        // One pass over the heading block comments and the H1 tags, in
        // document order: the H1 number $open + 1 is the next one, so a
        // block comment knows whether its heading stays H1.
        $open    = 0;
        $current = true;
        $changed = 0;
        $content = (string) preg_replace_callback(
            '/<!--\s+wp:heading\s+(\{.*?\})\s+-->|<(\/?)h1\b([^>]*)>/i',
            static function (array $m) use (&$open, &$current, &$changed, $keep): string {
                if ('' !== ($m[1] ?? '')) {
                    if ($open + 1 <= $keep) {
                        return $m[0];
                    }
                    return (string) preg_replace('/"level"\s*:\s*1(?=\s*[,}])/', '"level":2', $m[0]);
                }
                if ('' === ($m[2] ?? '')) {
                    $open++;
                    $current = $open <= $keep;
                    if ($current) {
                        return $m[0];
                    }
                    $changed++;
                    return '<h2' . ($m[3] ?? '') . '>';
                }
                return $current ? $m[0] : '</h2>';
            },
            $content
        );

        if ($content === $before) {
            return [
                'before'   => $before,
                'after'    => $content,
                'h1_count' => 0,
            ];
        }

        $result = wp_update_post([
            'ID'           => $postId,
            'post_content' => wp_slash($content),
        ], true);

        if (is_wp_error($result)) {
            throw new \RuntimeException('wp_update_post failed: ' . $result->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
        }

        Logger::info(
            'Single H1 repair applied.',
            [
                'context'   => 'repair_engine',
                'rule_id'   => $instruction->ruleId,
                'post_id'   => $postId,
                'h1_count'  => $changed,
                'kept'      => $keep,
            ]
        );

        return [
            'before'   => $before,
            'after'    => $content,
            'h1_count' => $changed,
        ];
    }

    /** H1 opening tags in the post text. */
    private static function countH1(string $content): int
    {
        return (int) preg_match_all('/<h1\b[^>]*>/i', $content);
    }

    /** "h1_count=N" of the rule evidence, or null when absent. */
    private static function pageCountFrom(string $message): ?int
    {
        return 1 === preg_match('/h1_count=(\d+)/', $message, $m) ? (int) $m[1] : null;
    }

    /**
     * How many H1 of the post text stay H1: none when the page has H1
     * headings beyond the text (the theme title), otherwise the first.
     * Without the page count the former behaviour (keep the first).
     */
    private static function keepCount(int $contentCount, ?int $pageCount): int
    {
        if (null !== $pageCount && $pageCount > $contentCount) {
            return 0;
        }

        return 1;
    }

    private static function revisionsEnabled(\WP_Post $post): bool
    {
        if (function_exists('wp_revisions_enabled')) {
            return (bool) wp_revisions_enabled($post);
        }

        return (bool) (defined('WP_POST_REVISIONS') && WP_POST_REVISIONS);
    }
}
