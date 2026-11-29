<?php
/**
 * Entity repository contract.
 *
 * @package AEG
 * @since   1.0.0-alpha4
 */

declare(strict_types=1);

namespace AEG\Repository;

use AEG\Entity\Entity;
use AEG\Entity\EntityCollection;

/**
 * Defines operations for the global entity registry.
 */
interface EntityRepositoryInterface
{
	/**
	 * Find entity by storage identifier.
	 *
	 * @param int $id Entity ID.
	 *
	 * @return Entity|null
	 */
	public function findById( int $id ): ?Entity;

	/**
	 * Find entity by identity key (normalized_name + entity_type).
	 *
	 * @param string $normalizedName Normalized name.
	 * @param string $type           Entity type.
	 *
	 * @return Entity|null
	 */
	public function findByIdentity( string $normalizedName, string $type ): ?Entity;

	/**
	 * Find entities by type.
	 *
	 * @param string $type Entity type.
	 *
	 * @return EntityCollection
	 */
	public function findByType( string $type ): EntityCollection;

	/**
	 * Find entities by lifecycle status.
	 *
	 * @param string $status Lifecycle status.
	 *
	 * @return EntityCollection
	 */
	public function findByStatus( string $status ): EntityCollection;

	/**
	 * Find entities with filtering, search and pagination.
	 *
	 * @param string|null $type    Entity type filter.
	 * @param string|null $status  Lifecycle status filter.
	 * @param string|null $search  Search term.
	 * @param int         $page    Page number (1-based).
	 * @param int         $perPage Items per page.
	 *
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function findFiltered(
		?string $type = null,
		?string $status = null,
		?string $search = null,
		int $page = 1,
		int $perPage = 20
	): array;

	/**
	 * Get distinct entity types present in storage.
	 *
	 * @return array<int, string>
	 */
	public function findTypes(): array;

	/**
	 * Get the allowed lifecycle statuses.
	 *
	 * @return array<int, string>
	 */
	public function getAllowedStatuses(): array;

	/**
	 * Save entity (upsert by identity).
	 *
	 * @param Entity $entity Entity to save.
	 *
	 * @return int Entity ID.
	 */
	public function save( Entity $entity ): int;

	/**
	 * Update existing entity attributes.
	 *
	 * @param Entity $entity Entity to update (must have id set).
	 *
	 * @return bool Success.
	 */
	public function update( Entity $entity ): bool;

	/**
	 * Update entity lifecycle status.
	 *
	 * @param int    $id     Entity ID.
	 * @param string $status Lifecycle status.
	 *
	 * @return bool Success.
	 */
	public function setStatus( int $id, string $status ): bool;

	/**
	 * Merge source entity into canonical entity.
	 *
	 * @param int $sourceId    Source entity ID.
	 * @param int $canonicalId Canonical entity ID.
	 *
	 * @return bool Success.
	 */
	public function merge( int $sourceId, int $canonicalId ): bool;

	/**
	 * Resolve entity to its canonical entity.
	 *
	 * @param int $id Entity ID.
	 *
	 * @return Entity|null Canonical entity.
	 */
	public function resolveCanonical( int $id ): ?Entity;
} 