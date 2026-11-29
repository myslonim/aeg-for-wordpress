<?php
/**
 * AEG Entity Merge Service.
 *
 * M6.3 Entity Merger business logic layer.
 *
 * Implements preview() and merge() with the single validation
 * contract (ENTITY-MANAGER-DESIGN §12.2), the operation order
 * (§12.4) and the audit model (§12.8).
 *
 * Does not access storage directly: all persistence goes through
 * EntityRepository, EntityLinkRepository and RelationRepository.
 *
 * @package AEG
 * @since   1.0.0-alpha7
 */

declare(strict_types=1);

namespace AEG\Entity;

use AEG\Repository\EntityLinkRepository;
use AEG\Repository\EntityRepository;
use AEG\Repository\RelationRepository;
use AEG\Support\Logger;

/**
 * Entity merge business service.
 */
final class EntityMergeService
{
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
	 * Preview a merge without modifying any data.
	 *
	 * Returns the validation result and the transfer plan:
	 * - errors — validation errors (empty when valid);
	 * - source / canonical — id, name, entity_type, status;
	 * - suggested_canonical_id — resolveCanonical() hint when the
	 *   chosen canonical is itself merged (§12.2);
	 * - links_plan — per row (post_id, context, decision move|drop);
	 * - relations_plan — per row (relation_id, relation_type,
	 *   direction, other_entity_id, decision move|drop);
	 * - counts — links_moved, links_dropped, relations_moved,
	 *   relations_dropped.
	 *
	 * Uses the same validation contract as merge(); data is never
	 * modified here.
	 *
	 * @param int $sourceId    Source (duplicate) entity ID.
	 * @param int $canonicalId Canonical entity ID.
	 *
	 * @return array<string, mixed> Preview result.
	 */
	public function preview(int $sourceId, int $canonicalId): array
	{
		$errors = $this->validate($sourceId, $canonicalId);

		$source    = $this->repository->findById($sourceId);
		$canonical = $this->repository->findById($canonicalId);

		$result = [
			'errors'                 => $errors,
			'source'                 => null !== $source ? $this->summarize($source) : null,
			'canonical'              => null !== $canonical ? $this->summarize($canonical) : null,
			'suggested_canonical_id' => null,
			'links_plan'             => [],
			'relations_plan'         => [],
			'counts'                 => [
				'links_moved'       => 0,
				'links_dropped'     => 0,
				'relations_moved'   => 0,
				'relations_dropped' => 0,
			],
		];

		/**
		 * When the chosen canonical is itself merged, suggest its
		 * resolved canonical so the administrator can re-target
		 * the merge (§12.2).
		 */
		if (null !== $canonical && 'merged' === $canonical->getStatus()) {
			$resolved = $this->repository->resolveCanonical($canonicalId);
			$result['suggested_canonical_id'] = null !== $resolved
				? (int) $resolved->getId()
				: null;
		}

		if ($errors !== []) {
			return $result;
		}

		/**
		 * Links plan: canonical wins on (post_id, context) conflict.
		 */
		$sourceLinks    = $this->linkRepository->findByEntity($sourceId);
		$canonicalLinks = $this->linkRepository->findByEntity($canonicalId);

		$canonicalLinkKeys = [];
		foreach ($canonicalLinks as $canonicalLink) {
			$canonicalLinkKeys[(int) $canonicalLink['post_id'] . '|' . (string) $canonicalLink['context']] = true;
		}

		$linksMoved   = 0;
		$linksDropped = 0;

		foreach ($sourceLinks as $link) {
			$key      = (int) $link['post_id'] . '|' . (string) $link['context'];
			$decision = isset($canonicalLinkKeys[$key]) ? 'drop' : 'move';

			if ('drop' === $decision) {
				$linksDropped++;
			} else {
				$linksMoved++;
			}

			$result['links_plan'][] = [
				'post_id'    => (int) $link['post_id'],
				'context'    => (string) $link['context'],
				'confidence' => (float) $link['confidence'],
				'decision'   => $decision,
			];
		}

		/**
		 * Relations plan: self-loop → drop; existing mapped
		 * triple → drop; otherwise → move (§12.3).
		 */
		$sourceRelations    = $this->relationRepository->findByEntity($sourceId);
		$canonicalRelations = $this->relationRepository->findByEntity($canonicalId);

		$canonicalTriples = [];
		foreach ($canonicalRelations as $canonicalRelation) {
			$canonicalTriples[
				(int) $canonicalRelation['source_entity_id'] . '|' .
				(string) $canonicalRelation['relation_type'] . '|' .
				(int) $canonicalRelation['target_entity_id']
			] = true;
		}

		$relationsMoved   = 0;
		$relationsDropped = 0;

		foreach ($sourceRelations as $relation) {
			$newSource = (int) $relation['source_entity_id'] === $sourceId
				? $canonicalId
				: (int) $relation['source_entity_id'];
			$newTarget = (int) $relation['target_entity_id'] === $sourceId
				? $canonicalId
				: (int) $relation['target_entity_id'];

			if ($newSource === $newTarget) {
				$decision = 'drop';
			} else {
				$triple   = $newSource . '|' . (string) $relation['relation_type'] . '|' . $newTarget;
				$decision = isset($canonicalTriples[$triple]) ? 'drop' : 'move';
			}

			if ('drop' === $decision) {
				$relationsDropped++;
			} else {
				$relationsMoved++;
			}

			$isOutgoing = (int) $relation['source_entity_id'] === $sourceId;

			$result['relations_plan'][] = [
				'relation_id'     => (int) $relation['id'],
				'relation_type'   => (string) $relation['relation_type'],
				'direction'       => $isOutgoing ? 'outgoing' : 'incoming',
				'other_entity_id' => $isOutgoing
					? (int) $relation['target_entity_id']
					: (int) $relation['source_entity_id'],
				'decision'        => $decision,
			];
		}

		$result['counts'] = [
			'links_moved'       => $linksMoved,
			'links_dropped'     => $linksDropped,
			'relations_moved'   => $relationsMoved,
			'relations_dropped' => $relationsDropped,
		];

		return $result;
	}

	/**
	 * Merge source entity into canonical entity.
	 *
	 * Operation order (ENTITY-MANAGER-DESIGN §12.4):
	 * 1. validations (§12.2) — repeated independently of preview;
	 * 2. affected post IDs collected (§6.5) — BEFORE any transfer;
	 * 3. EntityRepository::merge() — source → merged,
	 *    merged_into_entity_id, canonical.metadata.merged_from;
	 * 4. EntityLinkRepository::moveEntityLinks();
	 * 5. RelationRepository::moveEntityRelations();
	 * 6. aeg_entities_merged event (Graph invalidation, §6.5);
	 * 7. audit with moved/dropped counters.
	 *
	 * Returns true only on full success (merge executed and both
	 * transfers completed without technical errors). On transfer
	 * error returns false and logs the partially transferred state
	 * ('Entity merge: transfer partially failed', warning).
	 *
	 * @param int $sourceId    Source (duplicate) entity ID.
	 * @param int $canonicalId Canonical entity ID.
	 *
	 * @return bool Success.
	 */
	public function merge(int $sourceId, int $canonicalId): bool
	{
		$errors = $this->validate($sourceId, $canonicalId);

		if ($errors !== []) {
			Logger::warning(
				'Entity merge rejected',
				[
					'context'      => 'entity_manager',
					'source_id'    => $sourceId,
					'canonical_id' => $canonicalId,
					'reasons'      => $errors,
					'user_id'      => get_current_user_id(),
				]
			);

			return false;
		}

		/**
		 * Affected posts are collected BEFORE moveEntityLinks():
		 * after the transfer the source-side links no longer exist
		 * (GRAPH-BUILDER-DESIGN §6.5).
		 */
		$affectedPostIds = $this->collectAffectedPostIds($sourceId, $canonicalId);

		$merged = $this->repository->merge($sourceId, $canonicalId);

		if (! $merged) {
			Logger::warning(
				'Entity merge failed at repository level',
				[
					'context'      => 'entity_manager',
					'source_id'    => $sourceId,
					'canonical_id' => $canonicalId,
					'user_id'      => get_current_user_id(),
				]
			);

			return false;
		}

		$linksResult     = $this->linkRepository->moveEntityLinks($sourceId, $canonicalId);
		$relationsResult = $this->relationRepository->moveEntityRelations($sourceId, $canonicalId);

		$transferError = null;

		if (null !== ($linksResult['error'] ?? null)) {
			$transferError = 'links: ' . $linksResult['error'];
		}

		if (null !== ($relationsResult['error'] ?? null)) {
			$transferError = (null !== $transferError ? $transferError . '; ' : '')
				. 'relations: ' . $relationsResult['error'];
		}

		$counts = [
			'links_moved'       => (int) $linksResult['moved'],
			'links_dropped'     => (int) $linksResult['dropped'],
			'relations_moved'   => (int) $relationsResult['moved'],
			'relations_dropped' => (int) $relationsResult['dropped'],
		];

		/**
		 * Fires after merge persistence (full success OR partially
		 * failed transfer): links/relations have already changed, so
		 * affected Publication Graph projections must be invalidated
		 * regardless of the transfer outcome (GRAPH-BUILDER-DESIGN §6.5).
		 *
		 * @param int   $sourceId        Source entity ID.
		 * @param int   $canonicalId     Canonical entity ID.
		 * @param int[] $affectedPostIds Post IDs linked to source or
		 *                               canonical (collected before
		 *                               moveEntityLinks()).
		 */
		do_action('aeg_entities_merged', $sourceId, $canonicalId, $affectedPostIds);

		if (null !== $transferError) {
			Logger::warning(
				'Entity merge: transfer partially failed',
				array_merge(
					[
						'context'      => 'entity_manager',
						'source_id'    => $sourceId,
						'canonical_id' => $canonicalId,
						'user_id'      => get_current_user_id(),
						'error'        => $transferError,
					],
					$counts
				)
			);

			return false;
		}

		Logger::info(
			'Entity merged',
			array_merge(
				[
					'context'      => 'entity_manager',
					'source_id'    => $sourceId,
					'canonical_id' => $canonicalId,
					'user_id'      => get_current_user_id(),
				],
				$counts
			)
		);

		return true;
	}

	/**
	 * Validate a merge candidate pair (single contract, §12.2).
	 *
	 * Order: source_not_found, canonical_not_found, id_mismatch,
	 * entity_type_mismatch, source_already_merged,
	 * canonical_deprecated, canonical_merged.
	 *
	 * @param int $sourceId    Source (duplicate) entity ID.
	 * @param int $canonicalId Canonical entity ID.
	 *
	 * @return array<int, string> Validation error reasons.
	 */
	private function validate(int $sourceId, int $canonicalId): array
	{
		$errors = [];

		$source = $this->repository->findById($sourceId);
		if (null === $source) {
			$errors[] = 'source_not_found';
		}

		$canonical = $this->repository->findById($canonicalId);
		if (null === $canonical) {
			$errors[] = 'canonical_not_found';
		}

		if (null === $source || null === $canonical) {
			return $errors;
		}

		if ($sourceId === $canonicalId) {
			$errors[] = 'id_mismatch';
		}

		if ($source->getType() !== $canonical->getType()) {
			$errors[] = 'entity_type_mismatch';
		}

		if ('merged' === $source->getStatus()) {
			$errors[] = 'source_already_merged';
		}

		if ('deprecated' === $canonical->getStatus()) {
			$errors[] = 'canonical_deprecated';
		}

		if ('merged' === $canonical->getStatus()) {
			$errors[] = 'canonical_merged';
		}

		return $errors;
	}

	/**
	 * Collect post IDs linked to source or canonical entity.
	 * Must be called BEFORE moveEntityLinks() (§6.5).
	 *
	 * @param int $sourceId    Source entity ID.
	 * @param int $canonicalId Canonical entity ID.
	 *
	 * @return array<int, int>
	 */
	private function collectAffectedPostIds(int $sourceId, int $canonicalId): array
	{
		$postIds = [];

		foreach ([$sourceId, $canonicalId] as $entityId) {
			foreach ($this->linkRepository->findByEntity($entityId) as $link) {
				$postIds[(int) $link['post_id']] = true;
			}
		}

		return array_keys($postIds);
	}

	/**
	 * Build a short entity summary for preview output.
	 *
	 * @param Entity $entity Entity.
	 *
	 * @return array{id: int, name: string, entity_type: string, status: string}
	 */
	private function summarize(Entity $entity): array
	{
		return [
			'id'          => (int) $entity->getId(),
			'name'        => $entity->getName(),
			'entity_type' => $entity->getType(),
			'status'      => $entity->getStatus(),
		];
	}
} 