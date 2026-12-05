<?php
/**
 * AEG-TECH-016 Image Alt-Text validator.
 *
 * Checks that significant images (featured image + content images)
 * have non-empty alt attribute for accessibility (WCAG 2.1) and SEO.
 *
 * Checks:
 *   - Featured image (post thumbnail): the <img> inside the theme's
 *     featured-image block of the rendered HTML;
 *   - Images within post content: <img> tags of the raw post_content
 *     ($asset['content']).
 *
 * Ignores:
 *   - Theme/decorative images (logo, widgets, sidebar, author box /
 *     avatar, footer) — they are not part of post_content;
 *   - Emoji/smiley images.
 *
 * rev 2 (M10.7.1 verification, SVU.by post 840): content images were
 * taken from the rendered HTML by a regex running from the content
 * block to the first <img> ANYWHERE after it, so a sidebar thumbnail or
 * the theme's author-box avatar (alt='') was counted as a content image
 * (false WARNING once the author bio enabled the author box). Content
 * images now come from post_content only — flag-area == repair-area
 * (the editor fixes alt in the post / media library), same scope as
 * TECH-011 rev 3. No fallback to rendered HTML by design.
 *
 * Requirement: Technical Standard v4.6.0 §5.5 — "Все значимые изображения
 * публикации ОБЯЗАНЫ содержать описательный alt-текст для доступности
 * (WCAG 2.1) и интерпретации поисковыми системами".
 *
 * Severity: WARNING (affects accessibility and SEO, not AI-readiness core).
 *
 * @package AEG\Validator\Html
 * @since   1.0.0-alpha20
 */
declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\ValidatorInterface;

final class ImageAltTextValidator implements ValidatorInterface
{
    /**
     * @return string
     */
    public function getRuleId(): string
    {
        return 'AEG-TECH-016';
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

        // Significant images only, numbered within their own group.
        $significantImages = [];

        // 1. Featured image (post thumbnail): the <img> tag itself.
        if (preg_match_all(
            '/<div[^>]*class="[^"]*cm-featured-image[^"]*"[^>]*>.*?(<img\b[^>]*>)/is',
            $html,
            $featuredMatches,
            PREG_SET_ORDER
        )) {
            foreach ($featuredMatches as $number => $match) {
                $significantImages[] = [
                    'label' => 'featured #' . ($number + 1),
                    'tag'   => $match[1],
                ];
            }
        }

        // 2. Images in the post body: raw post_content only (rev 2).
        $content = (string) ($asset['content'] ?? '');
        if ($content !== '' && preg_match_all('/<img\b[^>]*>/i', $content, $contentMatches)) {
            $number = 0;
            foreach ($contentMatches[0] as $tag) {
                if (self::isEmoji($tag)) {
                    continue;
                }
                $number++;
                $significantImages[] = [
                    'label' => 'content #' . $number,
                    'tag'   => $tag,
                ];
            }
        }

        // If no significant images found.
        if ($significantImages === []) {
            return [
                'result'   => 'NOT_APPLICABLE',
                'target'   => 'html',
                'evidence' => __('no significant images (featured image or images in post content) found', 'aeg-ai-entity-graph'),
            ];
        }

        // Check alt attribute for each significant image.
        $imagesWithoutAlt = [];
        foreach ($significantImages as $image) {
            $alt = self::altValue($image['tag']);
            if (null === $alt) {
                $imagesWithoutAlt[] = $image['label'] . ' (missing)';
            } elseif (trim($alt) === '') {
                $imagesWithoutAlt[] = $image['label'];
            }
        }

        if ($imagesWithoutAlt === []) {
            return [
                'result'   => 'PASS',
                'target'   => 'html',
                'evidence' => sprintf(
                    /* translators: %d: number of significant images. */ __('all %d significant image(s) have non-empty alt attribute', 'aeg-ai-entity-graph'),
                    count($significantImages)
                ),
            ];
        }

        return [
            'result'   => 'FAIL',
            'target'   => 'html',
            'evidence' => sprintf(
                /* translators: %d: number of images, %s: list of image files. */ __('%1$d significant image(s) have empty or missing alt attribute: %2$s', 'aeg-ai-entity-graph'),
                count($imagesWithoutAlt),
                implode(', ', $imagesWithoutAlt)
            ),
        ];
    }

    /**
     * Alt attribute value of an <img> tag.
     *
     * Handles double-quoted, single-quoted and unquoted values, so an
     * apostrophe inside alt="…" is not mistaken for the closing quote.
     *
     * @param string $tag <img> tag.
     *
     * @return string|null Null when the attribute is absent.
     */
    private static function altValue(string $tag): ?string
    {
        if (! preg_match('/\salt\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $match)) {
            return null;
        }

        return $match[1] !== '' ? $match[1] : ($match[2] ?? '') . ($match[3] ?? '');
    }

    /**
     * Whether an <img> tag is an emoji / smiley image (ignored).
     *
     * @param string $tag <img> tag.
     *
     * @return bool
     */
    private static function isEmoji(string $tag): bool
    {
        return (bool) preg_match('/class\s*=\s*["\'][^"\']*\b(wp-smiley|emoji)\b/i', $tag)
            || false !== stripos($tag, 's.w.org/images/core/emoji');
    }
}
