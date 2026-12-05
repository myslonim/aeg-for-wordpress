<?php
/**
 * Relation repository implementation.
 *
 * Storage layer for Entity ↔ Entity relations
 * ({prefix}aeg_relations).
 *
 * M6.3: implements moveEntityRelations() for Entity Merger
 * (ENTITY-MANAGER-DESIGN §12.3, §12.6).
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
 * Relation repository.
 */
final class RelationRepository implements RelationRepositoryInterface
{
	/**
	 * Controlled relation types dictionary.
	 *
	 * @var array<string>
	 */
	private const RELATION_TYPES = [
		'locatedIn',
		'partOf',
		'hasPart',
		'memberOf',
		'worksFor',
		'foundedBy',
		'authorOf',
		'organizes',
		'relatedTo',
	];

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
	): bool {
		if (! $this->isValidRelationType($relationType)) {
			Logger::error(
				'Invalid relation type',
				[
					'relation_type'    => $relationType,
					'source_entity_id' => $sourceEntityId,
					'target_entity_id' => $targetEntityId,
				]
			);

			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'aeg_relations';

		$result = $wpdb->insert(
			$table,
			[
				'source_entity_id' => $sourceEntityId,
				'relation_type'    => $relationType,
				'target_entity_id' => $targetEntityId,
				'confidence'       => $confidence,
				'source'           => $source,
				'created_at'       => current_time('mysql'),
			],
			['%d', '%s', '%d', '%s', '%s', '%s']
		);

		if ($result === false) {
			Logger::error(
				'Failed to add relation',
				[
					'source_entity_id' => $sourceEntityId,
					'relation_type'    => $relationType,
					'target_entity_id' => $targetEntityId,
					'error'            => $wpdb->last_error,
				]
			);

			return false;
		}

		Logger::debug(
			'Relation added',
			[
				'id'               => $wpdb->insert_id,
				'source_entity_id' => $sourceEntityId,
				'relation_type'    => $relationType,
				'target_entity_id' => $targetEntityId,
			]
		);

		return true;
	}

	/**
	 * Find relations by entity (as source or target).
	 *
	 * @param int $entityId Entity ID.
	 *
	 * @return array<int, array<string, mixed>> Relations.
	 */
	public function findByEntity(int $entityId): array
	{
		global $wpdb;
		$table = $wpdb->prefix . 'aeg_relations';

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				WHERE source_entity_id = %d OR target_entity_id = %d
				ORDER BY created_at DESC",
				$entityId,
				$entityId
			),
			ARRAY_A
		);

		return $rows ?: [];
	}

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
	): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'aeg_relations';

		$result = $wpdb->delete(
			$table,
			[
				'source_entity_id' => $sourceEntityId,
				'relation_type'    => $relationType,
				'target_entity_id' => $targetEntityId,
			],
			['%d', '%s', '%d']
		);

		if ($result === false) {
			Logger::error(
				'Failed to remove relation',
				[
					'source_entity_id' => $sourceEntityId,
					'relation_type'    => $relationType,
					'target_entity_id' => $targetEntityId,
					'error'            => $wpdb->last_error,
				]
			);

			return false;
		}

		Logger::debug(
			'Relation removed',
			[
				'source_entity_id' => $sourceEntityId,
				'relation_type'    => $relationType,
				'target_entity_id' => $targetEntityId,
			]
		);

		return true;
	}

	/**
	 * Move all relations involving source entity to canonical.
	 *
	 * M6.3 Entity Merger (ENTITY-MANAGER-DESIGN §12.3, §12.6).
	 * For each relation where source participates (as source or
	 * as target):
	 * - dropped when mapping produces a self-loop (new source ===
	 *   new target);
	 * - dropped when the mapped triple already exists (canonical
	 *   side wins);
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
	 */
	public function moveEntityRelations(
		int $sourceEntityId,
		int $canonicalEntityId
	): array {
		global $wpdb;

		$table = $wpdb->prefix . 'aeg_relations';

		$moved   = 0;
		$dropped = 0;
		$error   = null;

		$sourceRelations = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, source_entity_id, relation_type, target_entity_id
				 FROM {$table}
				WHERE source_entity_id = %d
				   OR target_entity_id = %d",
				$sourceEntityId,
				$sourceEntityId
			),
			ARRAY_A
		);

		if (null === $sourceRelations) {
			return [
				'moved'   => 0,
				'dropped' => 0,
				'error'   => 'Failed to read source entity relations: ' . $wpdb->last_error,
			];
		}

		foreach ($sourceRelations as $relation) {
			$relationId   = (int) $relation['id'];
			$relationType = (string) $relation['relation_type'];

			/*
			 * Map the participating side to canonical.
			 */
			$newSource = (int) $relation['source_entity_id'] === $sourceEntityId
				? $canonicalEntityId
				: (int) $relation['source_entity_id'];
			$newTarget = (int) $relation['target_entity_id'] === $sourceEntityId
				? $canonicalEntityId
				: (int) $relation['target_entity_id'];

			/*
			 * Self-loop after mapping: relation would point
			 * canonical to itself — drop it.
			 */
			if ($newSource === $newTarget) {
				$deleted = $wpdb->delete(
					$table,
					['id' => $relationId],
					['%d']
				);

				if (false === $deleted || 0 === $deleted) {
					$error = 'Failed to drop self-loop relation #'
						. $relationId . ': ' . $wpdb->last_error;
					break;
				}

				$dropped++;
				continue;
			}

			/*
			 * Conflict check: the mapped triple already exists.
			 */
			$conflictId = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id
					 FROM {$table}
					WHERE source_entity_id = %d
					  AND relation_type = %s
					  AND target_entity_id = %d
					LIMIT 1",
					$newSource,
					$relationType,
					$newTarget
				)
			);

			if ('' !== $wpdb->last_error) {
				$error = 'Conflict check failed for relation #'
					. $relationId . ': ' . $wpdb->last_error;
				break;
			}

			if (null !== $conflictId) {
				/*
				 * Canonical side wins: drop the duplicate
				 * source relation.
				 */
				$deleted = $wpdb->delete(
					$table,
					['id' => $relationId],
					['%d']
				);

				if (false === $deleted || 0 === $deleted) {
					$error = 'Failed to drop duplicate source relation #'
						. $relationId . ': ' . $wpdb->last_error;
					break;
				}

				$dropped++;
				continue;
			}

			/*
			 * No conflict: move the relation to canonical.
			 */
			$updatedRows = $wpdb->update(
				$table,
				[
					'source_entity_id' => $newSource,
					'target_entity_id' => $newTarget,
				],
				['id' => $relationId],
				['%d', '%d'],
				['%d']
			);

			if (false === $updatedRows || 0 === $updatedRows) {
				$error = 'Failed to move source relation #'
					. $relationId . ': ' . $wpdb->last_error;
				break;
			}

			$moved++;
		}

		if (null !== $error) {
			Logger::error(
				'Entity relations move failed',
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
			'Entity relations moved',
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
	 * Validate relation type against controlled dictionary.
	 *
	 * @param string $relationType Relation type.
	 *
	 * @return bool Valid.
	 */
	private function isValidRelationType(string $relationType): bool
	{
		/**
		 * Filters allowed relation types.
		 *
		 * @param array<string> $types Allowed relation types.
		 */
		$allowedTypes = apply_filters('aeg_relation_types', self::RELATION_TYPES);

		return in_array($relationType, $allowedTypes, true);
	}
} 