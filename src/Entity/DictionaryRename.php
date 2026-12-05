<?php
/**
 * Site Dictionary rename → entity rename or merge (alpha26).
 *
 * AEG identifies an entity by its name and type, so changing the main
 * name of a Dictionary entry ("Ращеня Олег" → "Ращеня Олег Анатольевич",
 * MnSVU.org) made the next detection create a second entity and left the
 * old one behind — with the manual description / links and the editor's
 * roles in posts attached to it. When an entry is saved with another main
 * name, apply() follows the change in the entity storage:
 *
 * - no entity with the new name yet → the old entity is renamed in place
 *   (same id: links, relations, manual edits and roles are kept);
 * - an entity with the new name exists (the search already ran) → the old
 *   one is merged into it with the Entity Merger rules (links and
 *   relations move, the old one becomes "merged"), and the editor's roles
 *   stored for the old id move to the new one;
 * - no entity with the old name, or it is already merged → nothing to do.
 *
 * ENTITY-MANAGER-DESIGN §11.2.1: the name stays read-only in the Entity
 * Editor; the Dictionary, which owns canonical names, may change it.
 *
 * @package AEG\Entity
 * @since   1.0.0-alpha26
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

namespace AEG\Entity;

use AEG\Repository\EntityLinkRepository;
use AEG\Repository\EntityRepository;
use AEG\Support\Logger;

final class DictionaryRename
{
	/**
	 * Follow a main name change of a Dictionary entry.
	 *
	 * @param string $type    Entity type (Place | Organization | Person).
	 * @param string $oldName Main name before the edit.
	 * @param string $newName Main name after the edit.
	 *
	 * @return array{0: string, 1: string}|null Notice [type, text], or null when nothing happened.
	 */
	public static function apply(string $type, string $oldName, string $newName): ?array
	{
		$oldName = trim($oldName);
		$newName = trim($newName);

		if ($oldName === '' || $newName === '' || $oldName === $newName || ! method_exists(EntityRepository::class, 'rename')) {
			return null;
		}

		$repository = new EntityRepository();
		$old        = $repository->findByIdentity((new Entity($type, $oldName))->getNormalizedName(), $type);

		if (null === $old || null === $old->getId() || 'merged' === $old->getStatus()) {
			return null;
		}

		$oldId = (int) $old->getId();
		$new   = $repository->findByIdentity((new Entity($type, $newName))->getNormalizedName(), $type);

		// Same identity (letter case, spaces) or no entity with the new name: rename in place.
		if (null === $new || (int) $new->getId() === $oldId) {
			if ($repository->rename($oldId, $newName)) {
				return [
					'success',
					sprintf(
						/* translators: 1: old name, 2: new name. */
						__('The entity "%1$s" is renamed to "%2$s": its links to posts, description, links and roles in posts are kept. Clear the page cache so that visitors see the new name.', 'aeg-ai-entity-graph'),
						$oldName,
						$newName
					),
				];
			}

			return self::failure($oldName, $newName);
		}

		$target = $repository->resolveCanonical((int) $new->getId()) ?? $new;

		if (null === $target->getId() || (int) $target->getId() === $oldId || ! class_exists(EntityMergeService::class)) {
			return self::failure($oldName, $newName);
		}

		$targetId = (int) $target->getId();
		$postIds  = self::linkedPosts($oldId);

		if (! (new EntityMergeService($repository))->merge($oldId, $targetId)) {
			return self::failure($oldName, $newName);
		}

		self::moveEditorialRoles($postIds, $oldId, $targetId);

		Logger::info(
			'Entity merged after a Site Dictionary rename',
			[
				'source_id'    => $oldId,
				'canonical_id' => $targetId,
				'old_name'     => $oldName,
				'new_name'     => $newName,
			]
		);

		return [
			'success',
			sprintf(
				/* translators: 1: old name, 2: new name. */
				__('The entity "%1$s" is merged into "%2$s", which already existed: links to posts and roles in posts moved to it, the old one is marked as merged. Clear the page cache so that visitors see the new name.', 'aeg-ai-entity-graph'),
				$oldName,
				$target->getName()
			),
		];
	}

	/**
	 * Notice when the rename could not be followed.
	 *
	 * @param string $oldName Old name.
	 * @param string $newName New name.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function failure(string $oldName, string $newName): array
	{
		Logger::warning(
			'Site Dictionary rename not applied to the entity',
			[
				'old_name' => $oldName,
				'new_name' => $newName,
			]
		);

		return [
			'warning',
			sprintf(
				/* translators: 1: old name, 2: new name. */
				__('The entity "%1$s" could not be renamed to "%2$s" automatically. After "Find entities in all posts" merge them in AEG → Entities (Merge).', 'aeg-ai-entity-graph'),
				$oldName,
				$newName
			),
		];
	}

	/**
	 * Posts linked to an entity, and posts whose stored role choices name
	 * it (after a search under the new name the old entity may have no
	 * links left while a choice made for it is still stored).
	 *
	 * @param int $entityId Entity ID.
	 *
	 * @return int[]
	 */
	private static function linkedPosts(int $entityId): array
	{
		global $wpdb;

		$postIds = [];

		foreach ((new EntityLinkRepository())->findByEntity($entityId) as $link) {
			$postId = (int) ($link['post_id'] ?? 0);

			if ($postId > 0) {
				$postIds[ $postId ] = $postId;
			}
		}

		// Serialized map entity_id => context: an integer key is stored as "i:{id};".
		$withRole = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
				EntityLinkRepository::EDITORIAL_META_KEY,
				'%' . $wpdb->esc_like('i:' . $entityId . ';') . '%'
			)
		);

		foreach ((array) $withRole as $postId) {
			$postId = (int) $postId;

			if ($postId > 0) {
				$postIds[ $postId ] = $postId;
			}
		}

		return array_values($postIds);
	}

	/**
	 * Move the editor's role choices (post meta keyed by entity id) from the
	 * merged entity to its canonical one; a choice already made for the
	 * canonical entity wins.
	 *
	 * @param int[] $postIds  Posts.
	 * @param int   $fromId   Merged entity ID.
	 * @param int   $toId     Canonical entity ID.
	 *
	 * @return void
	 */
	private static function moveEditorialRoles(array $postIds, int $fromId, int $toId): void
	{
		$links = new EntityLinkRepository();

		foreach ($postIds as $postId) {
			$contexts = $links->getEditorialContexts($postId);

			if (! isset($contexts[ $fromId ])) {
				continue;
			}

			if (! isset($contexts[ $toId ])) {
				$contexts[ $toId ] = $contexts[ $fromId ];
			}

			unset($contexts[ $fromId ]);
			$links->saveEditorialContexts($postId, $contexts);
		}
	}
}
