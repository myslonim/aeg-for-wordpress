<?php
/**
 * AEG Entity Service.
 *
 * Business logic layer for entity management.
 *
 * Provides operations used by Entity Manager.
 * Does not access storage directly.
 *
 * @package AEG
 * @since   1.0.0-alpha5
 */

declare(strict_types=1);

namespace AEG\Entity;

use AEG\Repository\EntityLinkRepository;
use AEG\Repository\EntityRepository;
use AEG\Repository\RelationRepository;
use AEG\Support\Logger;

/**
 * Entity business service.
 */
final class EntityService
{
	/**
	 * Lifecycle State Machine (ENTITY-MANAGER-DESIGN §11.1).
	 *
	 * Maps each status to the list of statuses it may
	 * transition to. Terminal states: deprecated, merged.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const TRANSITIONS = [
		'detected'   => ['proposed', 'verified', 'deprecated'],
		'proposed'   => ['verified', 'deprecated'],
		'verified'   => ['deprecated'],
		'deprecated' => [],
		'merged'     => [],
	];

	/**
	 * Entity repository.
	 *
	 * @var EntityRepository
	 */
	private EntityRepository $repository;

	/**
	 * Entity link repository.
	 *
	 * @var EntityLinkRepository
	 */
	private EntityLinkRepository $linkRepository;

	/**
	 * Relation repository.
	 *
	 * @var RelationRepository
	 */
	private RelationRepository $relationRepository;

	/**
	 * Constructor.
	 *
	 * Link and relation repositories are optional for backward
	 * compatibility; when omitted they are instantiated internally.
	 *
	 * Note: direct instantiation via ?? is a temporary solution.
	 * When Service Container (ARCHITECTURE §2.3) is implemented,
	 * dependencies should be resolved through it for better
	 * testability.
	 *
	 * @param EntityRepository          $repository         Entity repository.
	 * @param EntityLinkRepository|null $linkRepository     Link repository.
	 * @param RelationRepository|null   $relationRepository Relation repository.
	 */
	public function __construct(
		EntityRepository $repository,
		?EntityLinkRepository $linkRepository = null,
		?RelationRepository $relationRepository = null
	) {
		$this->repository         = $repository;
		$this->linkRepository     = $linkRepository ?? new EntityLinkRepository();
		$this->relationRepository = $relationRepository ?? new RelationRepository();
	}

	/**
	 * Find entity by ID.
	 *
	 * @param int $id Entity ID.
	 *
	 * @return Entity|null
	 */
	public function findById(int $id): ?Entity
	{
		return $this->repository->findById($id);
	}

	/**
	 * Find entities by lifecycle status.
	 *
	 * @param string $status Entity status.
	 *
	 * @return EntityCollection
	 */
	public function findByStatus(string $status): EntityCollection
	{
		return $this->repository->findByStatus($status);
	}

	/**
	 * Find entities with filtering, search and pagination.
	 *
	 * Used by the Entity Browser (M6.1).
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
	): array {
		return $this->repository->findFiltered(
			$type,
			$status,
			$search,
			$page,
			$perPage
		);
	}

	/**
	 * Get distinct entity types present in storage.
	 *
	 * @return array<int, string>
	 */
	public function findTypes(): array
	{
		return $this->repository->findTypes();
	}

	/**
	 * Display label of a lifecycle status (screens only).
	 *
	 * The stored value, filters, queries and transitions keep the
	 * machine code; unknown codes are shown as is.
	 *
	 * @param string $status Stored status code.
	 *
	 * @return string
	 */
	public static function statusLabel(string $status): string
	{
		return match ($status) {
			'detected'   => __('Detected', 'aeg-ai-entity-graph'),
			'proposed'   => __('Proposed', 'aeg-ai-entity-graph'),
			'verified'   => __('Verified', 'aeg-ai-entity-graph'),
			'deprecated' => __('Deprecated', 'aeg-ai-entity-graph'),
			'merged'     => __('Merged', 'aeg-ai-entity-graph'),
			default      => $status,
		};
	}

	/**
	 * Get the allowed lifecycle statuses.
	 *
	 * @return array<int, string>
	 */
	public function getAllowedStatuses(): array
	{
		return $this->repository->getAllowedStatuses();
	}

	/**
	 * Get allowed lifecycle transitions for a status.
	 *
	 * Lifecycle State Machine (ENTITY-MANAGER-DESIGN §11.1).
	 *
	 * @param string $currentStatus Current lifecycle status.
	 *
	 * @return array<int, string> Allowed target statuses.
	 */
	public function getAllowedTransitions(string $currentStatus): array
	{
		return self::TRANSITIONS[$currentStatus] ?? [];
	}

	/**
	 * Update entity attributes.
	 *
	 * Identity fields remain immutable:
	 * id, entity_type, normalized_name.
	 *
	 * @param Entity $entity Entity to update.
	 *
	 * @return bool
	 */
	public function update(Entity $entity): bool
	{
		$result = $this->repository->update($entity);

		if ($result) {
			Logger::info(
				'Entity updated',
				[
					'context'   => 'entity_manager',
					'entity_id' => $entity->getId(),
				]
			);
		} else {
			Logger::warning(
				'Entity update failed',
				[
					'context'   => 'entity_manager',
					'entity_id' => $entity->getId(),
				]
			);
		}

		return $result;
	}

	/**
	 * Change entity lifecycle status.
	 *
	 * Validates the transition against the Lifecycle State Machine
	 * (ENTITY-MANAGER-DESIGN §11.1). Rejected transitions are logged
	 * with context = 'entity_manager' and return false.
	 *
	 * Transition to 'verified' records provenance metadata:
	 * verified_at, verified_by (ENTITY-MANAGER-DESIGN §11.5).
	 *
	 * @param int    $id     Entity ID.
	 * @param string $status New status.
	 *
	 * @return bool
	 */
	public function setStatus(
		int $id,
		string $status
	): bool {
		$entity = $this->repository->findById($id);

		if (null === $entity) {
			Logger::warning(
				'Entity status change failed: entity not found',
				[
					'context'   => 'entity_manager',
					'entity_id' => $id,
				]
			);

			return false;
		}

		$previousStatus = $entity->getStatus();

		/*
		 * Idempotent no-op when the status is unchanged.
		 */
		if ($status === $previousStatus) {
			return true;
		}

		/*
		 * Lifecycle State Machine guard.
		 */
		if (! in_array($status, $this->getAllowedTransitions($previousStatus), true)) {
			Logger::error(
				'Lifecycle transition rejected',
				[
					'context'         => 'entity_manager',
					'entity_id'       => $id,
					'previous_status' => $previousStatus,
					'new_status'      => $status,
					'user_id'         => get_current_user_id(),
				]
			);

			return false;
		}

		$result = $this->repository->setStatus($id, $status);

		if (! $result) {
			Logger::warning(
				'Entity status change failed',
				[
					'context'         => 'entity_manager',
					'entity_id'       => $id,
					'previous_status' => $previousStatus,
					'new_status'      => $status,
				]
			);

			return false;
		}

		/*
		 * Provenance: manual verification is recorded and never
		 * erases detection data.
		 */
		if ('verified' === $status) {
			$this->recordVerification($entity);
		}

		Logger::info(
			'Entity status changed',
			[
				'context'         => 'entity_manager',
				'entity_id'       => $id,
				'previous_status' => $previousStatus,
				'new_status'      => $status,
				'user_id'         => get_current_user_id(),
			]
		);
		/*
		 * alpha26: posts linked to the entity travel with the event (as in
		 * aeg_entity_attributes_changed), so the Schema cache can drop the
		 * rendered JSON-LD of exactly those posts.
		 */
		$postIds = [];
		foreach ($this->linkRepository->findByEntity($id) as $link) {
			$postId = (int) ($link['post_id'] ?? 0);
			if ($postId > 0) {
				$postIds[$postId] = $postId;
			}
		}

		/**
		 * Fires after a successful lifecycle transition.
		 * Graph Builder (M7.5) invalidates Publication Graphs of posts
		 * linked to the entity (GRAPH-BUILDER-DESIGN §6.5); the Schema
		 * cache drops their rendered JSON-LD (alpha26: 4th argument).
		 *
		 * @param int    $id             Entity ID.
		 * @param string $previousStatus Previous status.
		 * @param string $status         New status.
		 * @param int[]  $postIds        Posts linked to the entity.
		 */
		do_action('aeg_entity_status_changed', $id, $previousStatus, $status, array_values($postIds));
		return $result;
	}

	/**
	 * Mark entity as deprecated.
	 *
	 * Shortcut for setStatus(id, 'deprecated'); subject to the
	 * Lifecycle State Machine (rejected for merged entities).
	 *
	 * @param int $id Entity ID.
	 *
	 * @return bool
	 */
	public function deprecate(int $id): bool
	{
		return $this->setStatus($id, 'deprecated');
	}

	/**
	 * Resolve entity to its canonical entity.
	 *
	 * Delegates to EntityRepository::resolveCanonical().
	 * Used by the Entity Editor to display the canonical link
	 * for merged entities (ENTITY-MANAGER-DESIGN §11.3).
	 *
	 * @param int $id Entity ID.
	 *
	 * @return Entity|null Canonical entity.
	 */
	public function resolveCanonical(int $id): ?Entity
	{
		return $this->repository->resolveCanonical($id);
	}

	/**
	 * Get publications linked to an entity, with post data.
	 *
	 * Delegates to EntityLinkRepository::findByEntityWithPostData()
	 * (ENTITY-MANAGER-DESIGN §11.6, §11.8). No SQL in this layer.
	 *
	 * @param int $entityId Entity ID.
	 *
	 * @return array<int, array<string, mixed>> Links with post data.
	 */
	public function getLinkedPosts(int $entityId): array
	{
		return $this->linkRepository->findByEntityWithPostData($entityId);
	}

	/**
	 * Get entities related to the given entity.
	 *
	 * Delegates to RelationRepository::findByEntity() and hydrates
	 * the related side via EntityRepository::findById(). Each element
	 * carries relation_type and direction (outgoing / incoming)
	 * (ENTITY-MANAGER-DESIGN §11.6).
	 *
	 * Note: per-row hydration is an accepted M6.2 trade-off;
	 * batch hydration is deferred (ENTITY-MANAGER-DESIGN §11.8).
	 *
	 * @param int $entityId Entity ID.
	 *
	 * @return array<int, array<string, mixed>> Related entities.
	 */
	public function getRelatedEntities(int $entityId): array
	{
		$rows = $this->relationRepository->findByEntity($entityId);

		$related = [];

		foreach ($rows as $row) {
			$isOutgoing = (int) $row['source_entity_id'] === $entityId;
			$relatedId  = $isOutgoing
				? (int) $row['target_entity_id']
				: (int) $row['source_entity_id'];

			$relatedEntity = $this->repository->findById($relatedId);

			if (null === $relatedEntity) {
				continue;
			}

			$related[] = [
				'relation_id'   => (int) $row['id'],
				'related_id'    => $relatedId,
				'related_name'  => $relatedEntity->getName(),
				'related_type'  => $relatedEntity->getType(),
				'relation_type' => (string) $row['relation_type'],
				'direction'     => $isOutgoing ? 'outgoing' : 'incoming',
				'confidence'    => (float) $row['confidence'],
				'created_at'    => (string) $row['created_at'],
			];
		}

		return $related;
	}

	/**
	 * Record manual verification provenance in metadata.
	 *
	 * Adds verified_at / verified_by without touching detection
	 * data (detected_by, confidence, matched_variants preserved).
	 *
	 * Note: this method intentionally bypasses $this->update() to
	 * avoid duplicate audit logs (setStatus() already logs the
	 * transition). The entity object passed here still has the
	 * previous status in memory, but EntityRepository::update()
	 * contract guarantees it does NOT modify lifecycle status
	 * (only attributes: name, slug, description, same_as, metadata).
	 *
	 * @param Entity $entity Verified entity (with previous status in memory).
	 *
	 * @return void
	 */
	private function recordVerification(Entity $entity): void
	{
		$properties = $entity->getProperties();

		$properties['verified_at'] = current_time('mysql');
		$properties['verified_by'] = get_current_user_id();

		$entity->setProperties($properties);

		$result = $this->repository->update($entity);

		if (! $result) {
			Logger::warning(
				'Provenance metadata update failed during verification',
				[
					'context'   => 'entity_manager',
					'entity_id' => $entity->getId(),
				]
			);
		}
	}
} 