<?php
/**
 * AEG-TECH-012 Max Image Preview validator.
 *
 * Checks that the rendered HTML contains a meta robots tag allowing
 * large image previews (max-image-preview:large).
 *
 * Requirement: Technical Standard v4.6.0 §5.3 — "В <head> ОБЯЗАНА присутствовать 
 * директива <meta name="robots" content="max-image-preview:large, max-snippet:-1">".
 * 
 * Rationale: This directive does not guarantee Discover inclusion or boost rankings, 
 * but it explicitly permits Google to use large image previews in Search and Discover, 
 * which is a documented best practice for publisher CTR.
 *
 * Severity: WARNING (affects visual representation and Discover eligibility, 
 * but does not block indexing or AEO citation).
 *
 * @package AEG\Validator\Html
 * @since   1.0.0-alpha19
 */
declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\ValidatorInterface;

final class MaxImagePreviewValidator implements ValidatorInterface
{
    /**
     * @return string
     */
    public function getRuleId(): string
    {
        return 'AEG-TECH-012';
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

        /*
         * alpha24 (AEG-RULES v1.9): a page closed with meta robots noindex
         * is not shown in search results, so an image preview directive
         * has nothing to apply to; SEO plugins (Yoast SEO) print plain
         * "noindex, follow" there (MnSVU.org, post 6975).
         */
        $robots = self::noindexDirective($html);
        if ($robots !== '') {
            return [
                'result'   => 'NOT_APPLICABLE',
                'target'   => 'html',
                'evidence' => sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('The page is closed from indexing (meta %s): the max-image-preview directive is not needed', 'aeg-ai-entity-graph'), $robots),
            ];
        }

        // Check for <meta name="robots" content="...max-image-preview:large...">
        // Case-insensitive, handles any attribute order and spacing.
        $hasLargePreview = (bool) preg_match(
            '/<meta\s+[^>]*name=["\']robots["\'][^>]*content=["\'][^"\']*max-image-preview:large[^"\']*["\'][^>]*>/i',
            $html
        );

        // Fallback: check if content comes before name
        if (!$hasLargePreview) {
            $hasLargePreview = (bool) preg_match(
                '/<meta\s+[^>]*content=["\'][^"\']*max-image-preview:large[^"\']*["\'][^>]*name=["\']robots["\'][^>]*>/i',
                $html
            );
        }

        if (!$hasLargePreview) {
            return [
                'result'   => 'FAIL',
                'target'   => 'html',
                'evidence' => __('The max-image-preview:large directive is missing (recommended for Google Discover)', 'aeg-ai-entity-graph'),
            ];
        }

        return [
            'result'   => 'PASS',
            'target'   => 'html',
            'evidence' => __('The max-image-preview:large directive is present (allows large previews in Google)', 'aeg-ai-entity-graph'),
        ];
    }

    /**
     * The meta robots / googlebot tag that closes the page from indexing
     * (directive noindex or none), e.g. 'robots="noindex, follow"';
     * '' when the page may be indexed.
     *
     * @param string $html Rendered HTML.
     *
     * @return string
     */
    private static function noindexDirective(string $html): string
    {
        if (! preg_match_all('/<meta\b[^>]*>/i', $html, $tags)) {
            return '';
        }

        foreach ($tags[0] as $tag) {
            if (! preg_match('/\bname\s*=\s*["\']?(robots|googlebot)["\'\s>\/]/i', $tag, $name)
                || ! preg_match('/\bcontent\s*=\s*(["\'])(.*?)\1/is', $tag, $content)
            ) {
                continue;
            }
            $directives = array_map('trim', explode(',', strtolower($content[2])));
            if (in_array('noindex', $directives, true) || in_array('none', $directives, true)) {
                return strtolower($name[1]) . '="' . trim($content[2]) . '"';
            }
        }

        return '';
    }
}