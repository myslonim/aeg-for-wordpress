<?php
/**
 * Post permalink as visitors see it (1.0.0-beta3).
 *
 * With %category% in the permalink structure WordPress puts the post's
 * category with the lowest ID into the address; Yoast SEO replaces it
 * with the post's primary category through the `post_link_category`
 * filter — on the front end only. AEG builds the graph when a post is
 * saved, in admin-ajax ("Find entities in all posts") and in WP-CLI, so
 * the Article url / @id got the lowest-ID category (gusar.by:
 * /vazhno/sarma/ instead of /vvt/rszo/sarma/).
 *
 * This helper applies the same primary category in every context:
 * - only while Yoast SEO is active (old Yoast post meta left after Yoast
 *   was removed does not count: WordPress then uses the lowest-ID
 *   category on the front end too);
 * - only when that category exists and is assigned to the post;
 * - Rank Math needs nothing here: it filters `post_link_category` with
 *   its primary category in every context (front end, admin, admin-ajax,
 *   WP-CLI), so get_permalink() already returns the visitors' address
 *   (checked on topseo.by, Rank Math SEO, 2026-12-04: primary category
 *   changed in the editor and back, and the bulk search re-run — url and
 *   @id followed it each time); other SEO plugins can plug in through the
 *   `aeg_primary_category` filter;
 * - otherwise the plain get_permalink() result, as before.
 *
 * Not a canonical URL: a canonical typed by hand in an SEO plugin is a
 * separate matter.
 *
 * @package AEG\Support
 * @since   1.0.0-beta3
 */

declare(strict_types=1);

namespace AEG\Support;

final class PostPermalink
{
	/** Yoast SEO post meta: primary category term ID (also watched by GraphIntegration). */
	public const YOAST_PRIMARY_META = '_yoast_wpseo_primary_category';

	/**
	 * Permalink of a post with its primary category (see class doc).
	 *
	 * @param \WP_Post|int $post Post or post ID.
	 *
	 * @return string|false Same contract as get_permalink().
	 */
	public static function get($post)
	{
		$post = get_post($post);
		if (! $post instanceof \WP_Post) {
			return false;
		}

		$primary = self::primaryCategory($post);
		if (null === $primary) {
			return get_permalink($post);
		}

		$postId   = (int) $post->ID;
		$callback = static function ($category, $categories = [], $linkPost = null) use ($postId, $primary) {
			return ($linkPost instanceof \WP_Post && (int) $linkPost->ID === $postId) ? $primary : $category;
		};

		add_filter('post_link_category', $callback, PHP_INT_MAX, 3);
		try {
			$url = get_permalink($post);
		} finally {
			remove_filter('post_link_category', $callback, PHP_INT_MAX);
		}

		return $url;
	}

	/**
	 * Primary category of a post, if it should shape the permalink.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return \WP_Term|null Null: keep the WordPress choice.
	 */
	public static function primaryCategory(\WP_Post $post): ?\WP_Term
	{
		$categories = function_exists('wp_get_post_categories')
			? array_map('intval', (array) wp_get_post_categories((int) $post->ID))
			: [];
		if (count($categories) < 2) {
			return null; // One category or none: nothing to choose (unchanged behaviour).
		}

		$termId = defined('WPSEO_VERSION')
			? (int) get_post_meta((int) $post->ID, self::YOAST_PRIMARY_META, true)
			: 0;

		/**
		 * Filters the primary category ID used in the post permalink.
		 *
		 * @param int      $termId     Category ID (0 = WordPress choice).
		 * @param \WP_Post $post       Post.
		 * @param int[]    $categories IDs of the post's categories.
		 */
		$termId = (int) apply_filters('aeg_primary_category', $termId, $post, $categories);

		if ($termId <= 0 || ! in_array($termId, $categories, true)) {
			return null;
		}

		$term = get_term($termId, 'category');

		return $term instanceof \WP_Term ? $term : null;
	}
}
