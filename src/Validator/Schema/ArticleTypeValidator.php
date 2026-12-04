<?php
/**
 * AEG-TECH-030 article type is ambiguous validator (alpha28, AEO/GEO item
 * 7; AEG-RULES v1.12 — owner decision 2026-11-14).
 *
 * The categories of a post give different article types (Article /
 * NewsArticle / BlogPosting), there is no primary category (Yoast SEO, Rank
 * Math) and no choice in the AEG box: AEG writes Article and asks the
 * editor to decide (AEG\Support\ArticleType::resolve(), source
 * "ambiguous"). The type is never guessed by a priority.
 *
 * NOT_APPLICABLE: no post, a page-typed post (WebPage family), or the
 * article types are not loaded.
 *
 * Severity NOTICE (registry; Quality score unchanged); repair: manual.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class ArticleTypeValidator implements ValidatorInterface
{
	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-030';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (post_id).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$postId = (int) ($asset['post_id'] ?? 0);
		$post   = $postId > 0 ? get_post($postId) : null;

		if (! $post instanceof \WP_Post || ! class_exists('\AEG\Support\ArticleType')) {
			return self::result('NOT_APPLICABLE', __('post or article types not available', 'aeg-for-wordpress'));
		}
		if (class_exists('\AEG\Schema\ArticleMapper') && \AEG\Schema\ArticleMapper::usesPageTypes($post->post_type)) {
			return self::result('NOT_APPLICABLE', __('a page: its type is chosen in the AEG box (Page type)', 'aeg-for-wordpress'));
		}

		$resolved = \AEG\Support\ArticleType::resolve($post);

		if ('ambiguous' !== $resolved['source']) {
			return self::result('PASS', sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('Article type: %s (%s)', 'aeg-for-wordpress'), $resolved['type'], self::sourceText($resolved['source'])));
		}

		$parts = [];
		foreach ($resolved['categories'] as $termId => $type) {
			$term    = get_term((int) $termId, 'category');
			$parts[] = sprintf('«%s» — %s', $term instanceof \WP_Term ? $term->name : (string) $termId, $type);
		}

		return self::result(
			'FAIL',
			sprintf(
				/* translators: %s / %d: values filled in by the check, in this order. */ __('The post categories give different article types (%s) and no primary category is set — the markup uses Article. Choose the type in the AEG box of the post or set the primary category in the SEO plugin', 'aeg-for-wordpress'),
				implode(', ', $parts)
			)
		);
	}

	/**
	 * @param string $source ArticleType::resolve() source.
	 *
	 * @return string
	 */
	private static function sourceText(string $source): string
	{
		switch ($source) {
			case 'post':
				return __('chosen in the post', 'aeg-for-wordpress');
			case 'seo_post':
				return __('chosen for the post in the SEO plugin', 'aeg-for-wordpress');
			case 'primary':
				return __('by the primary category', 'aeg-for-wordpress');
			case 'single':
			case 'common':
				return __('by the category', 'aeg-for-wordpress');
			default:
				return __('by default', 'aeg-for-wordpress');
		}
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
			'target'   => 'post',
			'evidence' => $evidence,
		];
	}
}
