<?php
/**
 * Schema.org type of an article (alpha28, AEO/GEO item 7; ROADMAP §7,
 * decision of the owner 2026-11-14): Article (default), NewsArticle or
 * BlogPosting — Google supports the three alike; the type follows the
 * nature of the publication.
 *
 * Sources, in this order (resolve()):
 * 1. the choice in the AEG box of the post (POST_META), "by category" = none;
 * 1a. the type chosen for this post in the SEO plugin (Yoast SEO, Rank
 *    Math) — an editor's choice per post (seoPluginType(); owner decision
 *    2026-11-14: Kadet.by sets the type per post in Yoast);
 * 2. the type of the primary category (Yoast SEO, Rank Math) when it is one
 *    of the post's categories — without an SEO plugin this step is skipped;
 * 3. the type of the only category;
 * 4. the type shared by all categories;
 * 5. categories with different types and no primary one: Article, reported
 *    by AEG-TECH-030 (no unconditional "news first" priority: an analysis
 *    filed under "News" too must not become a news item);
 * 6. nothing set: Article.
 * A category has its own type (OPTION) or takes the type of its parent; a
 * top-level category without a type has the default. The @id of the
 * article does not depend on the type ({url}#article-{ID}).
 *
 * @package AEG\Support
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Support;

final class ArticleType
{
	/** Option: category term ID => own type (absent = as the parent). */
	public const OPTION = 'aeg_article_types';

	/** Post meta: the choice in the AEG box ('' = by category). */
	public const POST_META = '_aeg_article_type';

	/** Allowed types (first = default). */
	public const TYPES = [ 'Article', 'NewsArticle', 'BlogPosting' ];

	/** Default type. */
	public const DEFAULT_TYPE = 'Article';

	/** Deepest category chain followed. */
	private const MAX_DEPTH = 20;

	/** @var array<int, string>|null Own types of categories (one request). */
	private static ?array $map = null;

	/**
	 * Own types of categories (sanitized).
	 *
	 * @return array<int, string>
	 */
	public static function categoryTypes(): array
	{
		if (null === self::$map) {
			$stored = function_exists('get_option') ? get_option(self::OPTION, []) : [];
			$map    = [];
			foreach (is_array($stored) ? $stored : [] as $termId => $type) {
				if ((int) $termId > 0 && in_array($type, self::TYPES, true)) {
					$map[(int) $termId] = (string) $type;
				}
			}
			self::$map = $map;
		}
		return self::$map;
	}

	/**
	 * Store the own types of categories (empty = as the parent).
	 *
	 * @param array<int, string> $map Term ID => type.
	 *
	 * @return void
	 */
	public static function saveCategoryTypes(array $map): void
	{
		$clean = [];
		foreach ($map as $termId => $type) {
			if ((int) $termId > 0 && in_array($type, self::TYPES, true)) {
				$clean[(int) $termId] = (string) $type;
			}
		}
		ksort($clean);
		update_option(self::OPTION, $clean, true);
		self::$map = null;
	}

	/**
	 * Type of a category: its own, else the nearest parent's, else the default.
	 *
	 * @param int $termId Category term ID.
	 *
	 * @return array{type: string, from: int} from: term ID that set it (0 = default).
	 */
	public static function forCategory(int $termId): array
	{
		$map  = self::categoryTypes();
		$seen = [];
		$id   = $termId;
		for ($depth = 0; $id > 0 && $depth < self::MAX_DEPTH && ! isset($seen[$id]); $depth++) {
			if (isset($map[$id])) {
				return [ 'type' => $map[$id], 'from' => $id ];
			}
			$seen[$id] = true;
			$term      = function_exists('get_term') ? get_term($id, 'category') : null;
			$id        = $term instanceof \WP_Term ? (int) $term->parent : 0;
		}
		return [ 'type' => self::DEFAULT_TYPE, 'from' => 0 ];
	}

	/**
	 * Primary category of a post from an SEO plugin, if it is one of the
	 * post's categories; 0 otherwise.
	 *
	 * @param int   $postId     Post ID.
	 * @param int[] $categories Post category IDs.
	 *
	 * @return int
	 */
	public static function primaryCategory(int $postId, array $categories): int
	{
		foreach ([ '_yoast_wpseo_primary_category', 'rank_math_primary_category' ] as $key) {
			$id = (int) get_post_meta($postId, $key, true);
			if ($id > 0 && in_array($id, $categories, true)) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * Type of a post and why.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return array{type: string, source: string, categories: array<int, string>}
	 *         source: post | seo_post | primary | single | common | ambiguous | default;
	 *         categories: category ID => its type (for the report).
	 */
	public static function resolve(\WP_Post $post): array
	{
		$own = (string) get_post_meta($post->ID, self::POST_META, true);
		if (in_array($own, self::TYPES, true)) {
			return [ 'type' => $own, 'source' => 'post', 'categories' => [] ];
		}

		// alpha28 (owner decision 2026-11-14): the type chosen for this post in the SEO plugin.
		$seo = self::seoPluginType($post->ID);
		if ('' !== $seo) {
			return [ 'type' => $seo, 'source' => 'seo_post', 'categories' => [] ];
		}

		$ids = function_exists('wp_get_post_categories') ? array_map('intval', (array) wp_get_post_categories($post->ID)) : [];
		$ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));

		$types = [];
		foreach ($ids as $id) {
			$types[$id] = self::forCategory($id)['type'];
		}

		if ($types === [] || self::categoryTypes() === []) {
			return [ 'type' => self::DEFAULT_TYPE, 'source' => 'default', 'categories' => $types ];
		}

		$primary = self::primaryCategory($post->ID, $ids);
		if ($primary > 0) {
			return [ 'type' => $types[$primary], 'source' => 'primary', 'categories' => $types ];
		}

		if (1 === count($types)) {
			return [ 'type' => (string) reset($types), 'source' => 'single', 'categories' => $types ];
		}

		$distinct = array_values(array_unique($types));
		if (1 === count($distinct)) {
			return [ 'type' => $distinct[0], 'source' => 'common', 'categories' => $types ];
		}

		return [ 'type' => self::DEFAULT_TYPE, 'source' => 'ambiguous', 'categories' => $types ];
	}

	/**
	 * Article type chosen for a post in the SEO plugin (an editor's choice
	 * per post): Yoast SEO "Schema → Article type", Rank Math "Schema →
	 * Article → type"; only Article / NewsArticle / BlogPosting count (other
	 * values — None, TechArticle… — leave the decision to the categories).
	 * Read from the post meta, so it also stays after the article markup
	 * of the SEO plugin is turned off.
	 *
	 * @param int $postId Post ID.
	 *
	 * @return string '' when none.
	 */
	public static function seoPluginType(int $postId): string
	{
		$yoast = (string) get_post_meta($postId, '_yoast_wpseo_schema_article_type', true);
		if (in_array($yoast, self::TYPES, true)) {
			return $yoast;
		}

		if ('article' === (string) get_post_meta($postId, 'rank_math_rich_snippet', true)) {
			$rankMath = (string) get_post_meta($postId, 'rank_math_snippet_article_type', true);
			if (in_array($rankMath, self::TYPES, true)) {
				return $rankMath;
			}
		}

		return '';
	}

	/**
	 * Label of a type for the editor.
	 *
	 * @param string $type Type.
	 *
	 * @return string
	 */
	public static function label(string $type): string
	{
		switch ($type) {
			case 'NewsArticle':
				return __('News (NewsArticle)', 'aeg-ai-entity-graph');
			case 'BlogPosting':
				return __('Blog post (BlogPosting)', 'aeg-ai-entity-graph');
			default:
				return __('Article (Article)', 'aeg-ai-entity-graph');
		}
	}
}
