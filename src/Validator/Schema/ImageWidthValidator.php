<?php
/**
 * AEG-TECH-026 article image width validator (alpha28, AEO/GEO item 5 step
 * 3; AEG-RULES v1.12 — owner decision 2026-11-13).
 *
 * Recommendation, not a requirement for every image (Technical standard
 * v4.6.3, Google Discover; Checklist v1.4): the article image of a
 * publication meant for a large preview is at least 1200 px wide. The
 * width of the real file (ArticleImageFacts; this site — on the server
 * disk), else the width declared in the markup. AEG never enlarges an
 * image: the editor uploads a larger original.
 *
 * NOT_APPLICABLE: no image in the AEG markup (else og:image) or its width
 * is not known.
 *
 * Severity NOTICE (registry; Quality score unchanged); repair: manual.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class ImageWidthValidator implements ValidatorInterface
{
	/** Width for a large preview, px. */
	private const MIN_WIDTH = 1200;

	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-026';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (html, post_id, url).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$html = (string) ($asset['html'] ?? '');
		if ($html === '' || ! class_exists(ArticleImageFacts::class)) {
			return self::result('NOT_APPLICABLE', __('rendered HTML not available', 'aeg-ai-entity-graph'));
		}

		$image = ArticleImageFacts::aegImage($html, (int) ($asset['post_id'] ?? 0), (string) ($asset['url'] ?? ''))
			?? ArticleImageFacts::ogImage($html);
		if (null === $image) {
			return self::result('NOT_APPLICABLE', __('the article has no image', 'aeg-ai-entity-graph'));
		}

		$file   = ArticleImageFacts::file($image['url']);
		$width  = $file['width'] > 0 ? $file['width'] : $image['width'];
		$height = $file['width'] > 0 ? $file['height'] : $image['height'];
		$name   = ArticleImageFacts::name($image['url']);

		if ($width <= 0) {
			return self::result('NOT_APPLICABLE', sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('width of image %s is unknown', 'aeg-ai-entity-graph'), $name));
		}

		if ($width < self::MIN_WIDTH) {
			return self::result(
				'FAIL',
				sprintf(
					/* translators: %s / %d: values filled in by the check, in this order. */ __('Article image %1$s — %2$d×%3$d, narrower than %4$d px: for a large preview (Google Discover) upload an original at least %5$d px wide. A recommendation, not a requirement for every post', 'aeg-ai-entity-graph'),
					$name,
					$width,
					$height,
					self::MIN_WIDTH,
					self::MIN_WIDTH
				)
			);
		}

		return self::result('PASS', sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('Article image %1$s — %2$d×%3$d (from %4$d px)', 'aeg-ai-entity-graph'), $name, $width, $height, self::MIN_WIDTH));
	}

	/**
	 * @param string $result   PASS | FAIL | NOT_APPLICABLE.
	 * @param string $evidence Evidence.
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	private static function result(string $result, string $evidence): array
	{
		return [
			'result'   => $result,
			'target'   => 'image',
			'evidence' => $evidence,
		];
	}
}
