<?php
/**
 * AEG-TECH-006 Article Schema (raw markup validator).
 *
 * Implements the registry Condition verbatim: a JSON-LD node typed
 * Article / NewsArticle / BlogPosting must be present in the rendered
 * document — regardless of origin (AEG-generated block or third-party
 * markup). Closes the feedback loop for admins: the plugin now sees
 * the page-level Article schema, not only its internal document.
 *
 * NOT_APPLICABLE for a page typed from the WebPage family (WebPage,
 * AboutPage, ContactPage, CollectionPage — RICH-ARTICLE-DESIGN v1.4
 * §3.3.4): such a page is not an article, so a missing Article node is
 * expected, not a defect. The type comes from ArticleMapper, the same
 * decision as the markup.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha11
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class ArticleSchemaValidator implements ValidatorInterface
{
	/** Accepted article types (registry Condition). */
	private const ARTICLE_TYPES = [ 'Article', 'NewsArticle', 'BlogPosting' ];

	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-006';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (html).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$postId = (int) ($asset['post_id'] ?? 0);
		if ($postId > 0 && class_exists('\AEG\Schema\ArticleMapper')) {
			$type = \AEG\Schema\ArticleMapper::resolveTypeForPost($postId);
			if (\AEG\Schema\ArticleMapper::isPageType($type)) {
				return [
					'result'   => 'NOT_APPLICABLE',
					'target'   => 'json-ld',
					'evidence' => sprintf(/* translators: %s: page type. */ __('page typed %s, not an article', 'aeg-ai-entity-graph'), $type),
				];
			}
		}

		$html  = (string) ($asset['html'] ?? '');
		$nodes = JsonLdExtractor::flattenNodes(JsonLdExtractor::decodeBlocks($html));
		$found = JsonLdExtractor::findByTypes($nodes, self::ARTICLE_TYPES);

		if ($found === []) {
			return [
				'result'   => 'FAIL',
				'target'   => 'json-ld',
				'evidence' => __('no JSON-LD node of type Article/NewsArticle/BlogPosting', 'aeg-ai-entity-graph'),
			];
		}

		$types = [];
		foreach ($found as $node) {
			foreach (JsonLdExtractor::typesOf($node) as $type) {
				if (in_array($type, self::ARTICLE_TYPES, true)) {
					$types[] = $type;
				}
			}
		}

		return [
			'result'   => 'PASS',
			'target'   => 'json-ld',
			'evidence' => sprintf(/* translators: %s: article types, %d: number of nodes. */ __('article schema present: %1$s (%2$d node(s))', 'aeg-ai-entity-graph'), implode(',', array_unique($types)), count($found)),
		];
	}
} 