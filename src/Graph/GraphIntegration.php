<?php
/**
 * Graph integration hooks (GRAPH-BUILDER-DESIGN §6.5, M7.5).
 *
 * Wires the Publication Graph lifecycle into platform events
 * (Event Driven Architecture, ARCHITECTURE §2.5):
 *   - aeg_post_entities_updated  → rebuild (invalidate + build + put);
 *   - aeg_entity_status_changed  → invalidate graphs of linked posts;
 *   - aeg_entities_merged        → invalidate graphs of affected posts.
 *
 * Invalidation ≠ rebuild (§6.5): status/merge events only delete
 * projections; recovery is lazy build on next get().
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */

declare(strict_types=1);

namespace AEG\Graph;

use AEG\Repository\EntityLinkRepository;
use AEG\Support\Logger;

final class GraphIntegration
{
	/**
	 * Register all graph lifecycle listeners.
	 *
	 * @return void
	 */
	public function register(): void
	{
		add_action('aeg_post_entities_updated', static function (int $postId): void {
			self::builder()->rebuild($postId);
			Logger::debug('Publication graph rebuilt on post save', [
				'context' => 'graph_builder',
				'post_id' => $postId,
			]);
		}, 10, 1);

		add_action('aeg_entity_status_changed', static function (int $entityId, string $previousStatus, string $newStatus): void {
			self::invalidatePostsLinkedTo($entityId);
		}, 10, 3);

		/*
		 * alpha23: description / same_as of an entity changed (e.g. a
		 * corrected Site Dictionary entry reached the entity while another
		 * post was saved) — every post showing the entity is stale.
		 */
		add_action('aeg_entity_attributes_changed', static function (int $entityId, array $postIds = []): void {
			foreach ($postIds as $postId) {
				GraphProjectionCache::invalidate((int) $postId);
			}
			Logger::debug('Publication graphs invalidated on entity attributes change', [
				'context'        => 'graph_builder',
				'entity_id'      => $entityId,
				'affected_posts' => count($postIds),
			]);
		}, 10, 2);

		add_action('aeg_entities_merged', static function (int $sourceId, int $canonicalId, array $affectedPostIds): void {
			foreach ($affectedPostIds as $postId) {
				GraphProjectionCache::invalidate((int) $postId);
			}
			Logger::debug('Publication graphs invalidated on merge', [
				'context'      => 'graph_builder',
				'source_id'    => $sourceId,
				'canonical_id' => $canonicalId,
				'affected_posts' => count($affectedPostIds),
			]);
		}, 10, 3);

		/*
		 * 1.0.0-beta3: Yoast SEO writes the primary category meta AFTER
		 * save_post (first publish, or another primary category chosen in
		 * the editor), so the graph rebuilt on save holds the permalink
		 * with the lowest-ID category (gusar.by test post: /vazhno/…).
		 * Drop the post's graph and markup when that meta changes; the
		 * next page view rebuilds them with the new category.
		 */
		$onPrimaryCategory = static function ($metaIds, $objectId, $metaKey): void {
			if (\AEG\Support\PostPermalink::YOAST_PRIMARY_META !== $metaKey || ! is_numeric($objectId)) {
				return;
			}
			GraphProjectionCache::invalidate((int) $objectId);
			if (class_exists('\AEG\Schema\SchemaProjectionCache')) {
				\AEG\Schema\SchemaProjectionCache::invalidate((int) $objectId);
			}
		};
		foreach ([ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook) {
			add_action($hook, $onPrimaryCategory, 10, 3);
		}
	}

	/**
	 * Shared GraphBuilder factory with the inference engine wired (M7.4).
	 *
	 * @return GraphBuilder
	 */
	public static function builder(): GraphBuilder
	{
		$builder = new GraphBuilder();
		$builder->setInference(new InferenceEngine());
		return $builder;
	}

	/**
	 * Invalidate Publication Graphs of all posts linked to the entity.
	 *
	 * @param int $entityId Entity ID.
	 * @return void
	 */
	private static function invalidatePostsLinkedTo(int $entityId): void
	{
		$linkRepository = new EntityLinkRepository();
		$seen = [];
		foreach ($linkRepository->findByEntity($entityId) as $link) {
			$postId = (int) $link['post_id'];
			if (isset($seen[$postId])) {
				continue;
			}
			$seen[$postId] = true;
			GraphProjectionCache::invalidate($postId);
		}

		Logger::debug('Publication graphs invalidated on status change', [
			'context'        => 'graph_builder',
			'entity_id'      => $entityId,
			'affected_posts' => count($seen),
		]);
	}
} 