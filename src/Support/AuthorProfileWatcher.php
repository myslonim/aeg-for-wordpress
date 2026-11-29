<?php
/**
 * Author profile watcher (alpha26).
 *
 * The author node of every post (Person: name, url, description) is built
 * by GraphBuilder from the WordPress profile: display_name ("Display name
 * publicly as"), user_nicename (author page URL) and "Biographical Info"
 * (user meta `description`). The graph and schema caches did not notice a
 * profile change, so the old name stayed in the markup until the post was
 * saved again or "Find entities in all posts" ran (topseo.by, 2026-11-11).
 *
 * When one of these fields changes for a user with published posts, the
 * site identity revision is bumped (SiteIdentity::bumpRevision()): every
 * cache key changes at once and each post rebuilds its markup on the next
 * view — the same path as saving AEG → Organization. Users without
 * published posts (subscribers, shop customers) never trigger it; one
 * request bumps at most once.
 *
 * @package AEG\Support
 * @since   1.0.0-alpha26
 */

declare(strict_types=1);

namespace AEG\Support;

final class AuthorProfileWatcher
{
	/** Profile fields (wp_users columns) used in the author node. */
	private const USER_FIELDS = [ 'display_name', 'user_nicename' ];

	/** User meta keys used in the author node. */
	private const META_KEYS = [ 'description' ];

	/** Whether this request already bumped the revision. */
	private static bool $bumped = false;

	/**
	 * Register the listeners.
	 *
	 * @return void
	 */
	public static function register(): void
	{
		add_action('profile_update', [ self::class, 'onProfileUpdate' ], 10, 2);
		add_action('added_user_meta', [ self::class, 'onUserMetaChanged' ], 10, 3);
		add_action('updated_user_meta', [ self::class, 'onUserMetaChanged' ], 10, 3);
		add_action('deleted_user_meta', [ self::class, 'onUserMetaChanged' ], 10, 3);
	}

	/**
	 * profile_update: compare the stored row before and after the update.
	 *
	 * @param mixed $userId      User ID.
	 * @param mixed $oldUserData WP_User before the update.
	 *
	 * @return void
	 */
	public static function onProfileUpdate($userId, $oldUserData = null): void
	{
		$userId = (int) $userId;
		if ($userId <= 0 || ! $oldUserData instanceof \WP_User) {
			return;
		}

		$current = get_userdata($userId);
		if (! $current instanceof \WP_User) {
			return;
		}

		foreach (self::USER_FIELDS as $field) {
			$before = (string) ($oldUserData->data->$field ?? '');
			$after  = (string) ($current->data->$field ?? '');

			if ($before !== $after) {
				self::bumpIfAuthor($userId);
				return;
			}
		}
	}

	/**
	 * added_user_meta / updated_user_meta ($metaId, $userId, $metaKey) and
	 * deleted_user_meta ($metaIds, $userId, $metaKey). WordPress fires the
	 * update hook only when the value really changes.
	 *
	 * @param mixed $metaId  Meta ID(s).
	 * @param mixed $userId  User ID.
	 * @param mixed $metaKey Meta key.
	 *
	 * @return void
	 */
	public static function onUserMetaChanged($metaId, $userId, $metaKey): void
	{
		if (in_array((string) $metaKey, self::META_KEYS, true)) {
			self::bumpIfAuthor((int) $userId);
		}
	}

	/**
	 * Bump the site identity revision when the user has published posts.
	 *
	 * @param int $userId User ID.
	 *
	 * @return void
	 */
	private static function bumpIfAuthor(int $userId): void
	{
		if (self::$bumped || $userId <= 0) {
			return;
		}

		if (! function_exists('count_user_posts') || ! method_exists('\AEG\Support\SiteIdentity', 'bumpRevision')) {
			return;
		}

		$types = array_values(get_post_types([ 'public' => true ]));
		if ($types === [] || (int) count_user_posts($userId, $types, true) < 1) {
			return;
		}

		self::$bumped = true;
		SiteIdentity::bumpRevision();

		Logger::info('Author profile changed: markup caches rebuilt', [ 'user_id' => $userId ]);
	}
}
