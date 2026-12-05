<?php
/**
 * Entity link repository implementation.
 *
 * Storage layer for Post ↔ Entity attribution links
 * ({prefix}aeg_entity_links).
 *
 * @package AEG
 * @since   1.0.0-alpha6
 */

declare(strict_types=1);

/*
 * Justified exceptions (SECURITY-AUDIT.md §8), checked by hand:
 * - direct queries: the plugin's own aeg_* tables and set-based reads of core tables that the
 *   WordPress API cannot express; results are used once per request or batch, not cached;
 * - interpolated SQL: only table names ($wpdb->prefix . 'aeg_*', $wpdb->posts, ...) and
 *   placeholder lists built as implode(',', array_fill(..., '%s')); every value goes through
 *   $wpdb->prepare(), so the placeholder-count sniffs misread the spread arguments.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

namespace AEG\Repository;

use AEG\Support\Logger;

/**
 * Entity link repository.
 */
final class EntityLinkRepository implements EntityLinkRepositoryInterface
{
	/**
	 * Allowed link contexts.
	 *
	 * @var array<string>
	 */
	private const ALLOWED_CONTEXTS = [
		'about',
		'mentions',
		'mainEntity',
		'author',
		'spatialCoverage',
		'temporalCoverage',
	];

	/**
	 * Allowed sources.
	 *
	 * @var array<string>
	 */
	private const ALLOWED_SOURCES = [
		'detected',
		'manual',
		'imported',
	];

	/**
	 * Post meta key holding the editor's about/mentions choices
	 * (M10.8.1): array<int, string> entity_id => context.
	 *
	 * Stored outside wp_aeg_entity_links on purpose: links are
	 * rebuilt on every post save, the editorial choice must survive.
	 */
	public const EDITORIAL_META_KEY = '_aeg_entity_contexts';

	/**
	 * Contexts an editor may assign in the post editor (M10.8.1).
	 *
	 * @var array<string>
	 */
	public const EDITORIAL_CONTEXTS = [
		'about',
		'mentions',
	];

	/**
	 * Editorial choice "do not link to this post" (alpha26): a wrong find
	 * of the detector. Stored in the same post meta as about/mentions but
	 * never written to wp_aeg_entity_links — Hooks::persistEntities() skips
	 * the entity for this post on every rebuild (save, bulk scan), so it
	 * leaves the post's markup while the entity stays for other posts.
	 * Reversible: choosing about/mentions again links it on the next save.
	 */
	public const EXCLUDED_CONTEXT = 'excluded';

	/**
	 * Link post to entity.
	 *
	 * @param int    $postId     WordPress post ID.
	 * @param int    $entityId   Entity ID.
	 * @param string $context    Link context.
	 * @param float  $confidence Confidence score.
	 * @param string $source     Source.
	 *
	 * @return bool Success.
	 */
	public function link(
		int $postId,
		int $entityId,
		string $context,
		float $confidence = 1.0,
		string $source = 'detected'
	): bool {
		if (! $this->isValidContext($context)) {
			Logger::error(
				'Invalid link context',
				[
					'context'   => $context,
					'post_id'   => $postId,
					'entity_id' => $entityId,
				]
			);

			return false;
		}

		if (! $this->isValidSource($source)) {
			Logger::error(
				'Invalid link source',
				[
					'source'    => $source,
					'post_id'   => $postId,
					'entity_id' => $entityId,
				]
			);

			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'aeg_entity_links';

		$result = $wpdb->insert(
			$table,
			[
				'post_id'    => $postId,
				'entity_id'  => $entityId,
				'context'    => $context,
				'confidence' => $confidence,
				'source'     => $source,
				'created_at' => current_time('mysql'),
			],
			['%d', '%d', '%s', '%s', '%s', '%s']
		);

		if ($result === false) {
			Logger::error(
				'Failed to create entity link',
				[
					'post_id'   => $postId,
					'entity_id' => $entityId,
					'context'   => $context,
					'error'     => $wpdb->last_error,
				]
			);

			return false;
		}

		Logger::debug(
			'Entity link created',
			[
				'id'        => $wpdb->insert_id,
				'post_id'   => $postId,
				'entity_id' => $entityId,
				'context'   => $context,
			]
		);

		return true;
	}

	/**
	 * Unlink post from entity.
	 *
	 * @param int    $postId   WordPress post ID.
	 * @param int    $entityId Entity ID.
	 * @param string $context  Link context.
	 *
	 * @return bool Success.
	 */
	public function unlink(
		int $postId,
		int $entityId,
		string $context
	): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'aeg_entity_links';

		$result = $wpdb->delete(
			$table,
			[
				'post_id'   => $postId,
				'entity_id' => $entityId,
				'context'   => $context,
			],
			['%d', '%d', '%s']
		);

		if ($result === false) {
			Logger::error(
				'Failed to remove entity link',
				[
					'post_id'   => $postId,
					'entity_id' => $entityId,
					'context'   => $context,
					'error'     => $wpdb->last_error,
				]
			);

			return false;
		}

		Logger::debug(
			'Entity link removed',
			[
				'post_id'   => $postId,
				'entity_id' => $entityId,
				'context'   => $context,
			]
		);

		return true;
	}

	/**
	 * Remove all links for a post.
	 *
	 * @param int $postId WordPress post ID.
	 *
	 * @return bool Success.
	 */
	public function unlinkByPost(int $postId): bool
	{
		global $wpdb;
		$table = $wpdb->prefix . 'aeg_entity_links';

		$result = $wpdb->delete(
			$table,
			['post_id' => $postId],
			['%d']
		);

		if ($result === false) {
			Logger::error(
				'Failed to remove all links for post',
				[
					'post_id' => $postId,
					'error'   => $wpdb->last_error,
				]
			);

			return false;
		}

		Logger::debug(
			'All entity links removed for post',
			[
				'post_id'       => $postId,
				'deleted_count' => $result,
			]
		);

		return true;
	}

	/**
	 * Find links by post.
	 *
	 * @param int $postId WordPress post ID.
	 *
	 * @return array<int, array<string, mixed>> Links.
	 */
	public function findByPost(int $postId): array
	{
		global $wpdb;
		$table = $wpdb->prefix . 'aeg_entity_links';

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE post_id = %d ORDER BY created_at DESC",
				$postId
			),
			ARRAY_A
		);

		return $rows ?: [];
	}

	/**
	 * Find links by entity.
	 *
	 * @param int $entityId Entity ID.
	 *
	 * @return array<int, array<string, mixed>> Links.
	 */
	public function findByEntity(int $entityId): array
	{
		global $wpdb;
		$table = $wpdb->prefix . 'aeg_entity_links';

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE entity_id = %d ORDER BY created_at DESC",
				$entityId
			),
			ARRAY_A
		);

		return $rows ?: [];
	}

	/**
	 * Published posts where the entity is the only main topic (about) —
	 * candidates for "page about this entity" (alpha27, variant Г).
	 * Read-only; the Site Dictionary only suggests them.
	 *
	 * @param int $entityId Entity ID.
	 * @param int $limit    Maximum number of posts.
	 *
	 * @return array<int, array{post_id: int, post_title: string}>
	 */
	public function findSoleAboutPosts(int $entityId, int $limit = 5): array
	{
		global $wpdb;
		$table = $wpdb->prefix . 'aeg_entity_links';
		$posts = $wpdb->posts;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.post_id, p.post_title
				 FROM {$table} AS l
				 INNER JOIN {$posts} AS p ON p.ID = l.post_id
				 WHERE l.entity_id = %d
				   AND l.context = 'about'
				   AND p.post_status = 'publish'
				   AND NOT EXISTS (
						SELECT 1 FROM {$table} AS o
						 WHERE o.post_id = l.post_id
						   AND o.context = 'about'
						   AND o.entity_id <> l.entity_id
				   )
				 GROUP BY l.post_id, p.post_title, p.post_date
				 ORDER BY p.post_date DESC
				 LIMIT %d",
				$entityId,
				max(1, $limit)
			),
			ARRAY_A
		);

		$result = [];
		foreach ((array) $rows as $row) {
			$result[] = [
				'post_id'    => (int) ($row['post_id'] ?? 0),
				'post_title' => (string) ($row['post_title'] ?? ''),
			];
		}

		return $result;
	}

	/**
	 * Find links by entity with related post data.
	 *
	 * Returns each attribution link joined with the linked post:
	 * link fields (post_id, entity_id, context, confidence,
	 * source, created_at) plus post fields (post_title,
	 * post_status, post_type).
	 *
	 * The JOIN is performed in the Repository Layer with a single
	 * query (ENTITY-MANAGER-DESIGN §11.8).
	 *
	 * Post fields are null when the linked post no longer exists
	 * (LEFT JOIN preserves orphaned attribution links).
	 *
	 * @param int $entityId Entity ID.
	 *
	 * @return array<int, array<string, mixed>> Links with post data.
	 */
	public function findByEntityWithPostData(int $entityId): array
	{
		global $wpdb;

		$table = $wpdb->prefix . 'aeg_entity_links';
		$posts = $wpdb->posts;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.post_id,
						l.entity_id,
						l.context,
						l.confidence,
						l.source,
						l.created_at,
						p.post_title,
						p.post_status,
						p.post_type
				 FROM {$table} AS l
				 LEFT JOIN {$posts} AS p
						ON p.ID = l.post_id
				WHERE l.entity_id = %d
				ORDER BY l.created_at DESC",
				$entityId
			),
			ARRAY_A
		);

		return $rows ?: [];
	}

	/**
	 * Move all attribution links from source entity to canonical.
	 *
	 * M6.3 Entity Merger (ENTITY-MANAGER-DESIGN §12.3, §12.6).
	 * Conflict rule: canonical wins — when canonical already has a
	 * link for (post_id, context), the source link is dropped;
	 * otherwise the source link is moved (entity_id updated).
	 *
	 * Failure contract: on SQL error the 'error' key is set to a
	 * non-empty string and processing stops; partial results must
	 * NOT be interpreted as success by the caller
	 * (EntityMergeService treats error !== null as failure).
	 *
	 * @param int $sourceEntityId    Source (duplicate) entity ID.
	 * @param int $canonicalEntityId Canonical entity ID.
	 *
	 * @return array{moved: int, dropped: int, error: string|null}
	 */
	public function moveEntityLinks(
		int $sourceEntityId,
		int $canonicalEntityId
	): array {
		global $wpdb;

		$table = $wpdb->prefix . 'aeg_entity_links';

		$moved   = 0;
		$dropped = 0;
		$error   = null;

		$sourceLinks = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, post_id, context
				 FROM {$table}
				WHERE entity_id = %d",
				$sourceEntityId
			),
			ARRAY_A
		);

		if (null === $sourceLinks) {
			return [
				'moved'   => 0,
				'dropped' => 0,
				'error'   => 'Failed to read source entity links: ' . $wpdb->last_error,
			];
		}

		foreach ($sourceLinks as $link) {
			$linkId  = (int) $link['id'];
			$postId  = (int) $link['post_id'];
			$context = (string) $link['context'];

			/*
			 * Conflict check: is canonical already attributed
			 * for this post and context?
			 */
			$conflictId = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id
					 FROM {$table}
					WHERE post_id = %d
					  AND entity_id = %d
					  AND context = %s
					LIMIT 1",
					$postId,
					$canonicalEntityId,
					$context
				)
			);

			if ('' !== $wpdb->last_error) {
				$error = 'Conflict check failed for link #'
					. $linkId . ': ' . $wpdb->last_error;
				break;
			}

			if (null !== $conflictId) {
				/*
				 * Canonical wins: drop the duplicate source link.
				 */
				$deleted = $wpdb->delete(
					$table,
					['id' => $linkId],
					['%d']
				);

				if (false === $deleted || 0 === $deleted) {
					$error = 'Failed to drop duplicate source link #'
						. $linkId . ': ' . $wpdb->last_error;
					break;
				}

				$dropped++;
				continue;
			}

			/*
			 * No conflict: move the link to canonical.
			 */
			$updatedRows = $wpdb->update(
				$table,
				['entity_id' => $canonicalEntityId],
				['id' => $linkId],
				['%d'],
				['%d']
			);

			if (false === $updatedRows || 0 === $updatedRows) {
				$error = 'Failed to move source link #'
					. $linkId . ': ' . $wpdb->last_error;
				break;
			}

			$moved++;
		}

		if (null !== $error) {
			Logger::error(
				'Entity links move failed',
				[
					'source_entity_id'    => $sourceEntityId,
					'canonical_entity_id' => $canonicalEntityId,
					'moved'               => $moved,
					'dropped'             => $dropped,
					'error'               => $error,
				]
			);

			return [
				'moved'   => $moved,
				'dropped' => $dropped,
				'error'   => $error,
			];
		}

		Logger::debug(
			'Entity links moved',
			[
				'source_entity_id'    => $sourceEntityId,
				'canonical_entity_id' => $canonicalEntityId,
				'moved'               => $moved,
				'dropped'             => $dropped,
			]
		);

		return [
			'moved'   => $moved,
			'dropped' => $dropped,
			'error'   => null,
		];
	}

	/**
	 * Validate link context.
	 *
	 * @param string $context Link context.
	 *
	 * @return bool Valid.
	 */
	private function isValidContext(string $context): bool
	{
		/**
		 * Filters allowed link contexts.
		 *
		 * @param array<string> $contexts Allowed contexts.
		 */
		$allowedContexts = apply_filters('aeg_entity_link_contexts', self::ALLOWED_CONTEXTS);

		return in_array($context, $allowedContexts, true);
	}

	/**
	 * Validate link source.
	 *
	 * @param string $source Link source.
	 *
	 * @return bool Valid.
	 */
	private function isValidSource(string $source): bool
	{
		return in_array($source, self::ALLOWED_SOURCES, true);
	}

	/**
	 * Read the editor's about/mentions choices for a post (M10.8.1).
	 *
	 * Unknown or malformed values are dropped, so a damaged meta
	 * value can never inject an unsupported link context.
	 *
	 * @param int $postId WordPress post ID.
	 *
	 * @return array<int, string> Entity ID => context.
	 */
	public function getEditorialContexts(int $postId): array
	{
		$stored = get_post_meta($postId, self::EDITORIAL_META_KEY, true);

		return is_array($stored) ? $this->sanitizeEditorialContexts($stored) : [];
	}

	/**
	 * Store the editor's about/mentions choices for a post (M10.8.1).
	 *
	 * Replaces the whole map, so entities no longer shown in the
	 * editor drop out. An empty map removes the meta row.
	 *
	 * @param int                 $postId   WordPress post ID.
	 * @param array<mixed, mixed> $contexts Entity ID => context.
	 *
	 * @return void
	 */
	public function saveEditorialContexts(int $postId, array $contexts): void
	{
		$clean = $this->sanitizeEditorialContexts($contexts);

		if ($clean === []) {
			delete_post_meta($postId, self::EDITORIAL_META_KEY);
			return;
		}

		update_post_meta($postId, self::EDITORIAL_META_KEY, $clean);

		Logger::debug(
			'Editorial entity contexts saved',
			[
				'post_id'  => $postId,
				'contexts' => $clean,
			]
		);
	}

	/**
	 * Keep only positive entity IDs with an editorial context
	 * (about / mentions) or the "do not link" choice (EXCLUDED_CONTEXT).
	 *
	 * @param array<mixed, mixed> $contexts Raw map.
	 *
	 * @return array<int, string> Clean map.
	 */
	private function sanitizeEditorialContexts(array $contexts): array
	{
		$clean = [];

		foreach ($contexts as $entityId => $context) {
			$entityId = (int) $entityId;

			if (
				$entityId > 0
				&& is_string($context)
				&& (in_array($context, self::EDITORIAL_CONTEXTS, true) || self::EXCLUDED_CONTEXT === $context)
			) {
				$clean[$entityId] = $context;
			}
		}

		return $clean;
	}
} 