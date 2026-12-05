<?php
/**
 * AEG-TECH-021 extension blocks without base duplicates validator
 * (M10.7.2 step 5, alpha25; AEG-RULES v1.10 — owner decision 2026-11-11,
 * variant B).
 *
 * A JSON-LD block other than AEG's that adds a content type to the page
 * (Event, FAQPage, HowTo, Product, Review, Recipe, VideoObject…) must not
 * repeat the base properties of the AEG article: headline, datePublished,
 * author, publisher, description — usually a sign of markup copied from a
 * generator, which gives search engines the same facts twice.
 *
 * Checked: nodes of the other blocks whose @type is neither Article /
 * NewsArticle (SCHEMA-012 jurisdiction — one reason, one warning) nor a
 * page / site node: the WebPage family, WebSite, Organization, Person,
 * ImageObject, BreadcrumbList and their helper types are skipped whoever
 * prints them. So the WebPage of Yoast SEO (same description and date as
 * the article by design: AEG takes the description from the SEO plugin)
 * is never a warning, with or without the yoast-schema-graph class (a
 * minifier may strip it, Gusar.by). A node typed both WebPage and FAQPage
 * (Yoast FAQ block) is a page node.
 *
 * "Repeats" means the same value: text compared without HTML, case and
 * extra whitespace; dates as moments (time zone notation does not
 * matter); author / publisher by @id or name. The AEG node: @id
 * "…#article-{post_id}" (posts) or the page URL with a headline (pages).
 *
 * NOT_APPLICABLE: a single JSON-LD block, no AEG article / page node, or
 * no content-type node in the other blocks.
 *
 * Severity WARNING (registry); repair: manual.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha25
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class ExtensionBaseDupValidator implements ValidatorInterface
{
	/** Article types: duplicates are SCHEMA-012's. */
	private const ARTICLE_TYPES = [ 'Article', 'NewsArticle', 'BlogPosting' ]; // alpha28: BlogPosting

	/** Page / site node types (and their helper types): never checked. */
	private const PAGE_SITE_TYPES = [
		'WebPage', 'AboutPage', 'ContactPage', 'CollectionPage', 'ItemPage', 'ProfilePage',
		'SearchResultsPage', 'CheckoutPage', 'MedicalWebPage', 'RealEstateListing',
		'WebSite', 'Organization', 'NewsMediaOrganization', 'Corporation', 'EducationalOrganization',
		'GovernmentOrganization', 'NGO', 'Person', 'ImageObject', 'BreadcrumbList', 'ListItem',
		'SearchAction', 'ReadAction', 'EntryPoint', 'PropertyValueSpecification',
		'SiteNavigationElement', 'WPHeader', 'WPFooter', 'WPSideBar', 'SpeakableSpecification',
	];

	/** Base properties of the AEG article. */
	private const BASE_PROPERTIES = [ 'headline', 'datePublished', 'author', 'publisher', 'description' ];

	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-021';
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
			return self::result('NOT_APPLICABLE', __('rendered HTML not available', 'aeg-ai-entity-graph'));
		}

		$blocks = JsonLdExtractor::decodeBlocks($html);

		if (count($blocks) < 2) {
			return self::result('NOT_APPLICABLE', __('single JSON-LD block on the page', 'aeg-ai-entity-graph'));
		}

		$postId = (int) ($asset['post_id'] ?? 0);
		$url    = (string) ($asset['url'] ?? '');
		[ $baseBlock, $base ] = self::baseNode($blocks, $postId, $url);

		if (null === $base) {
			return self::result('NOT_APPLICABLE', __('AEG article / page node not found in JSON-LD', 'aeg-ai-entity-graph'));
		}

		$checked    = 0;
		$duplicates = [];

		foreach ($blocks as $index => $block) {
			if ($index === $baseBlock) {
				continue;
			}

			foreach (JsonLdExtractor::flattenNodes([ $block ]) as $node) {
				$types = JsonLdExtractor::typesOf($node);

				if ($types === []
					|| array_intersect($types, self::ARTICLE_TYPES) !== []
					|| array_intersect($types, self::PAGE_SITE_TYPES) !== []
				) {
					continue;
				}

				$checked++;
				$repeated = self::repeated($node, $base);

				if ($repeated !== []) {
					$duplicates[] = sprintf('%s: %s', implode('/', $types), implode(', ', $repeated));
				}
			}
		}

		if ($checked === 0) {
			return self::result('NOT_APPLICABLE', __('no content-type nodes in the other JSON-LD blocks (page / site nodes are not checked)', 'aeg-ai-entity-graph'));
		}

		if ($duplicates !== []) {
			return self::result(
				'FAIL',
				sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('Additional markup repeats properties of the AEG article — %s', 'aeg-ai-entity-graph'), implode('; ', $duplicates))
			);
		}

		return self::result(
			'PASS',
			sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('Additional markup (%d nodes) does not repeat properties of the AEG article', 'aeg-ai-entity-graph'), $checked)
		);
	}

	/**
	 * AEG article node (@id …#article-{post_id}) or page node (@id = URL
	 * with a headline) and the index of its block.
	 *
	 * @param array<int, mixed> $blocks Decoded blocks.
	 * @param int               $postId Post ID.
	 * @param string            $url    Post URL.
	 *
	 * @return array{0: int|null, 1: array<string, mixed>|null}
	 */
	private static function baseNode(array $blocks, int $postId, string $url): array
	{
		$suffix = '#article-' . $postId;

		foreach ($blocks as $index => $block) {
			foreach (JsonLdExtractor::flattenNodes([ $block ]) as $node) {
				$id = isset($node['@id']) && is_string($node['@id']) ? $node['@id'] : '';

				if ($id === '') {
					continue;
				}

				if (($postId > 0 && str_ends_with($id, $suffix))
					|| ($url !== '' && $id === $url && isset($node['headline']))
				) {
					return [ $index, $node ];
				}
			}
		}

		return [ null, null ];
	}

	/**
	 * Base properties of the AEG node that the node repeats.
	 *
	 * @param array<string, mixed> $node Node.
	 * @param array<string, mixed> $base AEG node.
	 *
	 * @return string[]
	 */
	private static function repeated(array $node, array $base): array
	{
		$repeated = [];

		foreach (self::BASE_PROPERTIES as $property) {
			if (! isset($node[ $property ], $base[ $property ])) {
				continue;
			}

			$same = match ($property) {
				'headline', 'description' => self::text($node[ $property ]) !== '' && self::text($node[ $property ]) === self::text($base[ $property ]),
				'datePublished'           => self::moment($node[ $property ]) !== null && self::moment($node[ $property ]) === self::moment($base[ $property ]),
				default                   => self::reference($node[ $property ]) !== '' && self::reference($node[ $property ]) === self::reference($base[ $property ]),
			};

			if ($same) {
				$repeated[] = $property;
			}
		}

		return $repeated;
	}

	/**
	 * Text without HTML, case and extra whitespace ('' for non-strings).
	 *
	 * @param mixed $value Value.
	 *
	 * @return string
	 */
	private static function text(mixed $value): string
	{
		if (! is_string($value)) {
			return '';
		}

		$text = wp_strip_all_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		$text = (string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text);

		return mb_strtolower(trim($text), 'UTF-8');
	}

	/**
	 * Date as a Unix moment, or null.
	 *
	 * @param mixed $value Value.
	 *
	 * @return int|null
	 */
	private static function moment(mixed $value): ?int
	{
		if (! is_string($value) || trim($value) === '') {
			return null;
		}

		$time = strtotime($value);

		return false === $time ? null : $time;
	}

	/**
	 * Comparison key of a reference: @id, else name, else the string.
	 *
	 * @param mixed $value Value.
	 *
	 * @return string
	 */
	private static function reference(mixed $value): string
	{
		if (is_string($value)) {
			return 's:' . self::text($value);
		}

		if (! is_array($value)) {
			return '';
		}

		if (array_is_list($value)) {
			$keys = array_filter(array_map(static fn (mixed $item): string => self::reference($item), $value));
			sort($keys);

			return implode('|', $keys);
		}

		if (isset($value['@id']) && is_string($value['@id']) && $value['@id'] !== '') {
			return 'id:' . $value['@id'];
		}

		if (isset($value['name']) && is_string($value['name'])) {
			$name = self::text($value['name']);

			return $name !== '' ? 'name:' . $name : '';
		}

		return '';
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
			'target'   => 'json-ld',
			'evidence' => $evidence,
		];
	}
}
