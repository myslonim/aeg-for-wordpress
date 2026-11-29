<?php
/**
 * Relation repository contract.
 *
 * Defines operations for Entity ↔ Entity relations
 * ({prefix}aeg_relations).
 *
 * Introduced in 1.0.0-alpha4 (M5 Entity Storage).
 * M6.3: moveEntityRelations() added in 1.0.0-alpha7
 * (ENTITY-MANAGER-DESIGN §12.6).
 *
 * @package AEG
 * @since   1.0.0-alpha4
 */

declare(strict_types=1);

namespace AEG\Repository;

/**
 * Relation repository contract.
 */
interface RelationRepositoryInterface
{
	/**
	 * Add entity relation.
	 *
	 * @param int    $sourceEntityId Source entity ID.
	 * @param string $relationType   Relation type.
	 * @param int    $targetEntityId Target entity ID.
	 * @param float  $confidence     Confidence score.
	 * @param string $source         Source.
	 *
	 * @return bool Success.
	 */
	public function add(
		int $sourceEntityId,
		string $relationType,
		int $targetEntityId,
		float $confidence = 1.0,
		string $source = 'detected'
	): bool;

	/**
	 * Find relations by entity (as source or target).
	 *
	 * @param int $entityId Entity ID.
	 *
	 * @return array<int, array<string, mixed>> Relations.
	 */
	public function findByEntity(int $entityId): array;

	/**
	 * Remove entity relation.
	 *
	 * @param int    $sourceEntityId Source entity ID.
	 * @param string $relationType   Relation type.
	 * @param int    $targetEntityId Target entity ID.
	 *
	 * @return bool Success.
	 */
	public function remove(
		int $sourceEntityId,
		string $relationType,
		int $targetEntityId
	): bool;

	/**
	 * Move all relations involving source entity to canonical.
	 *
	 * M6.3 Entity Merger (ENTITY-MANAGER-DESIGN §12.3, §12.6).
	 * For each relation where source participates (as source or
	 * as target):
	 * - dropped when mapping produces a self-loop
	 *   (new source === new target);
	 * - dropped when the mapped triple already exists
	 *   (canonical side wins);
	 * - moved otherwise (the participating side updated to
	 *   canonical).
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
	 *
	 * @since 1.0.0-alpha7
	 */
	public function moveEntityRelations(
		int $sourceEntityId,
		int $canonicalEntityId
	): array;
} 