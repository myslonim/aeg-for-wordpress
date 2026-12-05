<?php
/**
 * AEG-TECH-003 Meta Description presence validator.
 *
 * Checks that the rendered HTML contains a <meta name="description"> tag.
 *
 * Requirement: Technical Standard v4.6.0 §5.1 — "Каждая индексируемая
 * страница ОБЯЗАНА содержать: <meta name="description">".
 *
 * Severity: WARNING (missing description reduces CTR and snippet quality,
 * but does not break Schema.org validation or block indexing).
 *
 * The validator reads $asset['html'] (rendered document), because meta
 * description lives in <head>/wp_head, never in post_content. When the
 * rendered HTML is unavailable (self-HTTP restricted), the rule returns
 * NOT_APPLICABLE rather than a false FAIL — same pattern as TECH-007 rev 2.
 *
 * @package AEG\Validator\Html
 * @since   1.0.0-alpha19
 */
declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\ValidatorInterface;

final class MetaDescriptionValidator implements ValidatorInterface
{
    /**
     * @return string
     */
    public function getRuleId(): string
    {
        return 'AEG-TECH-003';
    }

    /**
     * @param array<string, mixed> $asset Information asset (html, content, json-ld).
     *
     * @return array{result: string, target: string, evidence: string}
     */
    public function validate(array $asset): array
    {
        $html = (string) ($asset['html'] ?? '');

        if ($html === '') {
            return [
                'result'   => 'NOT_APPLICABLE',
                'target'   => 'html',
                'evidence' => __('rendered HTML not available', 'aeg-ai-entity-graph'),
            ];
        }

        // Check for <meta name="description" ...> or <meta content="..." name="description">
        // Case-insensitive, handles both single and double quotes, any attribute order.
        $hasDescription = (bool) preg_match(
            '/<meta\s+[^>]*name=["\']description["\'][^>]*>/i',
            $html
        );

        if (!$hasDescription) {
            return [
                'result'   => 'FAIL',
                'target'   => 'html',
                'evidence' => __('meta description missing', 'aeg-ai-entity-graph'),
            ];
        }

        // Extract content length for evidence (handles both attribute orders).
        $contentLength = 0;
        if (preg_match(
            '/<meta\s+[^>]*name=["\']description["\'][^>]*content=["\']([^"\']*)["\'][^>]*>/i',
            $html,
            $matches
        )) {
            $contentLength = mb_strlen($matches[1] ?? '');
        } elseif (preg_match(
            '/<meta\s+[^>]*content=["\']([^"\']*)["\'][^>]*name=["\']description["\'][^>]*>/i',
            $html,
            $matches
        )) {
            $contentLength = mb_strlen($matches[1] ?? '');
        }

        return [
            'result'   => 'PASS',
            'target'   => 'html',
            'evidence' => sprintf(/* translators: %d: length of the meta description in characters. */ __('meta description present (%d characters)', 'aeg-ai-entity-graph'), $contentLength),
        ];
    }
}