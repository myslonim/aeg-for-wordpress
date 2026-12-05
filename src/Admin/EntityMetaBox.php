<?php
/**
 * AEG Entity MetaBox for post editor.
 *
 * Displays a summary of AEG analysis: detected entities count,
 * TECH-003 (Meta Description) status, TECH-007 (FAQ) status,
 * TECH-011 (Heading Hierarchy) status, Quality score, and quick
 * links to the full validator report and dictionary.
 *
 * Data is cached in a transient (set during save_post validation)
 * to avoid running full validation on every editor load.
 *
 * @package AEG\Admin
 * @since   1.0.0-alpha19
 */
declare(strict_types=1);

namespace AEG\Admin;

use AEG\Repository\EntityLinkRepository;
use AEG\Repository\EntityRepository;
use AEG\Validator\RuleRunner;
use AEG\Validator\ReportAggregator;
use AEG\Validator\ScoreCalculator;
use AEG\Support\Logger;

final class EntityMetaBox
{
	/** Meta box ID. */
	public const BOX_ID = 'aeg_entity_summary';

	/** Transient TTL (1 hour). */
	private const TRANSIENT_TTL = HOUR_IN_SECONDS;

	/** M10.8.1: field name of the about/mentions selectors. */
	private const CONTEXT_FIELD = 'aeg_entity_context';

	/**
	 * alpha26: hidden field with the role each selector showed when the box
	 * was rendered — saving compares with it and stores only real changes.
	 */
	private const CONTEXT_SHOWN_FIELD = 'aeg_entity_context_shown';

	/** M10.8.1: nonce field name (own name: never `_wpnonce`/`action`). */
	private const CONTEXT_NONCE_FIELD = 'aeg_entity_context_nonce';

	/** M10.8.1: nonce action prefix, bound to the post ID. */
	private const CONTEXT_NONCE_ACTION = 'aeg_entity_context_';

	/**
	 * alpha26: selector value "do not link to this post" — the same value as
	 * EntityLinkRepository::EXCLUDED_CONTEXT, kept local so that a partially
	 * deployed plugin (older repository file) never fails here.
	 */
	private const EXCLUDED_CONTEXT = 'excluded';

	/** Page type selector field (pages, RICH-ARTICLE-DESIGN §3.3.4). */
	private const PAGE_TYPE_FIELD = 'aeg_page_type';

	/** alpha28 (item 7): article type field of a post. */
	private const ARTICLE_TYPE_FIELD = 'aeg_article_type';

	/** Page type nonce field and action prefix (bound to the post ID). */
	private const PAGE_TYPE_NONCE_FIELD  = 'aeg_page_type_nonce';
	private const PAGE_TYPE_NONCE_ACTION = 'aeg_page_type_';

	/**
	 * Page type choices: stored value => label ('' = default WebPage).
	 *
	 * @return array<string, string>
	 */
	private static function pageTypeLabels(): array
	{
		return [
			''               => __('Regular page', 'aeg-ai-entity-graph'),
			'Article'        => __('Article', 'aeg-ai-entity-graph'),
			'AboutPage'      => __('About us, about the company', 'aeg-ai-entity-graph'),
			'ContactPage'    => __('Contacts', 'aeg-ai-entity-graph'),
			'CollectionPage' => __('Section, list', 'aeg-ai-entity-graph'),
		];
	}

	/**
	 * Post types with the AEG box: posts and pages by default; extendable
	 * with the `aeg_metabox_post_types` filter.
	 *
	 * @return string[]
	 */
	private static function postTypes(): array
	{
		$types = apply_filters('aeg_metabox_post_types', [ 'post', 'page' ]);

		return is_array($types) ? array_values(array_filter($types, 'is_string')) : [ 'post', 'page' ];
	}

	/**
	 * M10.8.1: selector labels (translatable; ru_RU in /languages).
	 * alpha26: third choice "do not link to this post" (a wrong find).
	 *
	 * @return array<string, string>
	 */
	private static function contextLabels(): array
	{
		return [
			'about'                => __('about (main topic)', 'aeg-ai-entity-graph'),
			'mentions'             => __('mentions (referenced)', 'aeg-ai-entity-graph'),
			self::EXCLUDED_CONTEXT => __('do not link to this post', 'aeg-ai-entity-graph'),
		];
	}

	/**
	 * Register the meta box.
	 *
	 * M10.8.1: saveEditorialContexts runs at save_post priority 5,
	 * BEFORE Hooks::handlePostSave (priority 10) rebuilds the entity
	 * links, so the new choice is applied within the same save.
	 *
	 * @return void
	 */
	public static function register(): void
	{
		add_action('add_meta_boxes', [self::class, 'addMetaBox']);
		add_action('save_post', [self::class, 'saveEditorialContexts'], 5, 3);
		add_action('save_post', [self::class, 'savePageType'], 5, 3);
		add_action('save_post', [self::class, 'cacheValidationResults'], 20, 3);
	}

	/**
	 * Add meta box to the editor of posts and pages (postTypes()).
	 *
	 * @return void
	 */
	public static function addMetaBox(): void
	{
		foreach (self::postTypes() as $postType) {
			add_meta_box(
				self::BOX_ID,
				__('AEG Entity Summary', 'aeg-ai-entity-graph'),
				[self::class, 'render'],
				$postType,
				'side',
				'high'
			);
		}
	}

	/**
	 * Render the meta box.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public static function render(\WP_Post $post): void
	{
		$postId = $post->ID;
		$data   = self::getCachedData($postId);

		// Page type selector (pages only), shown first: it applies on Update.
		self::renderPageTypeField($post);

		// If no cached data, show placeholder with link to run validation.
		if (null === $data) {
			echo '<p>' . esc_html__('No validation data yet. Save the post to see AEG analysis.', 'aeg-ai-entity-graph') . '</p>';
			echo '<p><a href="' . esc_url(self::getReportUrl($postId)) . '" class="button button-small">' . esc_html__('Run Validator Report', 'aeg-ai-entity-graph') . '</a></p>';
			self::renderContextFields($postId);
			return;
		}

		// Entities count.
		$entityCount = (int) ($data['entity_count'] ?? 0);
		echo '<p><strong>' . esc_html__('Detected Entities:', 'aeg-ai-entity-graph') . '</strong> ' . esc_html((string) $entityCount) . '</p>';

		// TECH-003 status (Meta Description).
		$tech003Status = $data['tech_003'] ?? 'N/A';
		$tech003Class  = $tech003Status === 'PASS' ? 'aeg-status-pass' : ($tech003Status === 'FAIL' ? 'aeg-status-fail' : 'aeg-status-na');
		echo '<p><strong>' . esc_html__('TECH-003 (Meta Description):', 'aeg-ai-entity-graph') . '</strong> <span class="' . esc_attr($tech003Class) . '">' . esc_html($tech003Status) . '</span></p>';

		// TECH-007 status (FAQ).
		$tech007Status = $data['tech_007'] ?? 'N/A';
		$tech007Class  = $tech007Status === 'PASS' ? 'aeg-status-pass' : ($tech007Status === 'FAIL' ? 'aeg-status-fail' : 'aeg-status-na');
		echo '<p><strong>' . esc_html__('TECH-007 (FAQ):', 'aeg-ai-entity-graph') . '</strong> <span class="' . esc_attr($tech007Class) . '">' . esc_html($tech007Status) . '</span></p>';

		// TECH-011 status (Heading Hierarchy).
		$tech011Status = $data['tech_011'] ?? 'N/A';
		$tech011Class  = $tech011Status === 'PASS' ? 'aeg-status-pass' : ($tech011Status === 'FAIL' ? 'aeg-status-fail' : 'aeg-status-na');
		echo '<p><strong>' . esc_html__('TECH-011 (Heading Hierarchy):', 'aeg-ai-entity-graph') . '</strong> <span class="' . esc_attr($tech011Class) . '">' . esc_html($tech011Status) . '</span></p>';

		// Quality score.
		$quality = (int) ($data['quality'] ?? 0);
		$qualityClass = $quality >= 90 ? 'aeg-quality-high' : ($quality >= 80 ? 'aeg-quality-medium' : 'aeg-quality-low');
		echo '<p><strong>' . esc_html__('Quality:', 'aeg-ai-entity-graph') . '</strong> <span class="' . esc_attr($qualityClass) . '">' . esc_html($quality . '/100') . '</span></p>';

		// Quick links.
		echo '<p style="margin-top: 12px;">';
		echo '<a href="' . esc_url(self::getReportUrl($postId)) . '" class="button button-small">' . esc_html__('Full Report', 'aeg-ai-entity-graph') . '</a> ';
		echo '<a href="' . esc_url(admin_url('admin.php?page=aeg-dictionary')) . '" class="button button-small">' . esc_html__('Dictionary', 'aeg-ai-entity-graph') . '</a>';
		echo '</p>';

		// M10.8.1: editorial about/mentions selectors.
		self::renderContextFields($postId);

		// Inline styles.
		echo '<style>
			#aeg_entity_summary .aeg-status-pass { color: #46b450; font-weight: 600; }
			#aeg_entity_summary .aeg-status-fail { color: #dc3232; font-weight: 600; }
			#aeg_entity_summary .aeg-status-na { color: #999; }
			#aeg_entity_summary .aeg-quality-high { color: #46b450; font-weight: 600; }
			#aeg_entity_summary .aeg-quality-medium { color: #f0ad4e; font-weight: 600; }
			#aeg_entity_summary .aeg-quality-low { color: #dc3232; font-weight: 600; }
		</style>';
	}

	/**
	 * Render the page type selector (RICH-ARTICLE-DESIGN §3.3.4).
	 *
	 * Shown only for page post types (ArticleMapper::usesPageTypes()).
	 * Plain field inside the editor form with its own nonce, stored by
	 * savePageType() on Update.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	private static function renderPageTypeField(\WP_Post $post): void
	{
		if (! class_exists('\AEG\Schema\ArticleMapper')) {
			return;
		}

		// alpha28 (item 7): articles get the article type selector instead.
		if (! \AEG\Schema\ArticleMapper::usesPageTypes($post->post_type)) {
			self::renderArticleTypeField($post);
			return;
		}

		$current = (string) get_post_meta($post->ID, \AEG\Schema\ArticleMapper::PAGE_TYPE_META, true);
		if (! array_key_exists($current, self::pageTypeLabels())) {
			$current = '';
		}

		wp_nonce_field(self::PAGE_TYPE_NONCE_ACTION . $post->ID, self::PAGE_TYPE_NONCE_FIELD, false);

		echo '<p style="margin: 0 0 4px 0;"><label for="' . esc_attr(self::PAGE_TYPE_FIELD) . '"><strong>'
			. esc_html__('Page type', 'aeg-ai-entity-graph') . '</strong></label></p>';
		echo '<select id="' . esc_attr(self::PAGE_TYPE_FIELD) . '" name="' . esc_attr(self::PAGE_TYPE_FIELD) . '" style="width: 100%;">';
		foreach (self::pageTypeLabels() as $value => $label) {
			echo '<option value="' . esc_attr($value) . '"' . selected($current, $value, false) . '>'
				. esc_html($label) . '</option>';
		}
		echo '</select>';
		echo '<p class="description" style="margin: 4px 0 12px 0;">'
			. esc_html__('How search engines and AI systems should understand this page. Saved when you click Update.', 'aeg-ai-entity-graph')
			. '</p>';
	}

	/**
	 * Article type selector of a post (alpha28, AEO/GEO item 7): "by
	 * category" (default) or an own type, with the type in use now and why.
	 * Shares the nonce of the page type field; stored by savePageType().
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	private static function renderArticleTypeField(\WP_Post $post): void
	{
		if (! class_exists('\AEG\Support\ArticleType')) {
			return;
		}

		$current = (string) get_post_meta($post->ID, \AEG\Support\ArticleType::POST_META, true);
		if (! in_array($current, \AEG\Support\ArticleType::TYPES, true)) {
			$current = '';
		}

		wp_nonce_field(self::PAGE_TYPE_NONCE_ACTION . $post->ID, self::PAGE_TYPE_NONCE_FIELD, false);

		echo '<p style="margin: 0 0 4px 0;"><label for="' . esc_attr(self::ARTICLE_TYPE_FIELD) . '"><strong>'
			. esc_html__('Article type', 'aeg-ai-entity-graph') . '</strong></label></p>';
		echo '<select id="' . esc_attr(self::ARTICLE_TYPE_FIELD) . '" name="' . esc_attr(self::ARTICLE_TYPE_FIELD) . '" style="width: 100%;">';
		echo '<option value=""' . selected($current, '', false) . '>' . esc_html__('By category (automatic)', 'aeg-ai-entity-graph') . '</option>';
		foreach (\AEG\Support\ArticleType::TYPES as $type) {
			echo '<option value="' . esc_attr($type) . '"' . selected($current, $type, false) . '>'
				. esc_html(\AEG\Support\ArticleType::label($type)) . '</option>';
		}
		echo '</select>';

		$resolved = \AEG\Support\ArticleType::resolve($post);
		echo '<p class="description" style="margin: 4px 0 12px 0;">'
			. esc_html(sprintf(
				/* translators: 1: article type, 2: why. */
				__('Now: %1$s — %2$s.', 'aeg-ai-entity-graph'),
				\AEG\Support\ArticleType::label($resolved['type']),
				self::articleTypeReason($resolved['source'])
			))
			. ' ' . esc_html__('A choice here wins over the categories and applies to this post only. Saved when you click Update.', 'aeg-ai-entity-graph')
			. '</p>';
	}

	/**
	 * Why the article type is what it is (ArticleType::resolve() source).
	 *
	 * @param string $source Source.
	 * @return string
	 */
	private static function articleTypeReason(string $source): string
	{
		switch ($source) {
			case 'post':
				return __('chosen for this post', 'aeg-ai-entity-graph');
			case 'seo_post':
				return __('chosen for this post in the SEO plugin (Yoast SEO: "Schema" tab)', 'aeg-ai-entity-graph');
			case 'primary':
				return __('by the primary category', 'aeg-ai-entity-graph');
			case 'single':
			case 'common':
				return __('by the category', 'aeg-ai-entity-graph');
			case 'ambiguous':
				return __('the categories give different types and there is no primary category: choose the type here or set the primary category', 'aeg-ai-entity-graph');
			default:
				return __('default (AEG → Site Organization → Article types)', 'aeg-ai-entity-graph');
		}
	}

	/**
	 * Store the page type choice on save (RICH-ARTICLE-DESIGN §3.3.4).
	 *
	 * Priority 5, before Hooks::handlePostSave (10): the schema cache is
	 * cleared and rebuilt within the same save with the new type. Runs
	 * only for a real submission of this field (own nonce); '' (default)
	 * removes the stored value.
	 *
	 * @param int      $postId Post ID.
	 * @param \WP_Post $post   Post object.
	 * @param bool     $update Whether this is an update.
	 * @return void
	 */
	public static function savePageType(int $postId, \WP_Post $post, bool $update): void
	{
		if (! isset($_POST[self::PAGE_TYPE_NONCE_FIELD]) || ! is_string($_POST[self::PAGE_TYPE_NONCE_FIELD])) {
			return;
		}

		if (wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
			return;
		}

		$nonce = sanitize_text_field(wp_unslash($_POST[self::PAGE_TYPE_NONCE_FIELD]));
		if (! wp_verify_nonce($nonce, self::PAGE_TYPE_NONCE_ACTION . $postId)) {
			return;
		}

		if (! current_user_can('edit_post', $postId) || ! class_exists('\AEG\Schema\ArticleMapper')) {
			return;
		}

		// alpha28 (item 7): article type of a post ('' = by category).
		if (! \AEG\Schema\ArticleMapper::usesPageTypes($post->post_type)) {
			if (! class_exists('\AEG\Support\ArticleType')) {
				return;
			}
			$type = isset($_POST[self::ARTICLE_TYPE_FIELD]) && is_string($_POST[self::ARTICLE_TYPE_FIELD])
				? sanitize_text_field(wp_unslash($_POST[self::ARTICLE_TYPE_FIELD]))
				: '';
			if (in_array($type, \AEG\Support\ArticleType::TYPES, true)) {
				update_post_meta($postId, \AEG\Support\ArticleType::POST_META, $type);
			} else {
				delete_post_meta($postId, \AEG\Support\ArticleType::POST_META);
			}
			return;
		}

		$value = isset($_POST[self::PAGE_TYPE_FIELD]) && is_string($_POST[self::PAGE_TYPE_FIELD])
			? sanitize_text_field(wp_unslash($_POST[self::PAGE_TYPE_FIELD]))
			: '';

		if ('' === $value || ! array_key_exists($value, self::pageTypeLabels())) {
			delete_post_meta($postId, \AEG\Schema\ArticleMapper::PAGE_TYPE_META);
			return;
		}

		update_post_meta($postId, \AEG\Schema\ArticleMapper::PAGE_TYPE_META, $value);
	}

	/**
	 * Render the editorial about/mentions selectors (M10.8.1).
	 *
	 * Plain fields inside the post editor form: no nested <form>, no
	 * `action` / `_wpnonce` / `_wp_http_referer` fields that would
	 * override the editor's own. They are submitted with the regular
	 * Update / Publish request and stored by saveEditorialContexts().
	 *
	 * Editorial rule: about = main topic of a text container
	 * (Article/NewsArticle or a page), mentions = referenced. Shown in the
	 * box of every post type that has it (posts and pages by default).
	 * Links with other contexts (author, mainEntity, ...) are not offered.
	 *
	 * alpha26: "do not link to this post" (a wrong find) has no link row —
	 * Hooks::persistEntities() skips it — so such entities are listed from
	 * the stored choices, with the choice preselected: the editor can switch
	 * them back, and saving the box never drops the choice silently.
	 *
	 * @param int $postId Post ID.
	 * @return void
	 */
	private static function renderContextFields(int $postId): void
	{
		$linkRepo  = new EntityLinkRepository();
		$links     = $linkRepo->findByPost($postId);
		$editorial = $linkRepo->getEditorialContexts($postId);
		$excluded  = [];

		foreach ($editorial as $entityId => $context) {
			if (self::EXCLUDED_CONTEXT === $context) {
				$excluded[(int) $entityId] = true;
			}
		}

		if ($links === [] && $excluded === []) {
			return;
		}

		$entityRepo = new EntityRepository();
		$rows       = [];

		foreach ($links as $link) {
			$entityId = (int) ($link['entity_id'] ?? 0);
			$context  = (string) ($link['context'] ?? '');

			if (
				$entityId <= 0
				|| isset($rows[$entityId])
				|| self::EXCLUDED_CONTEXT === $context
				|| ! array_key_exists($context, self::contextLabels())
			) {
				continue;
			}

			$entity          = $entityRepo->findById($entityId);
			$rows[$entityId] = [
				'name'    => null !== $entity ? $entity->getName() : '#' . $entityId,
				// A link made before the choice was stored (e.g. moved by a merge) keeps showing the choice.
				'context' => isset($excluded[$entityId]) ? self::EXCLUDED_CONTEXT : $context,
			];
		}

		foreach (array_keys($excluded) as $entityId) {
			if (isset($rows[$entityId])) {
				continue;
			}

			$entity = $entityRepo->findById($entityId);
			if (null === $entity) {
				continue;
			}

			$rows[$entityId] = [
				'name'    => $entity->getName(),
				'context' => self::EXCLUDED_CONTEXT,
			];
		}

		if ($rows === []) {
			return;
		}

		echo '<hr style="margin: 12px 0; border: none; border-top: 1px solid #ddd;">';
		echo '<p style="margin: 0 0 4px 0;"><strong>' . esc_html__('Entity Contexts', 'aeg-ai-entity-graph') . '</strong></p>';
		echo '<p class="description" style="margin: 0 0 8px 0;">'
			. esc_html__('Role of each entity in this article: about = main topic, mentions = referenced, "do not link" = a wrong find, removed from this post only. Saved when you click Update.', 'aeg-ai-entity-graph')
			. '</p>';

		// Own nonce name; referer field disabled so the editor's own stays intact.
		wp_nonce_field(self::CONTEXT_NONCE_ACTION . $postId, self::CONTEXT_NONCE_FIELD, false);

		foreach ($rows as $entityId => $row) {
			$fieldId   = self::CONTEXT_FIELD . '_' . $entityId;
			$editorUrl = admin_url('admin.php?page=aeg-entity&id=' . $entityId);
			$name      = (string) $row['name'];
			$shortName = mb_strlen($name) > 30 ? mb_substr($name, 0, 30) . '…' : $name;

			// alpha26: a role stored by the editor is marked; an automatic one is not.
			$manualMark = isset($editorial[$entityId])
				? ' <span class="description">(' . esc_html__('chosen manually', 'aeg-ai-entity-graph') . ')</span>'
				: '';

			echo '<p style="margin: 0 0 8px 0;">';
			echo '<label for="' . esc_attr($fieldId) . '" style="display: block; margin-bottom: 2px;">'
				. '<a href="' . esc_url($editorUrl) . '" target="_blank" rel="noopener" title="' . esc_attr($name) . '">'
				. esc_html($shortName) . '</a>' . $manualMark . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $manualMark is a fixed span with esc_html__() text.
			echo '<select id="' . esc_attr($fieldId) . '" name="' . esc_attr(self::CONTEXT_FIELD . '[' . $entityId . ']') . '" style="width: 100%;">';
			foreach (self::contextLabels() as $value => $label) {
				echo '<option value="' . esc_attr($value) . '"' . selected($row['context'], $value, false) . '>'
					. esc_html($label) . '</option>';
			}
			echo '</select>';
			echo '<input type="hidden" name="' . esc_attr(self::CONTEXT_SHOWN_FIELD . '[' . $entityId . ']') . '" value="' . esc_attr((string) $row['context']) . '">';
			echo '</p>';
		}
	}

	/**
	 * Store the editorial about/mentions choices on post save (M10.8.1).
	 *
	 * Hooked at save_post priority 5 (before Hooks::handlePostSave at 10,
	 * which rebuilds the links and fires aeg_post_entities_updated — the
	 * graph and schema caches are refreshed by that event).
	 *
	 * Runs only for a real editor submission of this meta box: requests
	 * without our nonce (REST save, Quick Edit, cron, imports) keep the
	 * stored choices untouched.
	 *
	 * @param int      $postId Post ID.
	 * @param \WP_Post $post   Post object.
	 * @param bool     $update Whether this is an update.
	 * @return void
	 */
	public static function saveEditorialContexts(int $postId, \WP_Post $post, bool $update): void
	{
		if (! isset($_POST[self::CONTEXT_NONCE_FIELD]) || ! is_string($_POST[self::CONTEXT_NONCE_FIELD])) {
			return;
		}

		if (wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
			return;
		}

		$nonce = sanitize_text_field(wp_unslash($_POST[self::CONTEXT_NONCE_FIELD]));
		if (! wp_verify_nonce($nonce, self::CONTEXT_NONCE_ACTION . $postId)) {
			return;
		}

		if (! current_user_can('edit_post', $postId)) {
			return;
		}

		$raw = isset($_POST[self::CONTEXT_FIELD]) && is_array($_POST[self::CONTEXT_FIELD])
			? wp_unslash($_POST[self::CONTEXT_FIELD]) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- array: keys are cast to int and values go through sanitize_key() in the loop below.
			: [];

		$shown = isset($_POST[self::CONTEXT_SHOWN_FIELD]) && is_array($_POST[self::CONTEXT_SHOWN_FIELD])
			? wp_unslash($_POST[self::CONTEXT_SHOWN_FIELD]) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- array: values go through sanitize_key() in the loop below.
			: [];

		$linkRepo = new EntityLinkRepository();
		$stored   = $linkRepo->getEditorialContexts($postId);

		/*
		 * alpha26: only real choices are stored. Until alpha25 every role the
		 * box showed was saved as the editor's choice on each Update, so an
		 * automatic role froze (a person from the title stayed "mentions"
		 * instead of the automatic "about"). Now:
		 * - a role the editor stored before: the selector value is stored
		 *   (unchanged — the same choice; changed — the new one; this also
		 *   holds after a save without reloading the block editor, whose
		 *   meta boxes keep the HTML of the first render);
		 * - an automatic role: stored only when the selector differs from
		 *   the role it showed; otherwise it stays automatic;
		 * - no "shown" value (a box rendered by an older version): stored,
		 *   as before.
		 */
		$contexts = [];
		foreach ($raw as $entityId => $context) {
			if (! is_string($context)) {
				continue;
			}

			$entityId = (int) $entityId;
			$context  = sanitize_key($context);
			$was      = isset($shown[$entityId]) && is_string($shown[$entityId]) ? sanitize_key($shown[$entityId]) : null;

			if (! isset($stored[$entityId]) && null !== $was && $was === $context) {
				continue;
			}

			$contexts[$entityId] = $context;
		}

		$linkRepo->saveEditorialContexts($postId, $contexts);
	}

	/**
	 * Cache validation results after save_post.
	 *
	 * Hooked at priority 20 (after AEG validation at priority 10).
	 *
	 * @param int      $postId Post ID.
	 * @param \WP_Post $post   Post object.
	 * @param bool     $update Whether this is an update.
	 * @return void
	 */
	public static function cacheValidationResults(int $postId, \WP_Post $post, bool $update): void
	{
		// Skip revisions and autosaves.
		if (wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
			return;
		}

		// Skip non-published posts.
		if ($post->post_status !== 'publish') {
			return;
		}

		/*
		 * alpha26: only post types with the AEG block (posts and pages by
		 * default). Saving a menu used to validate — and fetch over HTTP —
		 * every menu item (nav_menu_item), whose box is never shown.
		 */
		if (! in_array($post->post_type, self::postTypes(), true)) {
			return;
		}

		try {
			// Get entity count.
			$linkRepo    = new EntityLinkRepository();
			$links       = $linkRepo->findByPost($postId);
			$entityCount = count($links);

			// Run lightweight validation.
			$ruleRunner = new RuleRunner();
			$results    = $ruleRunner->runForPost($postId);

			// Find TECH-003, TECH-007, and TECH-011 in results.
			$tech003Status = 'N/A';
			$tech007Status = 'N/A';
			$tech011Status = 'N/A';
			foreach ($results as $result) {
				$ruleId     = $result['rule_id'] ?? '';
				$ruleResult = $result['result'] ?? 'UNKNOWN';

				if ($ruleId === 'AEG-TECH-003') {
					if ($ruleResult === 'FAIL' || ($result['severity'] ?? '') === 'WARNING') {
						$tech003Status = 'FAIL';
					} elseif ($ruleResult === 'PASS') {
						$tech003Status = 'PASS';
					} else {
						$tech003Status = 'N/A';
					}
				}

				if ($ruleId === 'AEG-TECH-007') {
					if ($ruleResult === 'FAIL' || ($result['severity'] ?? '') === 'WARNING') {
						$tech007Status = 'FAIL';
					} elseif ($ruleResult === 'PASS') {
						$tech007Status = 'PASS';
					} else {
						$tech007Status = 'N/A';
					}
				}

				if ($ruleId === 'AEG-TECH-011') {
					if ($ruleResult === 'FAIL' || ($result['severity'] ?? '') === 'WARNING') {
						$tech011Status = 'FAIL';
					} elseif ($ruleResult === 'PASS') {
						$tech011Status = 'PASS';
					} else {
						$tech011Status = 'N/A';
					}
				}
			}

			// Calculate quality score.
			$report  = ReportAggregator::forPost($postId);
			$score   = ScoreCalculator::forReport($report);
			$quality = $score->overall ?? 0;

			// Cache in transient.
			$transientKey = 'aeg_metabox_' . $postId;
			set_transient($transientKey, [
				'entity_count' => $entityCount,
				'tech_003'     => $tech003Status,
				'tech_007'     => $tech007Status,
				'tech_011'     => $tech011Status,
				'quality'      => $quality,
				'cached_at'    => time(),
			], self::TRANSIENT_TTL);

			Logger::debug('AEG MetaBox data cached', [
				'post_id'      => $postId,
				'entity_count' => $entityCount,
				'tech_003'     => $tech003Status,
				'tech_007'     => $tech007Status,
				'tech_011'     => $tech011Status,
				'quality'      => $quality,
			]);
		} catch (\Throwable $e) {
			Logger::error('AEG MetaBox cache failed', [
				'post_id' => $postId,
				'error'   => $e->getMessage(),
			]);
		}
	}

	/**
	 * Get cached validation data.
	 *
	 * @param int $postId Post ID.
	 * @return array<string, mixed>|null
	 */
	private static function getCachedData(int $postId): ?array
	{
		$transientKey = 'aeg_metabox_' . $postId;
		$data         = get_transient($transientKey);
		return is_array($data) ? $data : null;
	}

	/**
	 * Get validator report URL for a post.
	 *
	 * The report page renders a per-post report only with a valid
	 * `aeg_validator_report` nonce, so the link is built by
	 * ValidatorReportPage::reportUrl() (a bare URL opened an empty page).
	 *
	 * @param int $postId Post ID.
	 * @return string
	 */
	private static function getReportUrl(int $postId): string
	{
		return ValidatorReportPage::reportUrl($postId);
	}
}