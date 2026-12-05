<?php
/**
 * «AEG → Организация сайта → Типы статей» (alpha28, AEO/GEO item 7): the
 * Schema.org type of articles by category — Article (default), NewsArticle
 * or BlogPosting. A category has its own type or the type of its parent
 * (a top-level category without a type: the default). The rules for a post
 * with several categories and the choice in the AEG box of a post:
 * AEG\Support\ArticleType. Saving the table bumps the site identity
 * revision: the markup of all pages is rebuilt the next time they are
 * opened.
 *
 * @package AEG\Admin
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Admin;

use AEG\Support\ArticleType;

final class ArticleTypesTab
{
	/** Tab key in the page URL (&tab=…). */
	public const TAB = 'article-types';

	/** Nonce field and action. */
	private const NONCE_FIELD  = 'aeg_article_types_nonce';
	private const NONCE_ACTION = 'aeg_article_types_save';

	/** Value of "as the parent / default" in the form. */
	private const INHERIT = '';

	/**
	 * Render the tab (and handle its form).
	 *
	 * @return void
	 */
	public static function render(): void
	{
		self::handleSave();

		settings_errors('aeg_article_types');

		echo '<p>' . esc_html__('The type of the articles in the markup, by category: Article for articles, analysis and reviews; NewsArticle for news about an event or a fact; BlogPosting for author blog posts. Google supports the three alike: the type tells search engines and AI what the publication is, it gives no extra ranking. Choose by the nature of the publications, not because the site is a blog.', 'aeg-ai-entity-graph') . '</p>';
		echo '<p>' . esc_html__('A subcategory without its own type takes the type of its parent. A post in several categories takes the type of its primary category (Yoast SEO, Rank Math); with no primary category — the type shared by its categories; if they differ, Article, and the validator suggests choosing. The type chosen in the AEG box of a post wins over the categories.', 'aeg-ai-entity-graph') . '</p>';
		echo '<p>' . esc_html__('The type chosen for a post in the SEO plugin (Yoast SEO: "Schema" tab of the post; Rank Math: "Schema" → Article) also wins over the categories: AEG keeps the choices of the editors, also after the article markup of the SEO plugin is turned off. Order: AEG box of the post → SEO plugin choice of the post → categories.', 'aeg-ai-entity-graph') . '</p>';

		$categories = get_terms([
			'taxonomy'   => 'category',
			'hide_empty' => false,
			'orderby'    => 'name',
		]);
		if (! is_array($categories) || $categories === []) {
			echo '<p>' . esc_html__('The site has no categories.', 'aeg-ai-entity-graph') . '</p>';
			return;
		}

		$own = ArticleType::categoryTypes();

		// alpha28 (item 7 step 2): what other markup prints now — to move it to AEG.
		$external = class_exists('\AEG\Support\ExternalArticleType') ? \AEG\Support\ExternalArticleType::byCategory() : [];
		if (class_exists('\AEG\Support\ExternalArticleType')) {
			$yoast = \AEG\Support\ExternalArticleType::yoastSetting();
			if ('' !== $yoast) {
				echo '<div class="notice notice-info inline"><p>' . esc_html(sprintf(
					/* translators: %s: Schema.org type or "none". */
					__('Yoast SEO setting (confirmed): the default article type of posts is %s (Yoast SEO → Settings → Content types → Posts). A post may have its own type in its Yoast "Schema" tab.', 'aeg-ai-entity-graph'),
					'None' === $yoast ? __('none (Yoast prints no article unless a post has its own type)', 'aeg-ai-entity-graph') : $yoast
				)) . '</p></div>';
			}
			echo '<p>' . esc_html__('"Other markup" — the article type that Yoast SEO, Rank Math, the theme or another plugin prints on the checked posts of the category (the data comes from the validation of a post: when it is saved or in the bulk validation of AEG → Validator). The source "Yoast SEO" / "Rank Math" is confirmed by their markup block; "theme or another block" is an assumption from the page only. "Suggestion" — the type every checked post of the category prints (at least two posts), when it differs from AEG: move it to AEG, then turn the other article markup off (validator AEG-SCHEMA-012 shows the duplicate).', 'aeg-ai-entity-graph') . '</p>';
			if ($external === []) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__('No data on other markup yet: run the bulk validation (AEG → Validator) or save a few posts.', 'aeg-ai-entity-graph') . '</p></div>';
			}
		}

		echo '<form method="post">';
		wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
		echo '<table class="widefat striped" style="max-width: 1200px;"><thead><tr>'
			. '<th>' . esc_html__('Category', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Posts', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Article type', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('In the markup', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Other markup (checked posts)', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Suggestion', 'aeg-ai-entity-graph') . '</th>'
			. '</tr></thead><tbody>';
		$suggested = 0;

		foreach (self::tree($categories) as [ $term, $depth ]) {
			$termId    = (int) $term->term_id;
			$value     = $own[$termId] ?? self::INHERIT;
			$effective = ArticleType::forCategory($termId);
			$inherit   = $term->parent > 0
				? __('As the parent category', 'aeg-ai-entity-graph')
				: __('Default (Article)', 'aeg-ai-entity-graph');

			echo '<tr><td>' . esc_html(str_repeat('— ', $depth) . $term->name) . ' <code>' . esc_html($term->slug) . '</code></td>';
			echo '<td>' . esc_html((string) (int) $term->count) . '</td>';
			echo '<td><select name="aeg_article_type[' . esc_attr((string) $termId) . ']">';
			echo '<option value=""' . selected($value, self::INHERIT, false) . '>' . esc_html($inherit) . '</option>';
			foreach (ArticleType::TYPES as $type) {
				echo '<option value="' . esc_attr($type) . '"' . selected($value, $type, false) . '>' . esc_html(ArticleType::label($type)) . '</option>';
			}
			echo '</select></td>';

			$from = '';
			if ($effective['from'] > 0 && $effective['from'] !== $termId) {
				$parent = get_term($effective['from'], 'category');
				$from   = $parent instanceof \WP_Term
					? ' ' . sprintf(
						/* translators: %s: category name. */
						__('(from «%s»)', 'aeg-ai-entity-graph'),
						$parent->name
					)
					: '';
			}
			echo '<td>' . esc_html($effective['type'] . $from) . '</td>';

			// Other markup and suggestion (step 2).
			$stats      = $external[$termId] ?? null;
			$otherText  = '—';
			$suggestion = '';
			if (is_array($stats) && $stats['checked'] > 0) {
				$parts = [];
				foreach ($stats['types'] as $type => $count) {
					$parts[] = $type . ' ×' . $count;
				}
				$sources = [];
				foreach (array_keys($stats['sources']) as $source) {
					$sources[] = self::sourceLabel((string) $source);
				}
				$otherText = ($parts === [] ? __('none', 'aeg-ai-entity-graph') : implode(', ', $parts) . ' — ' . implode(', ', $sources))
					. ' (' . $stats['checked'] . ')';
				$candidate = \AEG\Support\ExternalArticleType::suggestion($stats);
				if ('' !== $candidate && $candidate !== $effective['type']) {
					$suggestion = $candidate;
					$suggested++;
				}
			}
			echo '<td>' . esc_html($otherText) . '</td>';
			echo '<td>' . ('' !== $suggestion ? '<strong>' . esc_html(ArticleType::label($suggestion)) . '</strong>' : '—') . '</td></tr>';
		}

		echo '</tbody></table>';
		submit_button(__('Save', 'aeg-ai-entity-graph'));
		if ($suggested > 0) {
			submit_button(
				sprintf(
					/* translators: %d: number of categories. */
					__('Apply the suggestions (%d)', 'aeg-ai-entity-graph'),
					$suggested
				),
				'secondary',
				'aeg_apply_suggestions',
				false
			);
			echo '<p class="description">' . esc_html__('Sets the suggested type as the own type of those categories; the other rows of the table are saved as they are shown.', 'aeg-ai-entity-graph') . '</p>';
		}
		echo '</form>';
	}

	/**
	 * Label of an other-markup source.
	 *
	 * @param string $source yoast | rankmath | other.
	 *
	 * @return string
	 */
	private static function sourceLabel(string $source): string
	{
		switch ($source) {
			case 'yoast':
				return 'Yoast SEO';
			case 'rankmath':
				return 'Rank Math';
			default:
				return __('theme or another block (assumption)', 'aeg-ai-entity-graph');
		}
	}

	/**
	 * Categories in tree order with their depth.
	 *
	 * @param \WP_Term[] $terms Categories.
	 *
	 * @return array<int, array{0: \WP_Term, 1: int}>
	 */
	private static function tree(array $terms): array
	{
		$children = [];
		$ids      = [];
		foreach ($terms as $term) {
			if ($term instanceof \WP_Term) {
				$ids[(int) $term->term_id] = true;
			}
		}
		foreach ($terms as $term) {
			if (! $term instanceof \WP_Term) {
				continue;
			}
			$parent = isset($ids[(int) $term->parent]) ? (int) $term->parent : 0;
			$children[$parent][] = $term;
		}

		$out  = [];
		$walk = static function (int $parent, int $depth) use (&$walk, &$out, $children): void {
			foreach ($children[$parent] ?? [] as $term) {
				$out[] = [ $term, $depth ];
				if ($depth < 20) {
					$walk((int) $term->term_id, $depth + 1);
				}
			}
		};
		$walk(0, 0);

		return $out;
	}

	/**
	 * Store the submitted table.
	 *
	 * @return void
	 */
	private static function handleSave(): void
	{
		if (! isset($_POST[self::NONCE_FIELD])
			|| ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
			|| ! current_user_can('manage_options')
		) {
			return;
		}

		$posted = isset($_POST['aeg_article_type']) && is_array($_POST['aeg_article_type'])
			? wp_unslash($_POST['aeg_article_type']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- array: keys go through absint() and values through sanitize_text_field() and the ArticleType::TYPES list in the loop below.
			: [];

		$map = [];
		foreach ($posted as $termId => $type) {
			$type = is_string($type) ? sanitize_text_field($type) : '';
			if ((int) $termId > 0 && in_array($type, ArticleType::TYPES, true)) {
				$map[(int) $termId] = $type;
			}
		}

		// alpha28 (item 7 step 2): "Apply the suggestions" — the suggested types win for those categories.
		if (isset($_POST['aeg_apply_suggestions']) && class_exists('\AEG\Support\ExternalArticleType')) {
			foreach (\AEG\Support\ExternalArticleType::byCategory() as $termId => $stats) {
				$candidate = \AEG\Support\ExternalArticleType::suggestion($stats);
				if ('' !== $candidate && $candidate !== ArticleType::forCategory((int) $termId)['type']) {
					$map[(int) $termId] = $candidate;
				}
			}
		}

		ArticleType::saveCategoryTypes($map);

		add_settings_error(
			'aeg_article_types',
			'saved',
			__('Article types saved. The markup of all pages is refreshed the next time they are opened; clear the page cache (WP Fastest Cache etc.) so that visitors see it.', 'aeg-ai-entity-graph'),
			'success'
		);
	}
}
