<?php
/**
 * AEG Canonical URL validator.
 *
 * Executes rule AEG-TECH-004.
 *
 * @package AEG
 * @since   1.0.0-alpha3
 */

declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\ValidatorInterface;

/**
 * Validates that the rendered page contains a single absolute canonical URL.
 */
final class CanonicalUrlValidator implements ValidatorInterface
{
    /**
     * Returns the Rule ID from the Rule Registry.
     *
     * @return string
     */
    public function getRuleId(): string
    {
        return 'AEG-TECH-004';
    }

    /**
     * Validates the Canonical URL condition.
     *
     * @param array<string, mixed> $asset Normalized asset (snake_case keys).
     *
     * @return array{result: string, target: string, evidence: string}
     */
    public function validate(array $asset): array
    {
        $html = (string) ($asset['html'] ?? '');

        /*
         * alpha24 (AEG-RULES v1.9): a page closed with meta robots noindex
         * is not meant for search results; SEO plugins (Yoast SEO) then
         * deliberately print no canonical — not a defect (MnSVU.org, post
         * 6975: "noindex, follow" reported as ERROR).
         */
        $robots = self::noindexDirective($html);
        if ($robots !== '') {
            return [
                'result'   => 'NOT_APPLICABLE',
                'target'   => 'html',
                'evidence' => sprintf(/* translators: %s: content of the robots meta tag. */ __('page is closed from indexing (meta %s); canonical not required', 'aeg-ai-entity-graph'), $robots),
            ];
        }

        preg_match_all('/<link\b[^>]*rel=["\']canonical["\'][^>]*>/i', $html, $matches);
        $count = count($matches[0]);

        $href = '';

        if ($count === 1 && preg_match('/href=["\']([^"\']+)["\']/i', $matches[0][0], $hrefMatch)) {
            $href = $hrefMatch[1];
        }

        $isAbsolute = str_starts_with($href, 'http://') || str_starts_with($href, 'https://');
        $pass       = ($count === 1) && $isAbsolute;

        return [
            'result'   => $pass ? 'PASS' : 'FAIL',
            'target'   => 'html',
            'evidence' => sprintf('canonical_count=%d; href=%s', $count, $href !== '' ? $href : 'none'),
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
