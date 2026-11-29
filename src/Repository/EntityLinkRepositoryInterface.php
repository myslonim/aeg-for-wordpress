<?php
/**
 * Entity link repository contract.
 *
 * Defines operations for Post ↔ Entity attribution links
 * ({prefix}aeg_entity_links).
 *
 * @package AEG
 * @since   1.0.0-alpha6
 */

declare(strict_types=1);

namespace AEG\Repository;

/**
 * Entity link repository contract.
 */
interface EntityLinkRepositoryInterface
{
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
	): bool;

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
	): bool;

	/**
	 * Remove all links for a post.
	 *
	 * @param int $postId WordPress post ID.
	 *
	 * @return bool Success.
	 */
	public function unlinkByPost(int $postId): bool;

	/**
	 * Find links by post.
	 *
	 * @param int $postId WordPress post ID.
	 *
	 * @return array<int, array<string, mixed>> Links.
	 */
	public function findByPost(int $postId): array;

	/**
	 * Find links by entity.
	 *
	 * @param int $entityId Entity ID.
	 *
	 * @return array<int, array<string, mixed>> Links.
	 */
	public function findByEntity(int $entityId): array;

	/**
	 * Find links by entity with related post data.
	 *
	 * Each element contains link fields (post_id, entity_id,
	 * context, confidence, source, created_at) plus post fields
	 * (post_title, post_status, post_type) from wp_posts.
	 * The JOIN is performed in the Repository Layer with a single
	 * query (ENTITY-MANAGER-DESIGN §11.8).
	 *
	 * @param int $entityId Entity ID.
	 *
	 * @return array<int, array<string, mixed>> Links with post data.
	 */
	public function findByEntityWithPostData(int $entityId): array;

	/**
	 * Move all attribution links from source entity to canonical.
	 *
	 * M6.3 Entity Merger (ENTITY-MANAGER-DESIGN §12.3, §12.6).
	 * For each source link (post_id, source, context):
	 * - dropped when canonical already has a link for
	 *   (post_id, canonical, context) — canonical wins;
	 * - moved otherwise (entity_id updated to canonical).
	 *
	 * Failure contract: on SQL error the 'error' key is set to a
	 * non-empty string and processing stops; partial results must
	 * NOT be interpreted as success by the caller.
	 *
	 * @param int $sourceEntityId    Source (duplicate) entity ID.
	 * @param int $canonicalEntityId Canonical entity ID.
	 *
	 * @return array{moved: int, dropped: int, error: string|null}
	 */
	public function moveEntityLinks(
		int $sourceEntityId,
		int $canonicalEntityId
	): array;
} 