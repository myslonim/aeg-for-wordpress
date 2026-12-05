<?php
/**
 * Article type printed by other markup of a post — Yoast SEO, Rank Math,
 * the theme, another plugin or a hand-written block (alpha28, AEO/GEO item
 * 7 step 2): what the post shows now, to move the setting to AEG
 * (AEG → Site Organization → Article types) before the other article node
 * is turned off.
 *
 * Recorded from the rendered page the validator reads anyway (RuleRunner:
 * post save, bulk validation) — no extra request. Stored per post (META):
 * the type of the first article node (Article family) outside the AEG
 * block, its source and whether it has the @id of the AEG article.
 * Source "yoast" / "rankmath" — the class of the script block (the block
 * is the plugin's); "other" — not known (theme, plugin or hand-written
 * block: an assumption from the page only). The Yoast setting itself
 * ("Article type" of posts, wpseo_titles; per post) is read separately as
 * a confirmed source (yoastSetting()).
 *
 * @package AEG\Support
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Support;

final class ExternalArticleType
{
	/** Post meta: JSON {type, source, same_id, at}; type '' = no other article node. */
	public const META = '_aeg_external_article';

	/** Article family (schema.org Article and its subtypes). */
	private const ARTICLE_TYPES = [
		'Article', 'NewsArticle', 'BlogPosting', 'TechArticle', 'ScholarlyArticle', 'Report',
		'SatiricalArticle', 'LiveBlogPosting', 'SocialMediaPosting', 'AnalysisNewsArticle',
		'AskPublicNewsArticle', 'BackgroundNewsArticle', 'OpinionNewsArticle', 'ReportageNewsArticle',
		'ReviewNewsArticle', 'AdvertiserContentArticle',
	];

	/**
	 * The other article node of a rendered page.
	 *
	 * @param string $html   Rendered HTML.
	 * @param int    $postId Post ID.
	 *
	 * @return array{type: string, source: string, same_id: bool}
	 */
	public static function detect(string $html, int $postId): array
	{
		$none = [ 'type' => '', 'source' => '', 'same_id' => false ];
		if ('' === $html || $postId <= 0
			|| ! preg_match_all('#<script([^>]*)type=["\']application/ld\+json["\']([^>]*)>(.*?)</script>#is', $html, $matches, PREG_SET_ORDER)
		) {
			return $none;
		}

		$aegId  = '';
		$blocks = [];
		foreach ($matches as $match) {
			$data = json_decode(html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
			if (! is_array($data)) {
				continue;
			}
			$nodes = self::nodes($data);
			$isAeg = false;
			foreach ($nodes as $node) {
				$id = isset($node['@id']) && is_string($node['@id']) ? $node['@id'] : '';
				if ('' !== $id && str_ends_with($id, '#article-' . $postId)) {
					$isAeg = true;
					$aegId = $id;
				}
			}
			if (! $isAeg) {
				$class    = preg_match('/\sclass\s*=\s*["\']([^"\']*)["\']/i', $match[1] . ' ' . $match[2], $c) ? strtolower($c[1]) : '';
				$blocks[] = [ $class, $nodes ];
			}
		}

		foreach ($blocks as [ $class, $nodes ]) {
			foreach ($nodes as $node) {
				$types = isset($node['@type']) ? (array) $node['@type'] : [];
				$found = array_values(array_intersect(array_map('strval', $types), self::ARTICLE_TYPES));
				if ($found === []) {
					continue;
				}
				$source = str_contains($class, 'yoast') ? 'yoast' : (str_contains($class, 'rank-math') ? 'rankmath' : 'other');
				$id     = isset($node['@id']) && is_string($node['@id']) ? $node['@id'] : '';
				return [ 'type' => $found[0], 'source' => $source, 'same_id' => '' !== $aegId && $id === $aegId ];
			}
		}

		return $none;
	}

	/**
	 * Store what the page shows (called by RuleRunner with the HTML it read).
	 *
	 * @param int    $postId Post ID.
	 * @param string $html   Rendered HTML.
	 *
	 * @return void
	 */
	public static function record(int $postId, string $html): void
	{
		if ($postId <= 0 || '' === $html || ! function_exists('update_post_meta')) {
			return;
		}
		$found = self::detect($html, $postId);
		$value = (string) wp_json_encode($found + [ 'at' => gmdate('Y-m-d') ]);
		if ((string) get_post_meta($postId, self::META, true) !== $value) {
			update_post_meta($postId, self::META, wp_slash($value));
		}
	}

	/** Fewest checked posts that agree on a type before it is suggested. */
	private const MIN_SUGGESTION_POSTS = 2;

	/** Most recent checked posts read for the table. */
	private const MAX_POSTS = 3000;

	/**
	 * Recorded types per category (the posts of the category itself, not
	 * of its subcategories), from one query (meta and terms primed).
	 *
	 * @return array<int, array{checked: int, types: array<string, int>, sources: array<string, int>, same_id: int}>
	 */
	public static function byCategory(): array
	{
		if (! class_exists('\WP_Query')) {
			return [];
		}
		$query = new \WP_Query([
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'posts_per_page' => self::MAX_POSTS,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => [ [ 'key' => self::META, 'compare' => 'EXISTS' ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one EXISTS key, at most MAX_POSTS ids, only on the admin tab «Article types».
		]);
		$ids = array_map('intval', $query->posts);
		if ($ids === []) {
			return [];
		}
		update_meta_cache('post', $ids);
		update_object_term_cache($ids, 'post');

		$out = [];
		foreach ($ids as $postId) {
			$data = json_decode((string) get_post_meta($postId, self::META, true), true);
			if (! is_array($data)) {
				continue;
			}
			$terms = get_the_terms($postId, 'category');
			foreach (is_array($terms) ? $terms : [] as $term) {
				$termId = (int) $term->term_id;
				$row    = $out[$termId] ?? [ 'checked' => 0, 'types' => [], 'sources' => [], 'same_id' => 0 ];
				$row['checked']++;
				$type = (string) ($data['type'] ?? '');
				if ('' !== $type) {
					$row['types'][$type]   = ($row['types'][$type] ?? 0) + 1;
					$source                = (string) ($data['source'] ?? 'other');
					$row['sources'][$source] = ($row['sources'][$source] ?? 0) + 1;
					if (! empty($data['same_id'])) {
						$row['same_id']++;
					}
				}
				$out[$termId] = $row;
			}
		}
		foreach ($out as &$row) {
			arsort($row['types']);
		}
		unset($row);

		return $out;
	}

	/**
	 * Suggested AEG type for a category: the type that every checked post of
	 * the category prints in other markup (at least two posts), when it is
	 * one AEG knows; '' otherwise (no data, mixed types, posts without other
	 * article markup, a single post, or a type AEG does not output).
	 *
	 * @param array{checked: int, types: array<string, int>} $stats forCategory() result.
	 *
	 * @return string
	 */
	public static function suggestion(array $stats): string
	{
		if (1 !== count($stats['types'])) {
			return '';
		}
		$type  = (string) array_key_first($stats['types']);
		$count = (int) $stats['types'][$type];

		// Every checked post prints it, and at least two posts: one post is no rule.
		if ($count < self::MIN_SUGGESTION_POSTS || $count !== (int) $stats['checked']) {
			return '';
		}
		return in_array($type, ArticleType::TYPES, true) ? $type : '';
	}

	/**
	 * The Yoast SEO setting "Article type" for posts (confirmed source), or ''.
	 *
	 * @return string
	 */
	public static function yoastSetting(): string
	{
		if (! defined('WPSEO_VERSION') || ! function_exists('get_option')) {
			return '';
		}
		$titles = get_option('wpseo_titles', []);
		return is_array($titles) ? trim((string) ($titles['schema-article-type-post'] ?? '')) : '';
	}

	/**
	 * Nodes of a decoded block (@graph, list or one node).
	 *
	 * @param array<mixed> $data Decoded block.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function nodes(array $data): array
	{
		if (isset($data['@graph']) && is_array($data['@graph'])) {
			$data = $data['@graph'];
		} elseif (! array_is_list($data)) {
			$data = [ $data ];
		}
		return array_values(array_filter($data, 'is_array'));
	}
}
