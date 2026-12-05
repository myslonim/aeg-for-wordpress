<?php
/**
 * AEG-TECH-022 manual markup — transition helper (alpha28; owner decision
 * 2026-11-12: manual JSON-LD blocks are phased out, AEG gives the markup,
 * manual blocks stay only for rare fine-tuning).
 *
 * Reads every JSON-LD block of the page that is neither AEG's (the block
 * with the AEG article / page node) nor an SEO plugin's (Yoast SEO, Rank
 * Math, All in One SEO: script class, or Yoast "/#/schema/" / Rank Math
 * "#richSnippet" ids — a minifier may strip the class). Each node of such a
 * "manual" block falls into one group:
 *
 * - can be removed — AEG already gives it: the article (Article family),
 *   the page / site (WebPage family, WebSite), FAQPage when AEG has an FAQ,
 *   a person / organization / place that AEG shows (same @id, the same
 *   sameAs link — Wikidata item compared by Q-number — or the same name,
 *   word order, case, ё/е and quotes ignored); properties only the manual
 *   node has (address, telephone…) are listed, to be moved before removal;
 * - not found by AEG on this post — a person / organization / place AEG does
 *   not show here: add it to the Site Dictionary (or a spelling variant of
 *   an existing entry), then the node can be removed;
 * - FAQ without questions on the page — a manual FAQPage while AEG finds no
 *   FAQ: either the questions are not laid out as an FAQ (heading
 *   «Часто задаваемые вопросы», questions in h3) or they are not on the
 *   page at all (markup of invisible content — Technical standard §4.1);
 * - AEG does not do it — any other type (Service, Offer, LocalBusiness,
 *   HowTo, Event, Product, BreadcrumbList…): fine-tuning, kept.
 *
 * FAIL (NOTICE: counted, does not lower the Score) when something can be
 * removed, added to the dictionary or is an FAQ without questions; PASS when
 * the page has no manual blocks or only fine-tuning; NOT_APPLICABLE without
 * rendered HTML or without the AEG node.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class ManualMarkupValidator implements ValidatorInterface
{
	/** Article family: the AEG article already describes the publication. */
	private const ARTICLE_TYPES = [
		'Article', 'NewsArticle', 'BlogPosting', 'TechArticle', 'Report', 'ScholarlyArticle',
		'SocialMediaPosting', 'LiveBlogPosting', 'AnalysisNewsArticle', 'ReportageNewsArticle',
		'OpinionNewsArticle', 'BackgroundNewsArticle', 'ReviewNewsArticle', 'AskPublicNewsArticle',
	];

	/** Page / site nodes: given by AEG and the SEO plugin. */
	private const PAGE_TYPES = [
		'WebPage', 'AboutPage', 'ContactPage', 'CollectionPage', 'ItemPage', 'ProfilePage',
		'SearchResultsPage', 'WebSite',
	];

	/** Entity types AEG shows from the Site Dictionary (LocalBusiness & co. are fine-tuning). */
	private const ENTITY_TYPES = [
		'Person', 'Organization', 'Corporation', 'NGO', 'GovernmentOrganization',
		'EducationalOrganization', 'NewsMediaOrganization', 'SportsOrganization',
		'Place', 'Country', 'City', 'State', 'AdministrativeArea', 'Continent',
		'Thing', 'Vehicle', 'VisualArtwork', 'Book', 'CreativeWork', // alpha28: tab "Things"
		'DefinedTerm', // alpha28: tab "Terms"
	];

	/** Longest list printed per group; the rest is "и ещё N". */
	private const LIST_MAX = 8;

	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-022';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (html, post_id, url).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$html = (string) ($asset['html'] ?? '');
		if ($html === '') {
			return self::result('NOT_APPLICABLE', __('rendered HTML not available', 'aeg-ai-entity-graph'));
		}

		$blocks = self::blocks($html);
		$postId = (int) ($asset['post_id'] ?? 0);
		$url    = (string) ($asset['url'] ?? '');

		$aegIndex = self::aegBlockIndex($blocks, $postId, $url);
		if (null === $aegIndex) {
			return self::result('NOT_APPLICABLE', __('AEG article / page node not found in JSON-LD', 'aeg-ai-entity-graph'));
		}

		$aegNodes   = JsonLdExtractor::flattenNodes([ $blocks[ $aegIndex ]['data'] ]);
		$aegFaq     = JsonLdExtractor::findByTypes($aegNodes, [ 'FAQPage' ]) !== [];
		$aegEntities = [];
		foreach ($aegNodes as $node) {
			if (array_intersect(JsonLdExtractor::typesOf($node), self::ENTITY_TYPES) !== []) {
				$aegEntities[] = [
					'keys' => self::keys($node),
					'node' => $node,
				];
			}
		}

		$remove   = [];
		$add      = [];
		$faqEmpty = [];
		$other    = [];
		$manual   = 0;

		foreach ($blocks as $index => $block) {
			if ($index === $aegIndex || $block['plugin']) {
				continue;
			}
			$manual++;

			foreach (JsonLdExtractor::flattenNodes([ $block['data'] ]) as $node) {
				$types = JsonLdExtractor::typesOf($node);
				if ($types === []) {
					continue;
				}
				$label = implode('/', $types);
				$name  = self::label($node);

				if (array_intersect($types, self::ARTICLE_TYPES) !== []) {
					$remove[] = sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('%s (article — AEG gives it)', 'aeg-ai-entity-graph'), $label);
				} elseif (array_intersect($types, self::PAGE_TYPES) !== []) {
					$remove[] = sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('%s (page / site — AEG and the SEO plugin give them)', 'aeg-ai-entity-graph'), $label);
				} elseif (in_array('FAQPage', $types, true)) {
					$count = self::questionCount($node);
					if ($aegFaq) {
						$remove[] = sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('FAQPage, questions: %d (AEG gives the FAQ)', 'aeg-ai-entity-graph'), $count);
					} else {
						$faqEmpty[] = sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('FAQPage, questions: %d', 'aeg-ai-entity-graph'), $count);
					}
				} elseif (array_intersect($types, self::ENTITY_TYPES) !== []) {
					$match = self::matching(self::keys($node), $aegEntities);
					if (null === $match) {
						$add[] = sprintf('%s «%s»', $label, $name);
					} else {
						// Data only the manual node has: compare before removing it.
						$extra = array_values(array_diff(array_keys($node), array_keys($match), [ '@context' ]));
						$remove[] = $extra === []
							? sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('%1$s «%2$s» (AEG has it)', 'aeg-ai-entity-graph'), $label, $name)
							: sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('%1$s «%2$s» (AEG has it; only in the manual node: %3$s)', 'aeg-ai-entity-graph'), $label, $name, implode(', ', array_slice($extra, 0, 6)) . (count($extra) > 6 ? '…' : ''));
					}
				} else {
					$other[ $label ] = ($other[ $label ] ?? 0) + 1;
				}
			}
		}

		if (0 === $manual) {
			return self::result('PASS', __('No manual markup on the page', 'aeg-ai-entity-graph'));
		}

		$otherList = [];
		foreach ($other as $label => $count) {
			$otherList[] = $count > 1 ? sprintf('%s ×%d', $label, $count) : $label;
		}

		if ($remove === [] && $add === [] && $faqEmpty === []) {
			return self::result(
				'PASS',
				__('Manual markup — only what AEG does not do (fine-tuning): ', 'aeg-ai-entity-graph') . ($otherList !== [] ? implode(', ', $otherList) : __('no nodes', 'aeg-ai-entity-graph'))
			);
		}

		$parts = [];
		if ($remove !== []) {
			$parts[] = __('can be removed — ', 'aeg-ai-entity-graph') . self::listed($remove);
		}
		if ($add !== []) {
			$parts[] = __('AEG did not find on this post (add to the AEG Site Dictionary or to the spelling variants of a Dictionary entry, then remove from the manual markup) — ', 'aeg-ai-entity-graph') . self::listed($add);
		}
		if ($faqEmpty !== []) {
			$parts[] = __('FAQ that AEG did not find on the page (format the questions as a block headed “Frequently asked questions” with the questions in h3; if the page has no questions, remove the markup) — ', 'aeg-ai-entity-graph') . self::listed($faqEmpty);
		}
		if ($otherList !== []) {
			$parts[] = __('AEG does not do this (keep as fine-tuning) — ', 'aeg-ai-entity-graph') . self::listed($otherList);
		}

		return self::result('FAIL', __('Manual markup: ', 'aeg-ai-entity-graph') . implode('; ', $parts));
	}

	/**
	 * JSON-LD blocks with their kind: decoded data and whether an SEO plugin
	 * printed it.
	 *
	 * @param string $html Rendered HTML.
	 *
	 * @return array<int, array{data: array<mixed>, plugin: bool}>
	 */
	private static function blocks(string $html): array
	{
		$blocks = [];
		if (! preg_match_all('#<script([^>]*)type=["\']application/ld\+json["\']([^>]*)>(.*?)</script>#is', $html, $matches, PREG_SET_ORDER)) {
			return $blocks;
		}
		foreach ($matches as $match) {
			$attributes = $match[1] . ' ' . $match[2];
			$raw        = html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$decoded    = json_decode($raw, true);
			if (! is_array($decoded)) {
				continue;
			}
			$plugin = 1 === preg_match('#yoast-schema-graph|rank-math-schema|aioseo-schema#i', $attributes)
				|| str_contains($raw, '/#/schema/')
				|| str_contains($raw, '#richSnippet');
			$blocks[] = [
				'data'   => $decoded,
				'plugin' => $plugin,
			];
		}
		return $blocks;
	}

	/**
	 * Index of the block with the AEG article node (@id …#article-{post_id})
	 * or page node (@id = page URL with a headline), as TECH-021 finds it.
	 *
	 * @param array<int, array{data: array<mixed>, plugin: bool}> $blocks Blocks.
	 * @param int                                                 $postId Post ID.
	 * @param string                                              $url    Post URL.
	 *
	 * @return int|null
	 */
	private static function aegBlockIndex(array $blocks, int $postId, string $url): ?int
	{
		$suffix = '#article-' . $postId;
		foreach ($blocks as $index => $block) {
			if ($block['plugin']) {
				continue;
			}
			foreach (JsonLdExtractor::flattenNodes([ $block['data'] ]) as $node) {
				$id = isset($node['@id']) && is_string($node['@id']) ? $node['@id'] : '';
				if ($id === '') {
					continue;
				}
				if (($postId > 0 && str_ends_with($id, $suffix))
					|| ($url !== '' && $id === $url && isset($node['headline']))
				) {
					return $index;
				}
			}
		}
		return null;
	}

	/**
	 * Comparison keys of an entity node: @id, sameAs links, names.
	 *
	 * @param array<string, mixed> $node Node.
	 *
	 * @return array{ids: string[], links: string[], names: string[]}
	 */
	private static function keys(array $node): array
	{
		$ids = [];
		if (isset($node['@id']) && is_string($node['@id']) && $node['@id'] !== '') {
			$ids[] = $node['@id'];
		}

		$links = [];
		$same  = $node['sameAs'] ?? [];
		foreach (is_array($same) ? $same : [ $same ] as $link) {
			if (is_string($link) && '' !== ($key = self::linkKey($link))) {
				$links[] = $key;
			}
		}

		$names = [];
		foreach ([ 'name', 'alternateName' ] as $property) {
			$value = $node[ $property ] ?? null;
			foreach (is_array($value) ? $value : [ $value ] as $name) {
				if (is_string($name) && '' !== ($key = self::nameKey($name))) {
					$names[] = $key;
				}
			}
		}

		return [
			'ids'   => $ids,
			'links' => $links,
			'names' => $names,
		];
	}

	/**
	 * The AEG entity node the manual entity matches (same @id, sameAs link
	 * or name), or null.
	 *
	 * @param array{ids: string[], links: string[], names: string[]} $keys Manual node keys.
	 * @param array<int, array{keys: array{ids: string[], links: string[], names: string[]}, node: array<string, mixed>}> $aeg AEG entities.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function matching(array $keys, array $aeg): ?array
	{
		foreach ($aeg as $entity) {
			if (array_intersect($keys['ids'], $entity['keys']['ids']) !== []
				|| array_intersect($keys['links'], $entity['keys']['links']) !== []
				|| array_intersect($keys['names'], $entity['keys']['names']) !== []
			) {
				return $entity['node'];
			}
		}
		return null;
	}

	/**
	 * Link key: Wikidata item as wd:Q…, other links host + path without
	 * scheme, "www." and trailing slash, lower case.
	 *
	 * @param string $link Link.
	 *
	 * @return string
	 */
	private static function linkKey(string $link): string
	{
		$link = trim($link);
		if (1 === preg_match('#wikidata\.org/(?:wiki|entity)/(Q\d+)#i', $link, $match)) {
			return 'wd:' . strtoupper($match[1]);
		}
		$link = (string) preg_replace('#^https?://(?:www\.)?#i', '', $link);
		return mb_strtolower(rtrim($link, '/'), 'UTF-8');
	}

	/**
	 * Name key: lower case, ё = е, without quotes and punctuation, words in
	 * alphabetical order ("Жигарловский Юрий Анатольевич" = "Юрий Анатольевич
	 * Жигарловский").
	 *
	 * @param string $name Name.
	 *
	 * @return string
	 */
	private static function nameKey(string $name): string
	{
		$name  = mb_strtolower(wp_strip_all_tags(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'UTF-8');
		$name  = str_replace('ё', 'е', $name);
		$name  = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name);
		$words = array_filter(explode(' ', trim($name)), static fn (string $word): bool => $word !== '');
		sort($words);
		return implode(' ', $words);
	}

	/**
	 * Display name of a node (name, else headline, else @id).
	 *
	 * @param array<string, mixed> $node Node.
	 *
	 * @return string
	 */
	private static function label(array $node): string
	{
		foreach ([ 'name', 'headline', '@id' ] as $property) {
			if (isset($node[ $property ]) && is_string($node[ $property ]) && trim($node[ $property ]) !== '') {
				$text = trim(wp_strip_all_tags($node[ $property ]));
				return mb_strlen($text, 'UTF-8') > 60 ? mb_substr($text, 0, 60, 'UTF-8') . '…' : $text;
			}
		}
		return '—';
	}

	/**
	 * Number of questions of an FAQPage node.
	 *
	 * @param array<string, mixed> $node FAQPage node.
	 *
	 * @return int
	 */
	private static function questionCount(array $node): int
	{
		$main = $node['mainEntity'] ?? [];
		if (! is_array($main)) {
			return 0;
		}
		return array_is_list($main) ? count($main) : 1;
	}

	/**
	 * Comma list, at most LIST_MAX items, then "и ещё N".
	 *
	 * @param string[] $items Items.
	 *
	 * @return string
	 */
	private static function listed(array $items): string
	{
		$items = array_values(array_unique($items));
		$shown = array_slice($items, 0, self::LIST_MAX);
		$rest  = count($items) - count($shown);
		return implode(', ', $shown) . ($rest > 0 ? sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __(' and %d more', 'aeg-ai-entity-graph'), $rest) : '');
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
