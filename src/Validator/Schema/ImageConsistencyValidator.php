<?php
/**
 * AEG-TECH-025 article image consistency validator (alpha28, AEO/GEO item 5
 * step 3; AEG-RULES v1.12 — owner decision 2026-11-13).
 *
 * The image of the AEG article, og:image and the featured image the theme
 * shows must be one picture (Checklist v1.4; Instruction Schema.org v2.3.9
 * step 10):
 * - the same file (a resized copy or webp variant on the page is fine);
 * - the file opens (this site: on the server disk; another site: HEAD);
 * - width / height in the markup and og:image:width / og:image:height are
 *   the real size of the file;
 * - the markup and og:image carry the full-size file, not a resized copy
 *   when a larger original exists.
 * Facts: ArticleImageFacts.
 *
 * NOT_APPLICABLE: no HTML or no image in the AEG markup.
 *
 * Severity WARNING (registry); repair: manual.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class ImageConsistencyValidator implements ValidatorInterface
{
	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-025';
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

		$postId = (int) ($asset['post_id'] ?? 0);
		$aeg    = ArticleImageFacts::aegImage($html, $postId, (string) ($asset['url'] ?? ''));
		if (null === $aeg) {
			return self::result('NOT_APPLICABLE', __('the AEG markup has no article image', 'aeg-ai-entity-graph'));
		}

		$og       = ArticleImageFacts::ogImage($html);
		$featured = ArticleImageFacts::featuredSrc($html, $postId);
		$problems = self::imageFileProblems(__('image in the AEG markup', 'aeg-ai-entity-graph'), $aeg);

		if (null !== $og) {
			$problems = array_merge($problems, self::imageFileProblems('og:image', $og));
			if (ArticleImageFacts::sameFileKey($og['url']) !== ArticleImageFacts::sameFileKey($aeg['url'])) {
				$problems[] = sprintf(
					/* translators: %s / %d: values filled in by the check, in this order. */ __('the AEG markup and og:image have different images (%1$s and %2$s) — previews in social networks and in search will not show the image of the markup', 'aeg-ai-entity-graph'),
					ArticleImageFacts::name($aeg['url']),
					ArticleImageFacts::name($og['url'])
				);
			}
		}

		if ('' !== $featured && ArticleImageFacts::sameFileKey($featured) !== ArticleImageFacts::sameFileKey($aeg['url'])) {
			$problems[] = sprintf(
				/* translators: %s / %d: values filled in by the check, in this order. */ __('the main image on the page (%1$s) is not the one in the AEG markup (%2$s)', 'aeg-ai-entity-graph'),
				ArticleImageFacts::name($featured),
				ArticleImageFacts::name($aeg['url'])
			);
		}

		if ($problems !== []) {
			return self::result('FAIL', __('Article image: ', 'aeg-ai-entity-graph') . implode('; ', $problems));
		}

		$file    = ArticleImageFacts::file($aeg['url']);
		$size    = $file['width'] > 0 ? sprintf(' %d×%d', $file['width'], $file['height']) : '';
		$sources = array_filter([
			__('AEG markup', 'aeg-ai-entity-graph'),
			null !== $og ? 'og:image' : '',
			'' !== $featured ? __('image on the page', 'aeg-ai-entity-graph') : '',
		]);

		return self::result(
			'PASS',
			sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('Article image is consistent: %1$s%2$s — %3$s', 'aeg-ai-entity-graph'), ArticleImageFacts::name($aeg['url']), $size, implode(', ', $sources))
		);
	}

	/**
	 * Problems of one image source: file opens, real size, full size.
	 *
	 * @param string                                      $label Source.
	 * @param array{url: string, width: int, height: int} $image Declared image.
	 *
	 * @return string[]
	 */
	private static function imageFileProblems(string $label, array $image): array
	{
		$file = ArticleImageFacts::file($image['url']);
		$name = ArticleImageFacts::name($image['url']);

		if (false === $file['exists']) {
			return [ sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('%1$s — file %2$s does not open', 'aeg-ai-entity-graph'), $label, $name) ];
		}

		$problems = [];
		if ($image['width'] > 0 && $file['width'] > 0
			&& ($image['width'] !== $file['width'] || ($image['height'] > 0 && $image['height'] !== $file['height']))
		) {
			$problems[] = sprintf(
				/* translators: %s / %d: values filled in by the check, in this order. */ __('%1$s — %2$d×%3$d given, the file %4$s is %5$d×%6$d', 'aeg-ai-entity-graph'),
				$label,
				$image['width'],
				$image['height'],
				$name,
				$file['width'],
				$file['height']
			);
		}

		$original = ArticleImageFacts::largerOriginal($image['url']);
		if ('' !== $original) {
			$full       = ArticleImageFacts::file($original);
			$problems[] = sprintf(
				/* translators: %s / %d: values filled in by the check, in this order. */ __('%1$s — a reduced copy %2$s, a larger original exists: %3$s %4$d×%5$d', 'aeg-ai-entity-graph'),
				$label,
				$name,
				ArticleImageFacts::name($original),
				$full['width'],
				$full['height']
			);
		}

		return $problems;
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
