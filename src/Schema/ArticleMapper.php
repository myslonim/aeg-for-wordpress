<?php
/**
 * Article Mapper (SCHEMA-ENGINE-DESIGN §3.3, §5.1, M8.2; RICH-ARTICLE-DESIGN §3, M10.7.1).
 *
 * Maps the Article system node (plus author / publisher / WebSite
 * references) into a SchemaArticle node. Blocking fields of
 * AEG-SCHEMA-008 (@type, @id, headline, datePublished, url, author,
 * publisher) are populated when present in the graph; missing values
 * are omitted (omission over emptiness, §2.5) and flagged by the
 * Schema Validator (M8.6). Nothing is invented (§2.4).
 *
 * Identity and references (M8, restored in M10.7.1-fix):
 * - @id        {canonical_url}#article-{post_id} via SchemaUriBuilder;
 * - author     Article—author→user:{id}      → {home}/#person-{id};
 * - publisher  Article—publisher→publisher:… → {home}/#organization;
 * - isPartOf   site node present              → {home}/#website.
 * References are SchemaReference objects (never raw graph node ids),
 * so the Schema Validator can check them (AEG-SCHEMA-003/004).
 *
 * Dates come from the graph (properties.date_published_gmt /
 * date_modified_gmt, else the site-local date_published / date_modified)
 * and are formatted as ISO 8601 in UTC, +00:00 (alpha27, variant Г
 * step 4; before: the site offset, mysql2date 'c'; RICH-ARTICLE-DESIGN §2.4).
 *
 * No bare `name` next to `headline` (§5.1; M8.5 smoke guard
 * «article no bare name»).
 *
 * M10.7.1 enrichment (RICH-ARTICLE-DESIGN §3):
 * - @type via filter `aeg_article_type` (default 'Article'; args:
 *   post, category slugs; allowed: Article, NewsArticle — §3.3);
 *   the documented legacy filter `aeg_schema_article_type`
 *   (SCHEMA-ENGINE-DESIGN §7.1) is still applied afterwards;
 * - description / wordCount from the post context, omitted when
 *   empty / 0 (§3.1.3, §3.2.2);
 * - image: from the graph with its actual width / height — featured
 *   image → first content image of at least 50K pixels (GraphBuilder
 *   reads the 'full' size) → omission; no site-logo fallback (§3.4.1,
 *   v1.5).
 *
 * M10.7.2 (RICH-ARTICLE-DESIGN §4.2): speakable — a nested
 * SpeakableSpecification object with a cssSelector list: 'h1' always,
 * '[data-ai-block="lead"]' / '[data-ai-block="facts"]' only when the
 * section is present in the post context ai_blocks; refined by the
 * `aeg_speakable_selectors` filter; omitted when the list is empty.
 *
 * Pages (RICH-ARTICLE-DESIGN v1.4 §3.3.4): a WordPress page is typed
 * from the WebPage family — WebPage by default, or the editor's choice
 * in the AEG box (AboutPage, ContactPage, CollectionPage, or Article for
 * an article-like page). A page-typed node uses the page URL as @id (the
 * same @id Yoast SEO gives its WebPage, so both descriptions merge into
 * one node) and has no wordCount (an Article-only property).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

use AEG\Graph\EdgeType;
use AEG\Graph\GraphNode;
use AEG\Graph\NodeCategory;
use AEG\Graph\NodeType;
use AEG\Graph\PublicationGraph;
use AEG\Support\Logger;

final class ArticleMapper
{
	/** Allowed Article @type values (RICH-ARTICLE-DESIGN §3.3.3). */
	private const ALLOWED_TYPES = [ 'Article', 'NewsArticle', 'BlogPosting' ]; // alpha28: BlogPosting (item 7)

	/** Default Article @type. */
	private const DEFAULT_TYPE = 'Article';

	/** WebPage-family types a page may take (§3.3.4). */
	public const PAGE_TYPES = [ 'WebPage', 'AboutPage', 'ContactPage', 'CollectionPage' ];

	/** Default type of a page. */
	private const DEFAULT_PAGE_TYPE = 'WebPage';

	/** Post meta: the editor's page type choice in the AEG box ('' = default). */
	public const PAGE_TYPE_META = '_aeg_page_type';

	/** Base speakable selector (one H1 per page — AEG-TECH-001, §4.2.1). */
	private const SPEAKABLE_BASE_SELECTOR = 'h1';

	/** Content sections that add a speakable selector when present (§4.2.1). */
	private const SPEAKABLE_SECTIONS = [ 'lead', 'facts' ];

	/**
	 * Map the Article node of a guarded graph to a SchemaArticle.
	 *
	 * @param PublicationGraph     $graph   Guarded Publication Graph.
	 * @param array<string, mixed> $context Post context (M10.7.1: description, word_count; M10.7.2: ai_blocks).
	 *
	 * @return SchemaArticle|null Null when the Article node is absent.
	 */
	public function map(PublicationGraph $graph, array $context = []): ?SchemaArticle
	{
		$articleNode = $this->findArticleNode($graph);
		if (null === $articleNode) {
			Logger::warning(
				'Schema mapping skipped: Article node missing',
				[
					'context' => 'schema_engine',
					'post_id' => $graph->post_id,
					'rule_id' => 'AEG-SCHEMA-008',
				]
			);
			return null;
		}

		$uri        = SchemaUriBuilder::fromGraph($graph);
		$properties = [];
		$type       = self::resolveTypeForPost($graph->post_id);
		$isPage     = self::isPageType($type);

		// headline: GraphNode.name (§5.1), context title as fallback.
		$headline = '' !== $articleNode->name
			? $articleNode->name
			: trim((string) ($context['title'] ?? ''));
		if ('' !== $headline) {
			$properties['headline'] = $headline;
		}

		$permalink = (string) ($articleNode->properties['permalink'] ?? '');
		if ('' !== $permalink) {
			$properties['url'] = $permalink;
		}

		// alpha27 (variant Г step 4): dates in UTC (+00:00), the same moment.
		$datePublished = $this->toUtcIso8601(
			(string) ($articleNode->properties['date_published_gmt'] ?? ''),
			(string) ($articleNode->properties['date_published'] ?? '')
		);
		if ('' !== $datePublished) {
			$properties['datePublished'] = $datePublished;
		}

		$dateModified = $this->toUtcIso8601(
			(string) ($articleNode->properties['date_modified_gmt'] ?? ''),
			(string) ($articleNode->properties['date_modified'] ?? '')
		);
		if ('' !== $dateModified) {
			$properties['dateModified'] = $dateModified;
		}

		$language = (string) ($articleNode->properties['language'] ?? '');
		if ('' !== $language) {
			$properties['inLanguage'] = $language;
		}

		// M10.7.1 §3.1.3: description (omission when empty).
		$description = trim((string) ($context['description'] ?? ''));
		if ('' !== $description) {
			$properties['description'] = $description;
		}

		// M10.7.1 §3.2.2: wordCount (omission when 0); Article-only property,
		// so never on a page-typed node (§3.3.4).
		$wordCount = (int) ($context['word_count'] ?? 0);
		if ($wordCount > 0 && ! $isPage) {
			$properties['wordCount'] = $wordCount;
		}

		// §3.4.1 (v1.5): featured image → first content image (actual size) → omission.
		$image = $this->resolveImage($articleNode);
		if (null !== $image) {
			$properties['image'] = $image;
		}

		// M10.7.2 §4.2: speakable with conditional selectors (omission when empty).
		$speakableSelectors = $this->speakableSelectors($graph->post_id, $context);
		if ([] !== $speakableSelectors) {
			$properties['speakable'] = [
				'@type'       => 'SpeakableSpecification',
				'cssSelector' => $speakableSelectors,
			];
		}

		// author: Article—author→user:{id} → {home}/#person-{id}.
		$authorTarget = $this->edgeTarget($graph, $articleNode->node_id, EdgeType::AUTHOR);
		if (null !== $authorTarget) {
			$authorId = $uri->personIdFromNodeId($authorTarget);
			if ('' !== $authorId) {
				$properties['author'] = new SchemaReference($authorId);
			}
		}

		// publisher: Article—publisher→publisher:{host} → {home}/#organization.
		$publisherTarget = $this->edgeTarget($graph, $articleNode->node_id, EdgeType::PUBLISHER);
		if (null !== $publisherTarget && str_starts_with($publisherTarget, 'publisher:')) {
			$properties['publisher'] = new SchemaReference($uri->organizationId());
		}

		// isPartOf: Article → WebSite (§5.6), when the site node exists.
		if ($this->hasSiteNode($graph)) {
			$properties['isPartOf'] = new SchemaReference($uri->webSiteId());
		}

		// @id: article {url}#article-{id}; page-typed node: the page URL
		// itself (same @id as Yoast's WebPage → one merged node, §3.3.4).
		$id = '';
		if ('' !== $permalink) {
			$id = $isPage ? $permalink : $uri->articleId($permalink, $graph->post_id);
		}

		$article = new SchemaArticle(
			'' !== $id ? $id : null,
			null, // no bare name: GraphNode.name → headline only (§5.1)
			$properties
		);

		$article->type = $type;

		return $article;
	}

	/**
	 * Legacy entry point (M8 composer contract).
	 *
	 * @deprecated 1.0.0-alpha22 Use map().
	 *
	 * @param PublicationGraph $graph Guarded Publication Graph.
	 *
	 * @return SchemaArticle|null
	 */
	public function mapArticle(PublicationGraph $graph): ?SchemaArticle
	{
		return $this->map($graph);
	}

	/**
	 * Find the Article system node: node_id post:{post_id}, then type.
	 *
	 * @param PublicationGraph $graph Graph.
	 *
	 * @return GraphNode|null
	 */
	private function findArticleNode(PublicationGraph $graph): ?GraphNode
	{
		$fallback = null;
		foreach ($graph->nodes as $node) {
			if ($node->node_id === 'post:' . $graph->post_id) {
				return $node;
			}
			if (null === $fallback && NodeType::ARTICLE === $node->type) {
				$fallback = $node;
			}
		}
		return $fallback;
	}

	/**
	 * Resolve the @type of a post's main node (RICH-ARTICLE-DESIGN §3.3).
	 *
	 * Page post types (§3.3.4, default: 'page'): the editor's choice in the
	 * AEG box (PAGE_TYPE_META) — a WebPage-family type, or 'Article' for an
	 * article-like page — else WebPage; refined by `aeg_page_type`.
	 *
	 * Articles: `aeg_article_type` (post, category slugs) first, then the
	 * legacy `aeg_schema_article_type` (SCHEMA-ENGINE-DESIGN §7.1). Values
	 * outside the allowed list fall back to 'Article'.
	 *
	 * Public: the validators (TECH-006) and the AEG box use the same
	 * decision as the markup.
	 *
	 * @param int $postId Post ID.
	 *
	 * @return string
	 */
	public static function resolveTypeForPost(int $postId): string
	{
		$post = get_post($postId);

		if ($post instanceof \WP_Post && self::usesPageTypes($post->post_type)) {
			$choice = (string) get_post_meta($postId, self::PAGE_TYPE_META, true);

			if ('Article' !== $choice) {
				$type = in_array($choice, self::PAGE_TYPES, true) ? $choice : self::DEFAULT_PAGE_TYPE;
				$type = apply_filters('aeg_page_type', $type, $post);

				return is_string($type) && in_array($type, array_merge(self::PAGE_TYPES, self::ALLOWED_TYPES), true)
					? $type
					: self::DEFAULT_PAGE_TYPE;
			}
			// 'Article' chosen: the article matrix below decides Article / NewsArticle.
		}

		$slugs = $post instanceof \WP_Post ? self::getCategorySlugs($post) : [];

		// alpha28 (item 7): the type of the post / its categories (AEG → Site Organization → Article types).
		$default = $post instanceof \WP_Post && class_exists('\AEG\Support\ArticleType')
			? \AEG\Support\ArticleType::resolve($post)['type']
			: self::DEFAULT_TYPE;

		$type = apply_filters('aeg_article_type', $default, $post, $slugs);
		$type = apply_filters('aeg_schema_article_type', $type);

		return is_string($type) && in_array($type, self::ALLOWED_TYPES, true)
			? $type
			: self::DEFAULT_TYPE;
	}

	/**
	 * Whether a post type is typed as a page (WebPage family) rather than
	 * an article. Default: 'page'; filter `aeg_page_type_post_types`.
	 *
	 * @param string $postType Post type.
	 *
	 * @return bool
	 */
	public static function usesPageTypes(string $postType): bool
	{
		$types = apply_filters('aeg_page_type_post_types', [ 'page' ]);

		return is_array($types) && in_array($postType, $types, true);
	}

	/**
	 * Whether a resolved type belongs to the WebPage family.
	 *
	 * @param string $type Schema.org type.
	 *
	 * @return bool
	 */
	public static function isPageType(string $type): bool
	{
		return in_array($type, self::PAGE_TYPES, true);
	}

	/**
	 * Category slugs for the aeg_article_type filter.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return string[]
	 */
	private static function getCategorySlugs(\WP_Post $post): array
	{
		$terms = get_the_terms($post->ID, 'category');
		if (! is_array($terms)) {
			return [];
		}
		return array_map(static fn (\WP_Term $term): string => $term->slug, $terms);
	}

	/**
	 * speakable cssSelector list (RICH-ARTICLE-DESIGN §4.2).
	 *
	 * 'h1' always; a section selector only when that section is in the
	 * post context ai_blocks — a selector without a match in the page
	 * is an external validator error (§4.2.4). The site profile refines
	 * the list via `aeg_speakable_selectors` (e.g. 'h1.entry-title');
	 * returning an empty array turns speakable off. Non-string / empty
	 * entries and duplicates are dropped.
	 *
	 * @param int                  $postId  Post ID.
	 * @param array<string, mixed> $context Post context.
	 *
	 * @return string[]
	 */
	private function speakableSelectors(int $postId, array $context): array
	{
		$aiBlocks = is_array($context['ai_blocks'] ?? null) ? $context['ai_blocks'] : [];
		$values   = is_array($aiBlocks['values'] ?? null) ? $aiBlocks['values'] : [];

		$selectors = [ self::SPEAKABLE_BASE_SELECTOR ];
		foreach (self::SPEAKABLE_SECTIONS as $section) {
			if (in_array($section, $values, true)) {
				$selectors[] = '[data-ai-block="' . $section . '"]';
			}
		}

		/**
		 * Filters the speakable cssSelector list of the Article.
		 *
		 * @param string[]             $selectors Default selectors.
		 * @param int                  $postId    Post ID.
		 * @param array<string, mixed> $aiBlocks  Post context ai_blocks.
		 */
		$selectors = apply_filters('aeg_speakable_selectors', $selectors, $postId, $aiBlocks);
		if (! is_array($selectors)) {
			return [];
		}

		$clean = [];
		foreach ($selectors as $selector) {
			if (is_string($selector) && '' !== trim($selector)) {
				$clean[] = trim($selector);
			}
		}

		return array_values(array_unique($clean));
	}

	/**
	 * Article image from the graph → null (RICH-ARTICLE-DESIGN v1.5 §3.4.1).
	 *
	 * GraphBuilder chooses the image (featured image → first content image
	 * of at least 50K pixels, 'full' size with actual width / height); the
	 * Schema layer does not read WordPress (SCHEMA-ENGINE-DESIGN §2.1). The
	 * former site-logo fallback is gone: a logo does not show what the
	 * article is about.
	 *
	 * @param GraphNode $articleNode Article node.
	 *
	 * @return SchemaImageObject|null
	 */
	private function resolveImage(GraphNode $articleNode): ?SchemaImageObject
	{
		$url = (string) ($articleNode->properties['image_url'] ?? '');
		if ('' === $url) {
			return null;
		}

		return $this->imageObject(
			$url,
			(int) ($articleNode->properties['image_width'] ?? 0),
			(int) ($articleNode->properties['image_height'] ?? 0)
		);
	}

	/**
	 * Build an ImageObject with optional dimensions.
	 *
	 * @param string $url    Image URL.
	 * @param int    $width  Width in px (0 = unknown).
	 * @param int    $height Height in px (0 = unknown).
	 *
	 * @return SchemaImageObject
	 */
	private function imageObject(string $url, int $width, int $height): SchemaImageObject
	{
		$image = new SchemaImageObject($url);
		if ($width > 0) {
			$image->width = $width;
		}
		if ($height > 0) {
			$image->height = $height;
		}
		return $image;
	}

	/**
	 * A post datetime as ISO 8601 in UTC: 'Y-m-d\TH:i:s+00:00' (§6.4;
	 * alpha27, variant Г step 4 — the owner's checklist asks for UTC, the
	 * moment is the same as with the site offset).
	 *
	 * Source order: the GMT column (post_date_gmt / post_modified_gmt);
	 * when it is empty or zero (drafts, a graph cached before alpha27) —
	 * the site-local value converted with the site time zone.
	 *
	 * The GMT value is not trusted when it equals the local one: demo
	 * content imports and posts made before the site time zone was chosen
	 * store the same clock time in both columns, while the page shows the
	 * local date (<time datetime>, article:published_time). The local value
	 * converted with the site time zone then keeps the markup on the moment
	 * the page shows (Technical standard §4.1); on a UTC site both give the
	 * same moment (topseo.by: 11 of 41 posts and pages).
	 *
	 * @param string $gmt   GMT datetime ('Y-m-d H:i:s').
	 * @param string $local Site-local datetime ('Y-m-d H:i:s', or ISO 8601).
	 *
	 * @return string Empty string when unusable.
	 */
	private function toUtcIso8601(string $gmt, string $local): string
	{
		$gmt = trim($gmt);
		if ('' !== $gmt && ! str_starts_with($gmt, '0000-00-00') && $gmt !== trim($local)) {
			$timestamp = strtotime($gmt . ' UTC');
			if (false !== $timestamp) {
				return gmdate('Y-m-d\TH:i:s', $timestamp) . '+00:00';
			}
		}

		$local = trim($local);
		if ('' === $local || str_starts_with($local, '0000-00-00')) {
			return '';
		}

		$timestamp = false;
		if (! str_contains($local, 'T') && function_exists('wp_timezone')) {
			/*
			 * Site-local 'Y-m-d H:i:s' → Unix time with the site time zone.
			 * Not mysql2date('U'): it returns the timestamp plus the offset
			 * (the local clock read as UTC), 3 hours late in Minsk.
			 */
			$moment = date_create($local, wp_timezone());
			if (false !== $moment) {
				$timestamp = $moment->getTimestamp();
			}
		}
		if (false === $timestamp) {
			$timestamp = strtotime($local);
		}

		return false === $timestamp ? '' : gmdate('Y-m-d\TH:i:s', $timestamp) . '+00:00';
	}

	/**
	 * First edge target of the given type from a source node.
	 *
	 * @param PublicationGraph $graph    Graph.
	 * @param string           $sourceId Source node id.
	 * @param string           $type     EdgeType value.
	 *
	 * @return string|null
	 */
	private function edgeTarget(PublicationGraph $graph, string $sourceId, string $type): ?string
	{
		foreach ($graph->edges as $edge) {
			if ($edge->source_id === $sourceId && $edge->type === $type) {
				return $edge->target_id;
			}
		}
		return null;
	}

	/**
	 * Whether the graph contains the site system node.
	 *
	 * @param PublicationGraph $graph Graph.
	 *
	 * @return bool
	 */
	private function hasSiteNode(PublicationGraph $graph): bool
	{
		foreach ($graph->nodes as $node) {
			if (NodeCategory::SYSTEM === $node->category
				&& str_starts_with($node->node_id, 'site:')
			) {
				return true;
			}
		}
		return false;
	}
}
