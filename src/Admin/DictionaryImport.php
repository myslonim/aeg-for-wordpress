<?php
/**
 * AEG → Dictionary → People: import people from post titles (alpha24).
 *
 * A site often has a post about each person whose title is the full name
 * (MnSVU.org: categories "Персона", "Выпускники Минского СВУ" — hundreds of
 * people). The editor chooses a category; the card lists the names that
 * AEG\Entity\PersonNameParser recognizes in the titles of its published
 * posts (child categories included), marks those already in the Dictionary
 * (site entries of any status and built-in ones; е and ё are the same
 * letter) and adds the ticked ones as Person entries: canonical name and
 * variants, no description or links (they are added later in the usual
 * form). Nothing is added without a tick. The new people reach existing
 * posts after "Find entities in all posts".
 *
 * The form sends post IDs only: the server reads each title again, so the
 * entry cannot be altered on the way. Same nonce and capability as the
 * other Dictionary actions (DictionaryPage::render() → handleActions()).
 *
 * @package AEG\Admin
 * @since   1.0.0-alpha24
 */

declare(strict_types=1);

/*
 * Justified exception (SECURITY-AUDIT.md §8): the GET parameters read here only choose what the
 * admin screen shows (tab, filter, page, the notice after a redirect, the start of a run whose
 * AJAX steps check their own nonce). Every change of data is a POST checked with a nonce and
 * current_user_can().
 */
// phpcs:disable WordPress.Security.NonceVerification.Recommended

namespace AEG\Admin;

use AEG\Entity\PersonNameParser;
use AEG\Repository\DictionaryRepository;

final class DictionaryImport
{
	/** Posts of a category read at most. */
	private const MAX_POSTS = 1000;

	/** GET parameter with the chosen category. */
	private const CATEGORY_PARAM = 'aeg_import_cat';

	/** POST field with the ticked post IDs. */
	private const POSTS_FIELD = 'aeg_import_posts';

	/**
	 * The card on the People tab: category choice, recognized names with
	 * ticks, titles without a name.
	 *
	 * @param DictionaryRepository $repository Dictionary repository.
	 *
	 * @return void
	 */
	public static function render(DictionaryRepository $repository): void
	{
		if (! class_exists(PersonNameParser::class)) {
			return;
		}

		$categoryId = isset($_GET[ self::CATEGORY_PARAM ]) ? absint(wp_unslash($_GET[ self::CATEGORY_PARAM ])) : 0;

		echo '<div class="card" style="max-width: none; margin: 12px 0 16px;">';
		echo '<h2 class="title">' . esc_html__('People from post titles', 'aeg-ai-entity-graph') . '</h2>';
		echo '<p>' . esc_html__('If the site has a post about each person and its title is the full name — surname, first name and patronymic, also after a rank or a word like "Died" — AEG can add these people to the Dictionary. Choose the category of such posts, tick the people and add them.', 'aeg-ai-entity-graph') . '</p>';

		echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" style="margin: 0 0 12px;">';
		echo '<input type="hidden" name="page" value="' . esc_attr(DictionaryPage::PAGE_SLUG) . '" />';
		echo '<input type="hidden" name="type" value="Person" />';
		wp_dropdown_categories(
			[
				'name'              => self::CATEGORY_PARAM,
				'id'                => self::CATEGORY_PARAM,
				'selected'          => $categoryId,
				'show_count'        => true,
				'hierarchical'      => true,
				'hide_empty'        => true,
				'orderby'           => 'name',
				'show_option_none'  => __('— Choose a category —', 'aeg-ai-entity-graph'),
				'option_none_value' => '0',
			]
		);
		echo ' <button type="submit" class="button">' . esc_html__('Show people', 'aeg-ai-entity-graph') . '</button>';
		echo '</form>';

		if ($categoryId > 0) {
			self::renderProposals($repository, $categoryId);
		}

		echo '</div>';
	}

	/**
	 * Add the ticked people (action import_persons).
	 *
	 * @param DictionaryRepository $repository Dictionary repository.
	 *
	 * @return array<int, array{0: string, 1: string}> Messages: [type, text].
	 */
	public static function handle(DictionaryRepository $repository): array
	{
		if (! class_exists(PersonNameParser::class)) {
			return [];
		}

		$ids = isset($_POST[ self::POSTS_FIELD ]) ? array_map('absint', (array) wp_unslash($_POST[ self::POSTS_FIELD ])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() runs only from DictionaryPage::handleActions() after wp_verify_nonce().
		$ids = array_slice(array_values(array_unique(array_filter(array_map('absint', $ids)))), 0, self::MAX_POSTS);

		if ($ids === []) {
			return [ [ 'warning', __('Nobody is ticked: nothing was added.', 'aeg-ai-entity-graph') ] ];
		}

		$known   = self::knownKeys($repository);
		$added   = 0;
		$already = 0;
		$failed  = 0;

		foreach ($ids as $postId) {
			$post = get_post($postId);

			if (! $post instanceof \WP_Post || 'publish' !== $post->post_status || 'post' !== $post->post_type) {
				continue;
			}

			$name = PersonNameParser::parse((string) $post->post_title);

			if (null === $name) {
				continue;
			}

			$key = self::key($name['canonical']);

			if (isset($known[ $key ])) {
				$already++;
				continue;
			}

			$saved = $repository->save(
				[
					'entity_type' => 'Person',
					'canonical'   => $name['canonical'],
					'variants'    => $name['variants'],
					'description' => '',
					'same_as'     => [],
					'properties'  => [],
					'status'      => 'active',
				]
			);

			if ($saved > 0) {
				$added++;
				$known[ $key ] = true;
			} else {
				$failed++;
			}
		}

		$messages = [
			[
				'success',
				sprintf(
					/* translators: 1: people added, 2: people already in the Dictionary. */
					__('Added to the Dictionary: %1$d. Already there: %2$d.', 'aeg-ai-entity-graph'),
					$added,
					$already
				),
			],
		];

		if ($failed > 0) {
			$messages[] = [
				'error',
				sprintf(
					/* translators: %d: entries not saved. */
					__('Not saved: %d (see the AEG log).', 'aeg-ai-entity-graph'),
					$failed
				),
			];
		}

		if ($added > 0) {
			$messages[] = [ 'info', __('Now press "Find entities in all posts" above: the new people will be found in the existing posts.', 'aeg-ai-entity-graph') ];
		}

		return $messages;
	}

	/**
	 * Recognized names of a category with ticks, and titles without a name.
	 *
	 * @param DictionaryRepository $repository Dictionary repository.
	 * @param int                  $categoryId Category ID.
	 *
	 * @return void
	 */
	private static function renderProposals(DictionaryRepository $repository, int $categoryId): void
	{
		$known   = self::knownKeys($repository);
		$people  = [];
		$skipped = [];

		foreach (self::categoryPosts($categoryId) as $post) {
			$name = PersonNameParser::parse((string) $post->post_title);

			if (null === $name) {
				$skipped[] = $post;
				continue;
			}

			$key = self::key($name['canonical']);

			if (! isset($people[ $key ])) {
				$people[ $key ] = [ 'name' => $name, 'post' => $post, 'known' => isset($known[ $key ]) ];
			}
		}

		if ($people === []) {
			echo '<p>' . esc_html__('No full names (surname, first name and patronymic) were recognized in the titles of this category.', 'aeg-ai-entity-graph') . '</p>';
			self::renderSkipped($skipped);
			return;
		}

		$new = count(array_filter($people, static fn (array $row): bool => ! $row['known']));

		echo '<p><strong>' . esc_html(sprintf(
			/* translators: 1: people recognized, 2: new people, 3: people already in the Dictionary. */
			__('Recognized people: %1$d, new: %2$d, already in the Dictionary: %3$d.', 'aeg-ai-entity-graph'),
			count($people),
			$new,
			count($people) - $new
		)) . '</strong></p>';

		echo '<form method="post" action="">';
		wp_nonce_field('aeg_dictionary_action', 'aeg_dictionary_nonce');
		echo '<input type="hidden" name="action" value="import_persons" />';
		echo '<input type="hidden" name="entity_type" value="Person" />';

		echo '<table class="wp-list-table widefat fixed striped" style="margin: 0 0 12px;">';
		echo '<thead><tr>';
		echo '<td class="manage-column check-column"><input type="checkbox" id="aeg-import-all" checked /></td>';
		echo '<th>' . esc_html__('Name in the Dictionary', 'aeg-ai-entity-graph') . '</th>';
		echo '<th>' . esc_html__('Variants', 'aeg-ai-entity-graph') . '</th>';
		echo '<th>' . esc_html__('Post', 'aeg-ai-entity-graph') . '</th>';
		echo '</tr></thead><tbody>';

		foreach ($people as $row) {
			$post = $row['post'];
			echo '<tr>';

			if ($row['known']) {
				echo '<th scope="row" class="check-column"></th>';
			} else {
				echo '<th scope="row" class="check-column"><input type="checkbox" class="aeg-import-item" name="' . esc_attr(self::POSTS_FIELD) . '[]" value="' . esc_attr((string) $post->ID) . '" checked /></th>';
			}

			echo '<td>' . esc_html($row['name']['canonical']);
			if ($row['known']) {
				echo '<br><span class="description">' . esc_html__('already in the Dictionary', 'aeg-ai-entity-graph') . '</span>';
			}
			echo '</td>';
			echo '<td>' . esc_html(implode(', ', $row['name']['variants'])) . '</td>';
			echo '<td><a href="' . esc_url((string) get_permalink($post)) . '" target="_blank" rel="noopener">' . esc_html(self::plainTitle($post)) . '</a></td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		if ($new > 0) {
			echo '<button type="submit" class="button button-primary">' . esc_html__('Add the ticked people to the Dictionary', 'aeg-ai-entity-graph') . '</button>';
		}

		echo '</form>';
		?>
<script>
(function () {
	var all = document.getElementById('aeg-import-all');
	if (!all) { return; }
	all.addEventListener('change', function () {
		var items = document.querySelectorAll('.aeg-import-item');
		for (var i = 0; i < items.length; i++) { items[i].checked = all.checked; }
	});
})();
</script>
		<?php
		self::renderSkipped($skipped);
	}

	/**
	 * Collapsed list of titles without a recognized name.
	 *
	 * @param \WP_Post[] $posts Posts.
	 *
	 * @return void
	 */
	private static function renderSkipped(array $posts): void
	{
		if ($posts === []) {
			return;
		}

		echo '<details style="margin: 12px 0 0;">';
		echo '<summary style="cursor: pointer;">' . esc_html(sprintf(
			/* translators: %d: titles without a recognized name. */
			__('Titles without a recognized name: %d (such people are added by hand)', 'aeg-ai-entity-graph'),
			count($posts)
		)) . '</summary><ul style="margin: 8px 0 0 18px; list-style: disc;">';

		foreach ($posts as $post) {
			echo '<li><a href="' . esc_url((string) get_permalink($post)) . '" target="_blank" rel="noopener">' . esc_html(self::plainTitle($post)) . '</a></li>';
		}

		echo '</ul></details>';
	}

	/**
	 * Published posts of a category (child categories included), by title.
	 *
	 * @param int $categoryId Category ID.
	 *
	 * @return \WP_Post[]
	 */
	private static function categoryPosts(int $categoryId): array
	{
		$posts = get_posts(
			[
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'cat'                    => $categoryId,
				'numberposts'            => self::MAX_POSTS,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);

		return array_values(array_filter($posts, static fn ($post): bool => $post instanceof \WP_Post));
	}

	/**
	 * Keys of the people already known: site entries of any status and
	 * built-in entries.
	 *
	 * @param DictionaryRepository $repository Dictionary repository.
	 *
	 * @return array<string, true>
	 */
	private static function knownKeys(DictionaryRepository $repository): array
	{
		if (method_exists($repository, 'canonicalNames')) {
			$names = $repository->canonicalNames('Person');
		} else {
			$names = array_map(
				static fn (array $entry): string => (string) ($entry['canonical'] ?? ''),
				$repository->findAllByType('Person')
			);
		}

		if (method_exists('\AEG\Entity\Detectors\PersonDetector', 'builtInDictionary')) {
			foreach (\AEG\Entity\Detectors\PersonDetector::builtInDictionary() as $entry) {
				$names[] = (string) ($entry['canonical'] ?? '');
			}
		}

		$keys = [];

		foreach ($names as $name) {
			$key = self::key((string) $name);
			if ($key !== '') {
				$keys[ $key ] = true;
			}
		}

		return $keys;
	}

	/**
	 * Comparison key of a name: lower case, е = ё, collapsed whitespace.
	 *
	 * @param string $name Name.
	 *
	 * @return string
	 */
	private static function key(string $name): string
	{
		$key = str_replace('ё', 'е', mb_strtolower(trim($name), 'UTF-8'));

		return trim((string) preg_replace('/\s+/u', ' ', $key));
	}

	/**
	 * Post title as plain text.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return string
	 */
	private static function plainTitle(\WP_Post $post): string
	{
		return wp_strip_all_tags(html_entity_decode((string) $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}
}
