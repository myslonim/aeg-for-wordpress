<?php
/**
 * AEG-TECH-015 Social Preview Cards validator.
 *
 * Checks that the rendered HTML contains the minimum set of meta tags
 * required for proper link preview on Twitter/X, Telegram, Discord,
 * Slack, Facebook, VK, and other social messengers.
 *
 * Required tags (at least one complete set):
 *   - Open Graph: og:title, og:description, og:image
 *   - OR Twitter Cards: twitter:card, twitter:title, twitter:description, twitter:image
 *
 * Requirement: Technical Standard v4.6.0 §5.4 — "Страница публикации ОБЯЗАНА
 * содержать метатеги для корректного превью при расшаривании в социальных сетях
 * и мессенджерах".
 *
 * Rationale: Absence of these tags does not block indexing or AI-readiness,
 * but results in poor or missing previews when the URL is shared. This affects
 * click-through rate from social channels, not search ranking.
 *
 * Severity: WARNING (affects social sharing UX, not core AI-readiness).
 *
 * @package AEG\Validator\Html
 * @since   1.0.0-alpha20
 */
declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\ValidatorInterface;

final class SocialPreviewValidator implements ValidatorInterface
{
    /**
     * @return string
     */
    public function getRuleId(): string
    {
        return 'AEG-TECH-015';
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

        // Check for Open Graph tags (widely supported fallback).
        $hasOgTitle = (bool) preg_match('/<meta\s+[^>]*property=["\']og:title["\'][^>]*>/i', $html);
        $hasOgDescription = (bool) preg_match('/<meta\s+[^>]*property=["\']og:description["\'][^>]*>/i', $html);
        $hasOgImage = (bool) preg_match('/<meta\s+[^>]*property=["\']og:image["\'][^>]*>/i', $html);

        // Check for Twitter Card tags.
        $hasTwitterCard = (bool) preg_match('/<meta\s+[^>]*name=["\']twitter:card["\'][^>]*>/i', $html);
        $hasTwitterTitle = (bool) preg_match('/<meta\s+[^>]*name=["\']twitter:title["\'][^>]*>/i', $html);
        $hasTwitterDescription = (bool) preg_match('/<meta\s+[^>]*name=["\']twitter:description["\'][^>]*>/i', $html);
        $hasTwitterImage = (bool) preg_match('/<meta\s+[^>]*name=["\']twitter:image["\'][^>]*>/i', $html);

        // Evaluate: either full Twitter Cards OR full Open Graph.
        $hasFullTwitter = $hasTwitterCard && $hasTwitterTitle && $hasTwitterDescription && $hasTwitterImage;
        $hasFullOg = $hasOgTitle && $hasOgDescription && $hasOgImage;

        if ($hasFullTwitter) {
            return [
                'result'   => 'PASS',
                'target'   => 'html',
                'evidence' => __('Twitter Card meta tags present (twitter:card, title, description, image)', 'aeg-ai-entity-graph'),
            ];
        }

        if ($hasFullOg) {
            return [
                'result'   => 'PASS',
                'target'   => 'html',
                'evidence' => __('Open Graph meta tags present (og:title, og:description, og:image); used as fallback by most messengers', 'aeg-ai-entity-graph'),
            ];
        }

        // Partial presence — report what is missing.
        $missing = [];
        if (!$hasTwitterTitle && !$hasOgTitle) {
            $missing[] = __('title (twitter:title or og:title)', 'aeg-ai-entity-graph');
        }
        if (!$hasTwitterDescription && !$hasOgDescription) {
            $missing[] = __('description (twitter:description or og:description)', 'aeg-ai-entity-graph');
        }
        if (!$hasTwitterImage && !$hasOgImage) {
            $missing[] = __('image (twitter:image or og:image)', 'aeg-ai-entity-graph');
        }
        if (!$hasTwitterCard) {
            $missing[] = __('twitter:card type', 'aeg-ai-entity-graph');
        }

        return [
            'result'   => 'FAIL',
            'target'   => 'html',
            'evidence' => sprintf(
                /* translators: %s: list of missing tags. */ __('Social preview tags incomplete: missing %s', 'aeg-ai-entity-graph'),
                implode(', ', $missing)
            ),
        ];
    }
}