<?php
/**
 * Schema Projection Cache (SCHEMA-ENGINE-DESIGN §3.6, M8.7).
 *
 * Stores the RENDERED JSON-LD string per post in a transient keyed
 * `aeg_schema_v{M}_{post_id}` (version key via CACHE_VERSION), kept
 * strictly separate from the Graph projection cache (M7):
 * - an M8 error never invalidates the graph;
 * - M8 can evolve without graph rebuilds;
 * - independent DTO migration (§3.2).
 *
 * Invalidation: this cache subscribes to the M7.5 events as an
 * independent add_action listener. Direct calls to
 * GraphProjectionCache::invalidate() from Schema code are forbidden
 * (§3.6); cross-layer coupling is events-only.
 *
 * Event payload convention: post-scoped events carry the post id;
 * entity-scoped events may carry an entity id plus an optional list
 * of affected post ids. When no post list is present, invalidation
 * relies on the post-level propagation fired by GraphIntegration
 * (M7.5) — this listener only traces such cases at debug level.
 *
 * Description meta: the Article description is read at render time from
 * the per-post meta description of the active SEO plugin (Yoast SEO,
 * Rank Math, SEOPress, The SEO Framework, Simple SEO Meta Tags). Such
 * plugins write that meta on wp_insert_post or in their own save_post
 * callbacks, possibly AFTER AEG's save_post work, by which time the
 * validation loopback (RuleRunner self-HTTP) has already rendered and
 * cached the schema with the previous value. The cache is therefore
 * also cleared when such a meta key is added, updated or deleted —
 * this covers bulk editors too (meta change without save_post).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

use AEG\Support\Logger;

final class SchemaProjectionCache
{
	/**
	 * Cache contract version (bump on render/contract change, §3.6).
	 *
	 * v3 (M10.7.1-fix, RICH-ARTICLE-DESIGN §3.8.2): Article @id /
	 * author / publisher / isPartOf as URIs, ISO 8601 dates, image
	 * with actual size — cached v2 payloads must not be served.
	 *
	 * v4 (M10.7.1 wiring): Article gains description / wordCount from
	 * the post context — cached v3 payloads lack them.
	 *
	 * v5: first-paragraph description for classic-editor content
	 * (no <p> tags) — cached v4 payloads hold the truncated fallback.
	 *
	 * v6 (M10.7.1): Person jobTitle / affiliation, Organization
	 * additionalType, author description.
	 *
	 * v7 (M10.7.2): description from the data-ai-block="lead" section
	 * before the first paragraph — cached v6 payloads hold the
	 * first-paragraph description.
	 *
	 * v8 (M10.7.2): Article speakable (SpeakableSpecification with
	 * conditional cssSelector list) — cached v7 payloads lack it.
	 *
	 * v9: description from the meta description of any active SEO plugin
	 * (Rank Math, SEOPress, The SEO Framework, Simple SEO Meta Tags, not
	 * only Yoast) — cached v8 payloads hold the fallback description.
	 *
	 * v10: pages typed from the WebPage family (WebPage / AboutPage /
	 * ContactPage / CollectionPage, @id = page URL, no wordCount) —
	 * cached v9 payloads describe pages as Article.
	 *
	 * v11 (alpha23): Organization url / alternateName / logo with size /
	 * sameAs and WebSite alternateName from the site identity. The key also
	 * includes the site identity revision (SiteIdentity::revision()), so a
	 * change of the organization data rebuilds every cached document.
	 *
	 * v12 (alpha23, RICH-ARTICLE-DESIGN v1.5 §3.4.1): Article image without
	 * the site-logo fallback, first content image instead — cached v11
	 * payloads may hold the logo.
	 *
	 * v13 (alpha23, RICH-ARTICLE-DESIGN v1.6 §3.1.1): with Simple SEO Meta
	 * Tags 1.3.0+ the description is its meta description, the automatic
	 * one included — cached v12 payloads hold the first paragraph.
	 *
	 * v14 (alpha26): description from the text without shortcodes
	 * (PostContextBuilder::cleanDescription()) — cached v13 payloads may hold
	 * "[wp_sitemap_page]", "[foogallery id=…]" or "[caption …]".
	 *
	 * v15 (alpha27): entity @id {home}/#entity-{schema id} — cached v14
	 * payloads hold {home}/entity/{id}.
	 *
	 * v16 (alpha27, variant Г step 3): mentioned entities carry identifying
	 * data only — cached v15 payloads hold their description, geo, logo…
	 *
	 * v17 (alpha27, variant Г step 4): datePublished / dateModified in UTC
	 * (+00:00) — cached v16 payloads hold the site offset (+03:00).
	 *
	 * v18 (alpha27, step 4 fix): a GMT value equal to the local one is not
	 * trusted — cached v17 payloads of such posts are 3 hours late.
	 *
	 * v19 (alpha27, step 4 fix 2): the local date is converted with
	 * date_create(…, wp_timezone()), not mysql2date('U') (timestamp plus
	 * offset) — cached v18 payloads of such posts are still 3 hours late.
	 *
	 * v20 (alpha28): a place of kind country is @type Country — cached v19
	 * payloads hold Place.
	 *
	 * v21 (alpha28): FAQPage from classic-editor FAQ sections and FAQ
	 * headings — cached v20 payloads have none there.
	 *
	 * v22 (1.0.0-beta1): built from graphs without duplicate attribution
	 * edges (GraphProjectionCache v10) — cached v21 payloads were built
	 * from graphs that could hold a merged entity's edge twice.
	 *
	 * v23 (1.0.0-beta2): FAQPage holds every question of an FAQ section
	 * with nested per-question sections (GraphProjectionCache v11) —
	 * cached v22 payloads have the first Question only.
	 *
	 * v24 (1.0.0-beta3): Article url / @id with the Yoast primary category
	 * (GraphProjectionCache v12) — cached v23 payloads may hold the
	 * lowest-ID category address.
	 */
	public const CACHE_VERSION = 24;

	/**
	 * TTL safety net (mirrors Graph projection cache).
	 */
	private const TTL = DAY_IN_SECONDS;

	/**
	 * Object cache group.
	 */
	private const GROUP = 'aeg_schema';

	/**
	 * Subscribe to M7.5 invalidation events (independent listener)
	 * and to description meta changes.
	 *
	 * @return void
	 */
	public static function register(): void
	{
		add_action('aeg_post_entities_updated', [self::class, 'onPostEvent'], 10, 1);
		/*
		 * alpha26: the post list is the 4th argument of a status change
		 * (entity id, previous, new, linked post ids) and the 3rd of a merge
		 * (source, canonical, affected post ids). Until alpha25 both were
		 * subscribed with 2 arguments, so the list never arrived and the
		 * rendered JSON-LD kept the old status / merged entity.
		 */
		add_action('aeg_entity_status_changed', [self::class, 'onEntityEvent'], 10, 4);
		add_action('aeg_entities_merged', [self::class, 'onEntityEvent'], 10, 3);
		// alpha23: entity description / same_as changed — payload (entity id, linked post ids).
		add_action('aeg_entity_attributes_changed', [self::class, 'onEntityEvent'], 10, 2);

		add_action('added_post_meta', [self::class, 'onPostMetaChanged'], 10, 3);
		add_action('updated_post_meta', [self::class, 'onPostMetaChanged'], 10, 3);
		add_action('deleted_post_meta', [self::class, 'onPostMetaChanged'], 10, 3);
	}

	/**
	 * Post meta handler (added_post_meta / updated_post_meta /
	 * deleted_post_meta): invalidates the post's schema when a
	 * description meta key changes; any other key returns at once.
	 *
	 * @param mixed $metaIds  Meta id, or a list of ids on delete (unused).
	 * @param mixed $objectId Post ID.
	 * @param mixed $metaKey  Meta key.
	 *
	 * @return void
	 */
	public static function onPostMetaChanged($metaIds, $objectId, $metaKey): void
	{
		if (! is_string($metaKey) || ! self::isDescriptionMetaKey($metaKey)) {
			return;
		}
		if (is_numeric($objectId)) {
			self::invalidate((int) $objectId);
		}
	}

	/**
	 * Whether a post meta key feeds the Article description: a known SEO
	 * plugin field (PostContextBuilder::SEO_DESCRIPTION_META_KEYS) or one
	 * added via the 'aeg_seo_description_meta_keys' filter (the constant
	 * list is checked first: no filter run for the known keys).
	 *
	 * @param string $metaKey Meta key.
	 *
	 * @return bool
	 */
	private static function isDescriptionMetaKey(string $metaKey): bool
	{
		if (in_array($metaKey, \AEG\Context\PostContextBuilder::SEO_DESCRIPTION_META_KEYS, true)) {
			return true;
		}

		return array_key_exists($metaKey, \AEG\Context\PostContextBuilder::activeSeoDescriptionSources());
	}

	/**
	 * Post-scoped invalidation handler.
	 *
	 * @param mixed $postId Post id payload.
	 *
	 * @return void
	 */
	public static function onPostEvent($postId): void
	{
		if (is_numeric($postId)) {
			self::invalidate((int) $postId);
		}
	}

	/**
	 * Entity-scoped invalidation handler: invalidates the explicit
	 * post list when provided; otherwise delegates to post-level
	 * propagation fired by GraphIntegration (M7.5).
	 *
	 * alpha26: the post list is the first array among the arguments —
	 * 2nd for aeg_entity_attributes_changed (entity, posts), 3rd for
	 * aeg_entities_merged (source, canonical, posts), 4th for
	 * aeg_entity_status_changed (entity, previous, new, posts).
	 *
	 * @param mixed ...$args Event payload; the first argument is the entity id.
	 *
	 * @return void
	 */
	public static function onEntityEvent(...$args): void
	{
		$entityId = $args[0] ?? null;

		foreach ($args as $postIds) {
			if (! is_array($postIds)) {
				continue;
			}
			foreach ($postIds as $postId) {
				if (is_numeric($postId)) {
					self::invalidate((int) $postId);
				}
			}
			return;
		}
		Logger::debug(
			'Schema cache: entity-scoped event delegated to post-level propagation',
			[
				'context'   => 'schema_engine',
				'entity_id' => $entityId,
			]
		);
	}

	/**
	 * Versioned cache key (§3.6).
	 *
	 * @param int $postId Post ID.
	 *
	 * @return string
	 */
	public static function cacheKey(int $postId): string
	{
		$revision = class_exists('\AEG\Support\SiteIdentity') ? \AEG\Support\SiteIdentity::revision() : 0;

		return 'aeg_schema_v' . self::CACHE_VERSION . '_r' . $revision . '_' . $postId;
	}

	/**
	 * Read the cached JSON-LD string, if any.
	 *
	 * @param int $postId Post ID.
	 *
	 * @return string|null Null on miss.
	 */
	public static function get(int $postId): ?string
	{
		$key = self::cacheKey($postId);

		if (function_exists('wp_cache_get')) {
			$found = false;
			$json  = wp_cache_get($key, self::GROUP, false, $found);
			if ($found && is_string($json) && $json !== '') {
				return $json;
			}
		}

		$json = get_transient($key);
		if (is_string($json) && $json !== '') {
			return $json;
		}

		return null;
	}

	/**
	 * Store the rendered JSON-LD string (§3.6: no re-render on read).
	 *
	 * @param int    $postId Post ID.
	 * @param string $json   Rendered JSON-LD.
	 *
	 * @return void
	 */
	public static function put(int $postId, string $json): void
	{
		if ($json === '') {
			return;
		}
		$key = self::cacheKey($postId);
		set_transient($key, $json, self::TTL);
		if (function_exists('wp_cache_set')) {
			wp_cache_set($key, $json, self::GROUP, self::TTL);
		}
	}

	/**
	 * Delete the cached JSON-LD for a post.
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
			wp_cache_delete($key, self::GROUP);
		}
	}
} 