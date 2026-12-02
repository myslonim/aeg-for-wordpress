<?php
/**
 * Graph Projection Cache (GRAPH-BUILDER-DESIGN §6.3, §6.4, M7.2).
 *
 * Stores the per-post Publication Graph projection as a versioned
 * transient (`aeg_graph_v{N}_{post_id}`) plus persistent object cache
 * when available. TTL = DAY_IN_SECONDS as a safety net against missed
 * invalidation (§6.4).
 *
 * Version key semantics (§6.4 bump policy): CACHE_VERSION is increased
 * by 1 on any change that breaks binary compatibility of the cached
 * payload (PublicationGraph structure, GraphNode/GraphEdge/Provenance
 * format, dictionaries, resolve strategy, metadata composition).
 * Old-key entries simply stop being read; no migration is performed.
 *
 * CACHE_VERSION history:
 *   1 — initial projection format (M7.2);
 *   2 — 2026-09-18: Article system node now carries WP post-context
 *       properties (permalink, date_published, date_modified,
 *       language) per SCHEMA-ENGINE-DESIGN §5.1 / M8.2 contract
 *       alignment (GRAPH-BUILDER-DESIGN rev. 3).
 *   3 — 2026-09-19: Article node carries featured-image metrics
 *       (image_url, image_width, image_height) and Author node carries
 *       author_url (M8.8 hotfix; SCHEMA-ENGINE-DESIGN §5.1, §5.9).
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */

declare(strict_types=1);

namespace AEG\Graph;

final class GraphProjectionCache
{
	/**
	 * Cache contract version. Bump on DTO/contract change (§6.4).
	 *
	 * v4 (M10.7.1, RICH-ARTICLE-DESIGN §3.8.1): node payloads gain
	 * author_description (author node) and job_title / org_kind
	 * (entity nodes) — cached v3 graphs lack them.
	 *
	 * v5 (alpha23): site / publisher nodes carry the site identity
	 * (url, alternate_name, logo_url/width/height, same_as). The key also
	 * includes the site identity revision (SiteIdentity::revision()), so a
	 * change of the organization data rebuilds every cached graph.
	 *
	 * v6 (alpha23, RICH-ARTICLE-DESIGN v1.5 §3.4.1): without a featured
	 * image the Article node carries the first content image of at least
	 * 50K pixels — cached v5 graphs have no image there.
	 *
	 * v7 (alpha27): entity nodes carry the stable schema id (schema_id,
	 * SchemaIdentifier) — cached v6 graphs lack it.
	 *
	 * v8 (alpha27, variant Г step 4): the article node carries the UTC
	 * dates (date_published_gmt, date_modified_gmt).
	 *
	 * v9 (alpha28): FaqDetector finds questions in classic-editor text
	 * (answers without <p>) and FAQ under an FAQ heading — cached v8 graphs
	 * have no Question nodes there.
	 *
	 * v10 (1.0.0-beta1): one attribution edge per post, type and entity —
	 * a merged entity linked next to its canonical one no longer gives the
	 * same edge twice (AEG-GRAPH-008); cached v9 graphs hold the duplicate.
	 *
	 * v11 (1.0.0-beta2): FaqDetector reads an FAQ section up to its
	 * matching </section> — cached v10 graphs of FAQs with one nested
	 * section per question hold the first Question node only.
	 *
	 * v12 (1.0.0-beta3): the article permalink keeps the Yoast primary
	 * category in every context (PostPermalink) — graphs cached after a
	 * save in the admin hold the lowest-ID category address.
	 */
	public const CACHE_VERSION = 12;

	/**
	 * Transient TTL safety net (§6.4).
	 */
	public const TTL = DAY_IN_SECONDS;

	/**
	 * Object cache group for the projection.
	 */
	private const CACHE_GROUP = 'aeg';

	/**
	 * Build the versioned cache key for a post (§6.4).
	 *
	 * @param int $postId Post ID.
	 *
	 * @return string
	 */
	public static function cacheKey(int $postId): string
	{
		$revision = class_exists('\AEG\Support\SiteIdentity') ? \AEG\Support\SiteIdentity::revision() : 0;

		return 'aeg_graph_v' . self::CACHE_VERSION . '_r' . $revision . '_' . $postId;
	}

	/**
	 * Read the cached projection, if any.
	 *
	 * Persistent object cache is consulted first; the transient is
	 * the fallback. Corrupted or incompatible payloads are treated
	 * as a cache miss (never surfaced as errors).
	 *
	 * @param int $postId Post ID.
	 *
	 * @return PublicationGraph|null Null on miss.
	 */
	public static function get(int $postId): ?PublicationGraph
	{
		$key = self::cacheKey($postId);

		if (function_exists('wp_cache_get')) {
			$found = false;
			$data  = wp_cache_get($key, self::CACHE_GROUP, false, $found);
			if ($found && is_array($data)) {
				return self::hydrate($data);
			}
		}

		$data = get_transient($key);
		if (is_array($data)) {
			return self::hydrate($data);
		}

		return null;
	}

	/**
	 * Store the projection in both cache layers (§6.4).
	 *
	 * @param int              $postId Post ID.
	 * @param PublicationGraph $graph  Graph to cache.
	 *
	 * @return void
	 */
	public static function put(int $postId, PublicationGraph $graph): void
	{
		$key  = self::cacheKey($postId);
		$data = $graph->toArray();

		set_transient($key, $data, self::TTL);

		if (function_exists('wp_cache_set')) {
			wp_cache_set($key, $data, self::CACHE_GROUP, self::TTL);
		}
	}

	/**
	 * Delete the projection from both cache layers (§6.5).
	 *
	 * Invalidation only: the next get() performs a lazy rebuild.
	 *
	 * @param int $postId Post ID.
	 *
	 * @return void
	 */
	public static function invalidate(int $postId): void
	{
		$key = self::cacheKey($postId);

		delete_transient($key);

		if (function_exists('wp_cache_delete')) {
			wp_cache_delete($key, self::CACHE_GROUP);
		}
	}

	/**
	 * Restore a graph from its cached array representation.
	 *
	 * Any corruption or contract mismatch yields null (cache miss),
	 * so a stale payload can never surface as a broken graph.
	 *
	 * @param array<string, mixed> $data Cached payload.
	 *
	 * @return PublicationGraph|null
	 */
	private static function hydrate(array $data): ?PublicationGraph
	{
		try {
			return PublicationGraph::fromArray($data);
		} catch (\Throwable $e) {
			return null;
		}
	}
} 