<?php
/**
 * M10.6: Dictionary admin page.
 *
 * CRUD interface for wp_aeg_dictionary.
 *
 * Entry properties are edited through plain, type-specific fields
 * (no JSON for editors):
 *   Person        job_title
 *   Organization  org_kind (list of types → URL, or own link), logo_url
 *   Place         place_kind, iso_alpha2, latitude, longitude
 * Any other key lives in the collapsed "Additional properties (for
 * developers)" JSON field. Storage is unchanged: everything is saved
 * into the entry's `properties` JSON, so existing entries open in the
 * new fields as they are. On a validation error nothing is saved and
 * the submitted values stay in the form.
 *
 * @package AEG\Admin
 * @since   1.0.0-alpha17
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

use AEG\Repository\DictionaryRepository;

final class DictionaryPage
{
    public const PAGE_SLUG = 'aeg-dictionary';

    /** Entity types (tabs). alpha28: Thing — objects and models (tab "Things"). */
    private const TYPES = ['Place', 'Organization', 'Person', 'Thing', 'DefinedTerm'];

    /** Property keys edited by the plain fields, per entity type. */
    private const MANAGED_KEYS = [
        'Person'       => ['job_title', 'page_url', 'schema_extra'],
        'Organization' => ['org_kind', 'logo_url', 'page_url', 'schema_extra'],
        'Place'        => ['place_kind', 'iso_alpha2', 'latitude', 'longitude', 'page_url', 'schema_extra'],
        'Thing'        => ['thing_type', 'thing_kind', 'page_url', 'schema_extra'],
        'DefinedTerm'  => ['term_exact', 'page_url', 'schema_extra'], // alpha28: tab "Terms"
    ];

    /** Number of posts suggested for "page about this entity" (alpha27). */
    private const PAGE_URL_SUGGESTIONS = 5;

    /** Select value for "own link" organization type. */
    private const ORG_KIND_OTHER = 'other';

    /** Nonce action of the entity scan start / cancel form. */
    private const NONCE_SCAN = 'aeg_entity_scan';

    /** Nonce action of an entity scan step (admin-ajax aeg_entity_scan_step). */
    private const NONCE_SCAN_STEP = 'aeg_entity_scan_step';

    private DictionaryRepository $repository;

    /**
     * Submitted values to show again after a validation error.
     *
     * @var array<string, string>|null
     */
    private ?array $formState = null;

    public function __construct()
    {
        $this->repository = new DictionaryRepository();
    }

    /**
     * Render the dictionary page.
     *
     * @return void
     */
    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'aeg-ai-entity-graph'));
        }

        $page = new self();
        $page->handleActions();
        $page->renderView();
    }

    /**
     * Start / cancel of "Find entities in all posts" (admin_init, PRG:
     * redirect before any output; alpha24).
     *
     * @return void
     */
    public static function handleScanPostback(): void
    {
        if (! isset($_SERVER['REQUEST_METHOD']) || 'POST' !== $_SERVER['REQUEST_METHOD']) {
            return;
        }
        $start  = isset($_POST['aeg_scan_start']);
        $cancel = isset($_POST['aeg_scan_cancel']);
        if (! $start && ! $cancel) {
            return;
        }
        if (! current_user_can('manage_options') || ! class_exists('\AEG\Entity\BulkEntityScan')) {
            return;
        }
        check_admin_referer(self::NONCE_SCAN);

        if ($cancel) {
            \AEG\Entity\BulkEntityScan::cancel();
            $state = 'cancelled';
        } else {
            \AEG\Entity\BulkEntityScan::start();
            $state = 'running';
        }

        wp_safe_redirect(add_query_arg([ 'page' => self::PAGE_SLUG, 'scan' => $state ], admin_url('admin.php')));
        exit;
    }

    /**
     * One step of the entity scan (admin-ajax action aeg_entity_scan_step).
     *
     * @return void
     */
    public static function ajaxScanStep(): void
    {
        if (! current_user_can('manage_options') || ! class_exists('\AEG\Entity\BulkEntityScan')) {
            wp_send_json_error([ 'message' => 'forbidden' ], 403);
        }
        check_ajax_referer(self::NONCE_SCAN_STEP, 'nonce');

        wp_send_json_success(\AEG\Entity\BulkEntityScan::step());
    }

    /**
     * "Entities in all posts": apply the dictionary to every published post
     * and page in short steps (BulkEntityScan), with progress, pause and
     * cancel.
     *
     * @return void
     */
    private static function renderEntityScan(): void
    {
        if (! class_exists('\AEG\Entity\BulkEntityScan')) {
            return;
        }

        $scanState = isset($_GET['scan']) ? sanitize_key(wp_unslash($_GET['scan'])) : '';
        $progress  = \AEG\Entity\BulkEntityScan::currentProgress();
        $report    = \AEG\Entity\BulkEntityScan::lastReport();

        echo '<div class="card" style="max-width: none; margin: 12px 0 16px;">';
        echo '<h2 class="title">' . esc_html__('Entities in all posts', 'aeg-ai-entity-graph') . '</h2>';

        if ('done' === $scanState && null === $progress && null !== $report) {
            echo '<div class="notice notice-success inline"><p>' . esc_html(sprintf(
                /* translators: 1: posts processed, 2: posts with entities, 3: entity links. */
                __('Search finished: posts: %1$d, with entities: %2$d, links: %3$d. Clear the page cache (WP Fastest Cache and the like) so that visitors see the new markup.', 'aeg-ai-entity-graph'),
                (int) $report['posts_scanned'],
                (int) $report['posts_with_entities'],
                (int) $report['links']
            )) . '</p></div>';
        } elseif ('cancelled' === $scanState && null === $progress) {
            echo '<div class="notice notice-info inline"><p>' . esc_html__('The search was cancelled. Entities found so far are kept.', 'aeg-ai-entity-graph') . '</p></div>';
        }

        if (null === $progress) {
            echo '<p>' . esc_html__('AEG finds entities when a post is saved. To apply the dictionary to all published posts and pages without opening each one, run the search: the markup of every post is rebuilt. The main topic / mention choices are kept.', 'aeg-ai-entity-graph') . '</p>';
            if (null !== $report) {
                echo '<p class="description">' . esc_html(sprintf(
                    /* translators: 1: date and time, 2: posts processed, 3: posts with entities, 4: entity links. */
                    __('Last search: %1$s — posts: %2$d, with entities: %3$d, links: %4$d.', 'aeg-ai-entity-graph'),
                    wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $report['finished_at']),
                    (int) $report['posts_scanned'],
                    (int) $report['posts_with_entities'],
                    (int) $report['links']
                )) . '</p>';
            }
            echo '<form method="post" style="margin: 0 0 8px;">';
            wp_nonce_field(self::NONCE_SCAN);
            echo '<button type="submit" class="button button-secondary" name="aeg_scan_start" value="1">' . esc_html__('Find entities in all posts', 'aeg-ai-entity-graph') . '</button>';
            echo '</form>';
            echo '</div>';
            return;
        }

        $autostart = 'running' === $scanState;
        $texts     = [
            'count'   => /* translators: 1: posts processed, 2: posts in total */ __('Processed: %1$d of %2$d posts', 'aeg-ai-entity-graph'),
            'running' => __('The search runs in portions while this page is open. If you close the page, it stops and continues from the same post next time.', 'aeg-ai-entity-graph'),
            'paused'  => __('Paused. Press Continue to go on from the same post.', 'aeg-ai-entity-graph'),
            'busy'    => __('Another tab is running this search; waiting…', 'aeg-ai-entity-graph'),
            'retry'   => __('Connection problem; trying again in a few seconds…', 'aeg-ai-entity-graph'),
            'failed'  => __('The search stopped after several failed attempts. Press Continue to try again.', 'aeg-ai-entity-graph'),
            'done'    => __('Done. Loading the result…', 'aeg-ai-entity-graph'),
        ];

        echo '<div id="aeg-scan-progress"'
            . ' data-nonce="' . esc_attr(wp_create_nonce(self::NONCE_SCAN_STEP)) . '"'
            . ' data-ajax="' . esc_url(admin_url('admin-ajax.php')) . '"'
            . ' data-done="' . esc_url(add_query_arg([ 'page' => self::PAGE_SLUG, 'scan' => 'done' ], admin_url('admin.php'))) . '"'
            . ' data-autostart="' . ($autostart ? '1' : '0') . '"'
            . ' data-texts="' . esc_attr((string) wp_json_encode($texts)) . '">';
        echo '<p><strong id="aeg-scan-count">' . esc_html(sprintf($texts['count'], (int) $progress['scanned'], (int) $progress['total'])) . '</strong></p>';
        echo '<progress id="aeg-scan-bar" max="' . esc_attr((string) max(1, (int) $progress['total'])) . '" value="' . (int) $progress['scanned'] . '" style="width: 100%; height: 18px;"></progress>';
        echo '<p id="aeg-scan-status">' . esc_html($autostart ? $texts['running'] : $texts['paused']) . '</p>';
        echo '<p>'
            . '<button type="button" class="button" id="aeg-scan-pause"' . ($autostart ? '' : ' style="display: none;"') . '>' . esc_html__('Pause', 'aeg-ai-entity-graph') . '</button> '
            . '<button type="button" class="button button-primary" id="aeg-scan-resume"' . ($autostart ? ' style="display: none;"' : '') . '>' . esc_html__('Continue', 'aeg-ai-entity-graph') . '</button>'
            . '</p>';
        echo '<form method="post" style="margin: 0 0 8px;">';
        wp_nonce_field(self::NONCE_SCAN);
        echo '<button type="submit" class="button-link button-link-delete" name="aeg_scan_cancel" value="1">' . esc_html__('Cancel the search', 'aeg-ai-entity-graph') . '</button>';
        echo '</form>';
        echo '</div>';
        ?>
<script>
(function () {
	var box = document.getElementById('aeg-scan-progress');
	if (!box || !window.fetch) { return; }
	var texts = JSON.parse(box.getAttribute('data-texts'));
	var count = document.getElementById('aeg-scan-count');
	var bar = document.getElementById('aeg-scan-bar');
	var statusLine = document.getElementById('aeg-scan-status');
	var pauseBtn = document.getElementById('aeg-scan-pause');
	var resumeBtn = document.getElementById('aeg-scan-resume');
	var running = false, failures = 0, timer = null;

	function show(scanned, total) {
		count.textContent = texts.count.replace('%1$d', scanned).replace('%2$d', total);
		bar.max = Math.max(1, total);
		bar.value = scanned;
	}
	function setRunning(on, message) {
		running = on;
		pauseBtn.style.display = on ? '' : 'none';
		resumeBtn.style.display = on ? 'none' : '';
		statusLine.textContent = message;
		if (!on && timer) { clearTimeout(timer); timer = null; }
	}
	function later(ms) { timer = setTimeout(step, ms); }
	function step() {
		timer = null;
		if (!running) { return; }
		var body = new FormData();
		body.append('action', 'aeg_entity_scan_step');
		body.append('nonce', box.getAttribute('data-nonce'));
		fetch(box.getAttribute('data-ajax'), { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) { return response.json(); })
			.then(function (result) {
				if (!result || !result.success || !result.data) { throw new Error('bad response'); }
				var data = result.data;
				failures = 0;
				show(data.scanned, data.total);
				if (data.status === 'done' || data.status === 'none') {
					setRunning(false, texts.done);
					resumeBtn.style.display = 'none';
					window.location.href = box.getAttribute('data-done');
					return;
				}
				if (!running) { return; }
				if (data.status === 'busy') { statusLine.textContent = texts.busy; later(5000); return; }
				statusLine.textContent = texts.running;
				later(300);
			})
			.catch(function () {
				if (!running) { return; }
				failures++;
				if (failures >= 5) { setRunning(false, texts.failed); return; }
				statusLine.textContent = texts.retry;
				later(10000);
			});
	}

	pauseBtn.addEventListener('click', function () { setRunning(false, texts.paused); });
	resumeBtn.addEventListener('click', function () { failures = 0; setRunning(true, texts.running); step(); });

	if (box.getAttribute('data-autostart') === '1') { setRunning(true, texts.running); step(); }
})();
</script>
        <?php
        echo '</div>';
    }

    /**
     * Handle POST actions (save, delete).
     *
     * @return void
     */
    private function handleActions(): void
    {
        $nonce = isset($_POST['aeg_dictionary_nonce']) && is_string($_POST['aeg_dictionary_nonce']) ? sanitize_text_field(wp_unslash($_POST['aeg_dictionary_nonce'])) : '';
        if ('' === $nonce || !wp_verify_nonce($nonce, 'aeg_dictionary_action')) {
            return;
        }

        $action = isset($_POST['action']) && is_string($_POST['action']) ? sanitize_text_field(wp_unslash($_POST['action'])) : '';

        if ($action === 'save') {
            $this->saveEntry();
        } elseif ($action === 'delete' && isset($_POST['id']) && is_scalar($_POST['id'])) {
            $this->deleteEntry(absint(wp_unslash($_POST['id'])));
        } elseif ($action === 'import_persons' && class_exists('\AEG\Admin\DictionaryImport')) {
            // alpha24: People from post titles (guarded for partial deploys).
            foreach (DictionaryImport::handle($this->repository) as $index => $message) {
                add_settings_error('aeg_dictionary', 'import_' . $index, $message[1], $message[0]);
            }
        }
    }

    /**
     * Save dictionary entry (create or update).
     *
     * @return void
     */
    private function saveEntry(): void
    {
        /*
         * WordPress adds slashes to $_POST ("magic quotes"): without
         * wp_unslash() JSON never decodes ({\"key\": …}) and quotes in
         * text fields are stored as \".
         */
        $post = wp_unslash($_POST); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- saveEntry() runs only from handleActions() after wp_verify_nonce(); each field is sanitized below.

        $entityType = sanitize_text_field($post['entity_type'] ?? '');
        if (!in_array($entityType, self::TYPES, true)) {
            $entityType = 'Place';
        }

        $errors     = [];
        $properties = self::buildProperties($entityType, $post, $errors);

        if ($errors !== []) {
            foreach ($errors as $index => $message) {
                add_settings_error('aeg_dictionary', 'invalid_' . $index, $message, 'error');
            }
            add_settings_error(
                'aeg_dictionary',
                'not_saved',
                __('The entry was not saved. Fix the fields above and save again — what you entered is kept in the form.', 'aeg-ai-entity-graph'),
                'error'
            );
            $this->formState = self::stateFromPost($post);
            return;
        }

        $entry = [
            'id'          => isset($post['id']) ? (int) $post['id'] : 0,
            'entity_type' => $entityType,
            'canonical'   => sanitize_text_field($post['canonical'] ?? ''),
            'variants'    => self::splitListInput($post['variants'] ?? []),
            'description' => sanitize_textarea_field($post['description'] ?? ''),
            'same_as'     => self::splitListInput($post['same_as'] ?? [], 'url'),
            'properties'  => $properties,
            'status'      => sanitize_text_field($post['status'] ?? 'active'),
        ];

        /*
         * alpha26: the main name before the edit — a changed name is
         * followed in the entity storage (DictionaryRename), so no second
         * entity appears and nothing attached to the old one is lost.
         */
        $before = ($entry['id'] > 0 && method_exists($this->repository, 'findById'))
            ? $this->repository->findById((int) $entry['id'])
            : null;

        /*
         * 1.0.0-beta4 (RC-1, defect Д2): the former main name becomes a
         * spelling variant. Detection looks for the main name and the
         * variants only, so after a rename ("Тестовый термин" →
         * "Тестовый термин RC") older posts that use the former name lost
         * the entity at their next save or bulk search. Not added when the
         * names differ only in letter case or е / ё, or when the variant
         * is already there, or when the former name holds a comma or a
         * semicolon (the variants field splits on them); the editor may
         * delete it (a corrected typo).
         */
        $keptName = '';
        if (is_array($before) && (string) ($before['entity_type'] ?? '') === $entityType) {
            $formerName = trim((string) ($before['canonical'] ?? ''));
            $formerKey  = self::nameKey($formerName);
            if ('' !== $formerKey && $formerKey !== self::nameKey($entry['canonical']) && 1 !== preg_match('/[,;]/', $formerName)) {
                $variantKeys = array_map([ self::class, 'nameKey' ], array_map('strval', (array) $entry['variants']));
                if (! in_array($formerKey, $variantKeys, true)) {
                    $entry['variants']   = array_values((array) $entry['variants']);
                    $entry['variants'][] = $formerName;
                    $keptName            = $formerName;
                }
            }
        }

        $id = $this->repository->save($entry);

        if ($id > 0) {
            add_settings_error('aeg_dictionary', 'saved', __('Dictionary entry saved.', 'aeg-ai-entity-graph'), 'success');

            if (
                is_array($before)
                && (string) ($before['entity_type'] ?? '') === $entityType
                && class_exists('\AEG\Entity\DictionaryRename')
            ) {
                $notice = \AEG\Entity\DictionaryRename::apply(
                    $entityType,
                    (string) ($before['canonical'] ?? ''),
                    (string) $entry['canonical']
                );

                if (null !== $notice) {
                    add_settings_error('aeg_dictionary', 'renamed', $notice[1], $notice[0]);
                }
            }

            if ('' !== $keptName) {
                add_settings_error(
                    'aeg_dictionary',
                    'former_name_kept',
                    sprintf(
                        /* translators: %s: former main name of the entry. */
                        __('The former name "%s" is added to the spelling variants, so posts that use it keep the entity. Delete this variant if the former name was a typo.', 'aeg-ai-entity-graph'),
                        $keptName
                    ),
                    'info'
                );
            }

            /*
             * alpha27 (variant Г): the page about the entity reaches the
             * markup at once, not only after the posts are updated. A
             * deprecated entry is not used by detection: no page then.
             */
            if (method_exists('\AEG\Repository\EntityRepository', 'syncDictionaryFields')) {
                // alpha28: the additional markup reaches the markup at once too.
                $deprecated = 'deprecated' === $entry['status'];
                $pageUrl    = $deprecated ? '' : (string) ($properties['page_url'] ?? '');
                $extra      = $deprecated || ! is_array($properties['schema_extra'] ?? null) ? [] : $properties['schema_extra'];

                $changed = (new \AEG\Repository\EntityRepository())->syncDictionaryFields(
                    $entityType,
                    (string) $entry['canonical'],
                    [
                        'page_url'     => $pageUrl,
                        'schema_extra' => $extra,
                    ]
                );

                if (in_array('page_url', $changed, true)) {
                    add_settings_error(
                        'aeg_dictionary',
                        'page_url_synced',
                        '' !== $pageUrl
                            ? __('The page about this entity is in the markup of every post with this entity.', 'aeg-ai-entity-graph')
                            : __('The page about this entity is removed from the markup of every post with this entity.', 'aeg-ai-entity-graph'),
                        'success'
                    );
                }
                if (in_array('schema_extra', $changed, true)) {
                    add_settings_error(
                        'aeg_dictionary',
                        'schema_extra_synced',
                        [] !== $extra
                            ? __('The additional markup is updated in every post where this entity is the main topic.', 'aeg-ai-entity-graph')
                            : __('The additional markup is removed from every post with this entity.', 'aeg-ai-entity-graph'),
                        'success'
                    );
                }
            } elseif (method_exists('\AEG\Repository\EntityRepository', 'syncPageUrl')) {
                $pageUrl = 'deprecated' === $entry['status']
                    ? ''
                    : (string) ($properties['page_url'] ?? '');

                if ((new \AEG\Repository\EntityRepository())->syncPageUrl($entityType, (string) $entry['canonical'], $pageUrl)) {
                    add_settings_error(
                        'aeg_dictionary',
                        'page_url_synced',
                        '' !== $pageUrl
                            ? __('The page about this entity is in the markup of every post with this entity.', 'aeg-ai-entity-graph')
                            : __('The page about this entity is removed from the markup of every post with this entity.', 'aeg-ai-entity-graph'),
                        'success'
                    );
                }
            }
        } else {
            add_settings_error('aeg_dictionary', 'save_failed', __('Failed to save dictionary entry.', 'aeg-ai-entity-graph'), 'error');
            $this->formState = self::stateFromPost($post);
        }
    }

    /**
     * Delete dictionary entry.
     *
     * @param int $id Entry ID.
     *
     * @return void
     */
    private function deleteEntry(int $id): void
    {
        // alpha27: a deleted entry takes its page about the entity with it.
        $before = method_exists($this->repository, 'findById') ? $this->repository->findById($id) : null;

        if ($this->repository->delete($id)) {
            add_settings_error('aeg_dictionary', 'deleted', __('Dictionary entry deleted.', 'aeg-ai-entity-graph'), 'success');

            if (is_array($before) && method_exists('\AEG\Repository\EntityRepository', 'syncDictionaryFields')) {
                // alpha28: and its additional markup.
                (new \AEG\Repository\EntityRepository())->syncDictionaryFields(
                    (string) ($before['entity_type'] ?? ''),
                    (string) ($before['canonical'] ?? ''),
                    [
                        'page_url'     => '',
                        'schema_extra' => [],
                    ]
                );
            } elseif (
                is_array($before)
                && '' !== (string) (($before['properties'] ?? [])['page_url'] ?? '')
                && method_exists('\AEG\Repository\EntityRepository', 'syncPageUrl')
            ) {
                (new \AEG\Repository\EntityRepository())->syncPageUrl(
                    (string) ($before['entity_type'] ?? ''),
                    (string) ($before['canonical'] ?? ''),
                    ''
                );
            }
        } else {
            add_settings_error('aeg_dictionary', 'delete_failed', __('Failed to delete dictionary entry.', 'aeg-ai-entity-graph'), 'error');
        }
    }

    /**
     * Build the entry properties from the plain fields and the
     * developer JSON; plain fields win over the same JSON keys.
     *
     * @param string               $entityType Entity type.
     * @param array<string, mixed> $post       Unslashed POST data.
     * @param string[]             $errors     Collected error messages.
     *
     * @return array<string, mixed>
     */
    private static function buildProperties(string $entityType, array $post, array &$errors): array
    {
        $properties = [];

        // Developer JSON: must be a JSON object; otherwise nothing is saved.
        $rawJson = trim((string) ($post['properties_extra'] ?? ''));
        if ($rawJson !== '') {
            $decoded = json_decode($rawJson, true);
            if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                $reason = json_last_error() !== JSON_ERROR_NONE
                    ? json_last_error_msg()
                    : __('an object in curly braces {…} is expected', 'aeg-ai-entity-graph');
                $errors[] = sprintf(
                    /* translators: %s: technical reason from the JSON parser. */
                    __('Additional properties: the JSON is not valid (%s). Check the quotes and braces.', 'aeg-ai-entity-graph'),
                    $reason
                );
            } else {
                $properties = $decoded;
            }
        }

        foreach (self::MANAGED_KEYS[$entityType] ?? [] as $key) {
            unset($properties[$key]);
        }

        // alpha27 (variant Г): page of this site about the entity → Schema url.
        $rawPageUrl = trim((string) ($post['page_url'] ?? ''));
        if ($rawPageUrl !== '') {
            $pageUrl = self::validUrl($rawPageUrl);
            if (null === $pageUrl || ! self::isOwnSiteUrl($pageUrl)) {
                $errors[] = __('Page about this entity: enter the address of a page of this site (https://…).', 'aeg-ai-entity-graph');
            } else {
                $properties['page_url'] = $pageUrl;
            }
        }

        // alpha28 (AEO/GEO item 4 step 2): additional markup — Schema.org properties of the type.
        if (class_exists('\AEG\Support\SchemaExtra')) {
            $schemaType = \AEG\Support\SchemaExtra::schemaType($entityType, [
                'place_kind' => (string) ($post['place_kind'] ?? ''),
                'thing_type' => (string) ($post['thing_type'] ?? ''),
            ]);
            $extra = \AEG\Support\SchemaExtra::parse((string) ($post['schema_extra'] ?? ''), $schemaType, $errors);
            if ($extra !== []) {
                $properties['schema_extra'] = $extra;
            }
        }

        switch ($entityType) {
            case 'Person':
                $jobTitle = sanitize_text_field($post['job_title'] ?? '');
                if ($jobTitle !== '') {
                    $properties['job_title'] = $jobTitle;
                }
                break;

            case 'Organization':
                $orgKind = (string) ($post['org_kind'] ?? '');
                if ($orgKind === self::ORG_KIND_OTHER) {
                    $ownLink = self::validUrl($post['org_kind_other'] ?? '');
                    if (null === $ownLink) {
                        $errors[] = __('Organization type: enter a valid link (https://…) or choose a type from the list.', 'aeg-ai-entity-graph');
                    } else {
                        $properties['org_kind'] = $ownLink;
                    }
                } elseif ($orgKind !== '' && array_key_exists($orgKind, self::orgKindOptions())) {
                    $properties['org_kind'] = $orgKind;
                }

                $rawLogo = trim((string) ($post['logo_url'] ?? ''));
                if ($rawLogo !== '') {
                    $logo = self::validUrl($rawLogo);
                    if (null === $logo) {
                        $errors[] = __('Logo: enter a valid image link (https://…).', 'aeg-ai-entity-graph');
                    } else {
                        $properties['logo_url'] = $logo;
                    }
                }
                break;

            case 'Place':
                $placeKind = (string) ($post['place_kind'] ?? '');
                if (array_key_exists($placeKind, self::placeKindOptions()) && $placeKind !== '') {
                    $properties['place_kind'] = $placeKind;
                }

                $iso = strtoupper(trim((string) ($post['iso_alpha2'] ?? '')));
                if ($iso !== '') {
                    if (preg_match('/^[A-Z]{2}$/', $iso)) {
                        $properties['iso_alpha2'] = $iso;
                    } else {
                        $errors[] = __('Country: enter a two-letter code, for example BY.', 'aeg-ai-entity-graph');
                    }
                }

                foreach (['latitude' => 90.0, 'longitude' => 180.0] as $key => $limit) {
                    // A decimal comma is accepted (53,9045).
                    $rawNumber = str_replace(',', '.', trim((string) ($post[$key] ?? '')));
                    if ($rawNumber === '') {
                        continue;
                    }
                    if (!is_numeric($rawNumber) || abs((float) $rawNumber) > $limit) {
                        $errors[] = 'latitude' === $key
                            ? __('Latitude: a number from -90 to 90, for example 53.9045.', 'aeg-ai-entity-graph')
                            : __('Longitude: a number from -180 to 180, for example 27.5615.', 'aeg-ai-entity-graph');
                    } else {
                        $properties[$key] = (float) $rawNumber;
                    }
                }
                break;

            case 'Thing':
                // alpha28: Schema.org type from the closed list (SCHEMA-ENGINE-DESIGN §5.4.1).
                $thingType = (string) ($post['thing_type'] ?? '');
                if (array_key_exists($thingType, self::thingTypeOptions())) {
                    $properties['thing_type'] = $thingType;
                }

                // Kind of object: a Wikidata class from the list or an own link.
                $thingKind = (string) ($post['thing_kind'] ?? '');
                if ($thingKind === self::ORG_KIND_OTHER) {
                    $ownLink = self::validUrl($post['thing_kind_other'] ?? '');
                    if (null === $ownLink) {
                        $errors[] = __('Kind of object: enter a valid link (https://…) or choose a kind from the list.', 'aeg-ai-entity-graph');
                    } else {
                        $properties['thing_kind'] = $ownLink;
                    }
                } elseif ($thingKind !== '' && array_key_exists($thingKind, self::thingKindOptions())) {
                    $properties['thing_kind'] = $thingKind;
                }
                break;

            case 'DefinedTerm':
                // alpha28: "exact spelling only" — no case forms, letter case kept.
                if (! empty($post['term_exact'])) {
                    $properties['term_exact'] = '1';
                }
                break;
        }

        return $properties;
    }

    /**
     * An http(s) URL with a host, or null.
     *
     * @param mixed $value Raw value.
     *
     * @return string|null
     */
    private static function validUrl(mixed $value): ?string
    {
        $url = esc_url_raw(trim((string) $value), ['http', 'https']);
        if ($url === '') {
            return null;
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }
        return $url;
    }

    /**
     * Field "Page about this entity" (alpha27, variant Г) with suggestions:
     * published posts where the entity of this entry is the only main topic
     * (about). A suggestion only fills the field; it is saved by the editor.
     *
     * @param string                $entityType Entity type.
     * @param array<string, string> $values     Form values.
     * @param bool                  $isEditing  Whether an existing entry is edited.
     *
     * @return void
     */
    private static function renderPageUrlField(string $entityType, array $values, bool $isEditing): void
    {
        echo '<tr><th><label for="page_url">' . esc_html__('Page about this entity', 'aeg-ai-entity-graph') . '</label></th>';
        echo '<td><input type="url" id="page_url" name="page_url" class="large-text" value="' . esc_attr($values['page_url'] ?? '') . '" />';
        echo '<p class="description">' . esc_html__('A page of this site entirely about this entity, for example a person\'s profile or an organization\'s page. It goes into the markup as url. Leave the field empty when there is no such page.', 'aeg-ai-entity-graph') . '</p>';

        $suggestions = [];
        if (
            $isEditing
            && method_exists('\AEG\Repository\EntityRepository', 'findForDictionaryEntry')
            && method_exists('\AEG\Repository\EntityLinkRepository', 'findSoleAboutPosts')
        ) {
            $entity = (new \AEG\Repository\EntityRepository())->findForDictionaryEntry($entityType, (string) ($values['canonical'] ?? ''));
            if (null !== $entity) {
                $suggestions = (new \AEG\Repository\EntityLinkRepository())->findSoleAboutPosts((int) $entity->getId(), self::PAGE_URL_SUGGESTIONS);
            }
        }

        if ($isEditing) {
            if ($suggestions === []) {
                echo '<p class="description">' . esc_html__('No published post has this entity as its only main topic (about), so there is nothing to suggest.', 'aeg-ai-entity-graph') . '</p>';
            } else {
                echo '<p class="description">' . esc_html__('Posts where this entity is the only main topic (about) — check that the page is really about it before you choose it:', 'aeg-ai-entity-graph') . '</p>';
                echo '<ul style="margin: 4px 0 0;">';
                foreach ($suggestions as $suggestion) {
                    $link = (string) get_permalink($suggestion['post_id']);
                    if ($link === '') {
                        continue;
                    }
                    $title = $suggestion['post_title'] !== '' ? $suggestion['post_title'] : $link;
                    echo '<li><a href="' . esc_url($link) . '" target="_blank" rel="noopener">' . esc_html($title) . '</a> '
                        . '<button type="button" class="button button-small" data-url="' . esc_url($link) . '" onclick="document.getElementById(\'page_url\').value = this.getAttribute(\'data-url\');">'
                        . esc_html__('Use this page', 'aeg-ai-entity-graph') . '</button></li>';
                }
                echo '</ul>';
                echo '<p class="description">' . esc_html__('The button only fills the field; the page is saved with the entry.', 'aeg-ai-entity-graph') . '</p>';
            }
        }

        echo '</td></tr>';
    }

    /**
     * Field "Additional markup" (alpha28, AEO/GEO item 4 step 2): Schema.org
     * properties of the type without their own field, as a JSON object,
     * with the allowed properties of the current type and an example.
     *
     * @param string                $entityType Entity type.
     * @param array<string, string> $values     Form values.
     *
     * @return void
     */
    private static function renderSchemaExtraField(string $entityType, array $values): void
    {
        if (! class_exists('\AEG\Support\SchemaExtra')) {
            return;
        }

        $schemaType = \AEG\Support\SchemaExtra::schemaType($entityType, [
            'place_kind' => (string) ($values['place_kind'] ?? ''),
            'thing_type' => (string) ($values['thing_type'] ?? ''),
        ]);

        echo '<tr><th><label for="schema_extra">' . esc_html__('Additional markup', 'aeg-ai-entity-graph') . '</label></th>';
        echo '<td><textarea id="schema_extra" name="schema_extra" rows="6" class="large-text code" placeholder="' . esc_attr(\AEG\Support\SchemaExtra::example($schemaType)) . '">'
            . esc_textarea((string) ($values['schema_extra'] ?? '')) . '</textarea>';
        echo '<p class="description">' . esc_html__('Fine-tuning, rarely needed: Schema.org properties that have no field above, as a JSON object (see the example in the empty field). Shown in the markup only where this entity is the main topic of the post (about). Not allowed: name, description, links and other fields of this form, @id, price, rating and reviews.', 'aeg-ai-entity-graph') . '</p>';
        echo '<p class="description">' . esc_html(sprintf(
            /* translators: 1: Schema.org type, 2: allowed properties. */
            __('Allowed for %1$s: %2$s.', 'aeg-ai-entity-graph'),
            $schemaType,
            implode(', ', \AEG\Support\SchemaExtra::allowedKeys($schemaType))
        )) . '</p>';
        if ('Thing' === $entityType) {
            echo '<p class="description">' . esc_html__('The list depends on "Type in the markup": characteristics (additionalProperty) and the manufacturer are allowed for a vehicle; the creator, date and material — for a work of art, a book or another work. Change the type and save the entry to see its list.', 'aeg-ai-entity-graph') . '</p>';
        }
        echo '</td></tr>';
    }

    /**
     * Hint under "Same As" when the links in use have no Wikidata item
     * (alpha27, variant Г): the entry's own links, otherwise the built-in
     * ones. Filled links replace the built-in list, so a built-in Wikidata
     * link that is no longer used is named.
     *
     * @param string                    $canonical Canonical name in the form.
     * @param string                    $sameAs    Links in the form (comma / semicolon / newline separated).
     * @param array<string, mixed>|null $builtIn   Built-in entry with the same name, or null.
     *
     * @return void
     */
    private static function renderWikidataHint(string $canonical, string $sameAs, ?array $builtIn): void
    {
        if (trim($canonical) === '') {
            return;
        }

        $own      = array_values(array_filter(array_map('trim', preg_split('/[,;\r\n]+/', $sameAs) ?: [])));
        $builtInL = is_array($builtIn) ? (array) ($builtIn['same_as'] ?? []) : [];
        $inUse    = $own !== [] ? $own : $builtInL;

        if (self::hasWikidataLink($inUse)) {
            return;
        }

        echo '<p class="description" style="color: #b32d2e;">' . esc_html__('No Wikidata link. For AI systems it is the main sign of what this object is: find the object on wikidata.org and add a link like https://www.wikidata.org/wiki/Q2280.', 'aeg-ai-entity-graph') . '</p>';

        if ($own !== [] && self::hasWikidataLink($builtInL)) {
            $builtInWikidata = '';
            foreach ($builtInL as $link) {
                if (self::hasWikidataLink([ $link ])) {
                    $builtInWikidata = (string) $link;
                    break;
                }
            }
            echo '<p class="description" style="color: #b32d2e;">' . esc_html(sprintf(
                /* translators: %s: Wikidata link of the built-in entry. */
                __('The links filled in here replace the built-in ones, so the built-in Wikidata link %s is not used now. Add it to this field.', 'aeg-ai-entity-graph'),
                $builtInWikidata
            )) . '</p>';
        }
    }

    /**
     * Whether a list of links holds a Wikidata item link (…wikidata.org/wiki/Q…).
     *
     * @param array<int, mixed> $links Links.
     *
     * @return bool
     */
    private static function hasWikidataLink(array $links): bool
    {
        foreach ($links as $link) {
            if (is_string($link) && 1 === preg_match('~^https?://(?:www\.|m\.)?wikidata\.org/wiki/Q\d+~i', trim($link))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a URL is on this site (same host as home_url(), "www." ignored).
     *
     * @param string $url Valid URL.
     *
     * @return bool
     */
    private static function isOwnSiteUrl(string $url): bool
    {
        $host = static function (string $value): string {
            $host = strtolower((string) wp_parse_url($value, PHP_URL_HOST));
            return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        };

        $own = $host((string) home_url('/'));

        return $own !== '' && $host($url) === $own;
    }

    /**
     * Organization types: stored value (type URL) => label.
     *
     * Values are checked type URLs: schema.org types, or Wikidata
     * classes where schema.org has no type (armed forces, military
     * unit). Value '' = not specified.
     *
     * @return array<string, string>
     */
    private static function orgKindOptions(): array
    {
        return [
            ''                                           => __('Not specified', 'aeg-ai-entity-graph'),
            'https://schema.org/GovernmentOrganization'  => __('Government body, ministry, agency', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q8473'        => __('Armed forces', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q176799'      => __('Military unit, formation', 'aeg-ai-entity-graph'),
            'https://schema.org/EducationalOrganization' => __('Educational institution', 'aeg-ai-entity-graph'),
            'https://schema.org/NGO'                     => __('Public organization, association, movement', 'aeg-ai-entity-graph'),
            'https://schema.org/PoliticalParty'          => __('Political party', 'aeg-ai-entity-graph'),
            'https://schema.org/NewsMediaOrganization'   => __('Media, newsroom', 'aeg-ai-entity-graph'),
            'https://schema.org/Corporation'             => __('Company', 'aeg-ai-entity-graph'),
            'https://schema.org/SportsOrganization'      => __('Sports organization', 'aeg-ai-entity-graph'),
        ];
    }

    /**
     * Place kinds: stored value => label.
     *
     * @return array<string, string>
     */
    private static function placeKindOptions(): array
    {
        return [
            ''        => __('Not specified', 'aeg-ai-entity-graph'),
            'country' => __('Country', 'aeg-ai-entity-graph'),
            'region'  => __('Region', 'aeg-ai-entity-graph'),
            'city'    => __('City', 'aeg-ai-entity-graph'),
        ];
    }

    /**
     * Country code suggestions: ISO 3166-1 alpha-2 => label.
     *
     * @return array<string, string>
     */
    private static function countryOptions(): array
    {
        return [
            'BY' => __('Belarus', 'aeg-ai-entity-graph'),
            'RU' => __('Russia', 'aeg-ai-entity-graph'),
            'UA' => __('Ukraine', 'aeg-ai-entity-graph'),
            'KZ' => __('Kazakhstan', 'aeg-ai-entity-graph'),
            'PL' => __('Poland', 'aeg-ai-entity-graph'),
            'LT' => __('Lithuania', 'aeg-ai-entity-graph'),
            'LV' => __('Latvia', 'aeg-ai-entity-graph'),
        ];
    }

    /**
     * Tab label of an entity type.
     *
     * @param string $type Entity type.
     *
     * @return string
     */
    private static function typeLabel(string $type): string
    {
        switch ($type) {
            case 'Organization':
                return __('Organizations', 'aeg-ai-entity-graph');
            case 'Person':
                return __('People', 'aeg-ai-entity-graph');
            case 'Thing':
                return __('Things', 'aeg-ai-entity-graph');
            case 'DefinedTerm':
                return __('Terms', 'aeg-ai-entity-graph');
            default:
                return __('Places', 'aeg-ai-entity-graph');
        }
    }

    /**
     * Schema.org types of an object (alpha28, SCHEMA-ENGINE-DESIGN §5.4.1):
     * stored value => label. Product and SoftwareApplication are left out:
     * Google requires a price and reviews or a rating for them.
     *
     * @return array<string, string>
     */
    private static function thingTypeOptions(): array
    {
        return [
            'Thing'         => __('Object, equipment, device, product model', 'aeg-ai-entity-graph'),
            'Vehicle'       => __('Vehicle (car, aircraft, ship…)', 'aeg-ai-entity-graph'),
            'VisualArtwork' => __('Work of art (painting, sculpture…)', 'aeg-ai-entity-graph'),
            'Book'          => __('Book', 'aeg-ai-entity-graph'),
            'CreativeWork'  => __('Other work (film, song, document…)', 'aeg-ai-entity-graph'),
        ];
    }

    /**
     * Kinds of objects: Wikidata class link (additionalType) => label.
     * Classes checked on wikidata.org (2026-11-13); '' = not specified.
     *
     * @return array<string, string>
     */
    private static function thingKindOptions(): array
    {
        return [
            ''                                      => __('Not specified', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q11019'  => __('Machine', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q1183543' => __('Device', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q39546'  => __('Tool', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q68'     => __('Computer', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q22645'  => __('Smartphone', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q7397'   => __('Software', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q7889'   => __('Video game', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q42889'  => __('Vehicle', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q1420'   => __('Car', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q34493'  => __('Motorcycle', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q11442'  => __('Bicycle', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q5638'   => __('Bus', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q870'    => __('Train', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q11446'  => __('Ship', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q11436'  => __('Aircraft', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q197'    => __('Airplane', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q34486'  => __('Helicopter', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q728'    => __('Weapon', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q12876'  => __('Tank', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q838948' => __('Work of art', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q3305213' => __('Painting', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q860861' => __('Sculpture', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q571'    => __('Book', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q11424'  => __('Film', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q482994' => __('Music album', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q2095'   => __('Food', 'aeg-ai-entity-graph'),
            'https://www.wikidata.org/wiki/Q2424752' => __('Product', 'aeg-ai-entity-graph'),
        ];
    }

    /**
     * Status label.
     *
     * @param string $status Stored status.
     *
     * @return string
     */
    private static function statusLabel(string $status): string
    {
        return 'deprecated' === $status
            ? __('Deprecated', 'aeg-ai-entity-graph')
            : __('Active', 'aeg-ai-entity-graph');
    }

    /**
     * Form values of a stored entry (or an empty form).
     *
     * @param array<string, mixed>|null $entry      Stored entry.
     * @param string                    $entityType Entity type.
     *
     * @return array<string, string>
     */
    private static function stateFromEntry(?array $entry, string $entityType): array
    {
        $properties = is_array($entry['properties'] ?? null) ? $entry['properties'] : [];

        $orgKind      = (string) ($properties['org_kind'] ?? '');
        $orgKindOther = '';
        if ($orgKind !== '' && !array_key_exists($orgKind, self::orgKindOptions())) {
            $orgKindOther = $orgKind;
            $orgKind      = self::ORG_KIND_OTHER;
        }

        // alpha28: kind of object — a link not in the list is an own link.
        $thingKind      = (string) ($properties['thing_kind'] ?? '');
        $thingKindOther = '';
        if ($thingKind !== '' && !array_key_exists($thingKind, self::thingKindOptions())) {
            $thingKindOther = $thingKind;
            $thingKind      = self::ORG_KIND_OTHER;
        }

        $extra = $properties;
        foreach (self::MANAGED_KEYS[$entityType] ?? [] as $key) {
            unset($extra[$key]);
        }

        return [
            'id'               => $entry ? (string) (int) $entry['id'] : '',
            'canonical'        => (string) ($entry['canonical'] ?? ''),
            'variants'         => $entry ? implode(', ', (array) ($entry['variants'] ?? [])) : '',
            'description'      => (string) ($entry['description'] ?? ''),
            'same_as'          => $entry ? implode(', ', (array) ($entry['same_as'] ?? [])) : '',
            'status'           => (string) ($entry['status'] ?? 'active'),
            'job_title'        => (string) ($properties['job_title'] ?? ''),
            'org_kind'         => $orgKind,
            'org_kind_other'   => $orgKindOther,
            'logo_url'         => (string) ($properties['logo_url'] ?? ''),
            'place_kind'       => (string) ($properties['place_kind'] ?? ''),
            'iso_alpha2'       => (string) ($properties['iso_alpha2'] ?? ''),
            'latitude'         => isset($properties['latitude']) ? (string) $properties['latitude'] : '',
            'longitude'        => isset($properties['longitude']) ? (string) $properties['longitude'] : '',
            'page_url'         => (string) ($properties['page_url'] ?? ''),
            'thing_type'       => (string) ($properties['thing_type'] ?? 'Thing'),
            'thing_kind'       => $thingKind,
            'thing_kind_other' => $thingKindOther,
            'term_exact'       => '1' === (string) ($properties['term_exact'] ?? '') ? '1' : '',
            'schema_extra'     => is_array($properties['schema_extra'] ?? null) && $properties['schema_extra'] !== []
                ? (string) wp_json_encode($properties['schema_extra'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
                : '',
            'properties_extra' => $extra !== []
                ? (string) wp_json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
                : '',
        ];
    }

    /**
     * Form values as submitted (shown again after a validation error).
     *
     * @param array<string, mixed> $post Unslashed POST data.
     *
     * @return array<string, string>
     */
    private static function stateFromPost(array $post): array
    {
        $state = [];
        foreach (['id', 'canonical', 'variants', 'description', 'same_as', 'status', 'job_title', 'org_kind', 'org_kind_other', 'logo_url', 'place_kind', 'iso_alpha2', 'latitude', 'longitude', 'page_url', 'thing_type', 'thing_kind', 'thing_kind_other', 'term_exact', 'schema_extra', 'properties_extra'] as $key) {
            $value       = $post[$key] ?? '';
            $state[$key] = is_scalar($value) ? (string) $value : '';
        }
        if ($state['status'] === '') {
            $state['status'] = 'active';
        }
        return $state;
    }

    /**
     * Comparison key of a name: lower case, ё → е, single spaces
     * (1.0.0-beta4, former name kept as a variant).
     *
     * @param string $name Name.
     *
     * @return string
     */
    private static function nameKey(string $name): string
    {
        $key = str_replace('ё', 'е', mb_strtolower(trim($name), 'UTF-8'));

        return trim((string) preg_replace('/\s+/u', ' ', $key));
    }

    /**
     * Split user input into atomic list items.
     *
     * Handles textarea input where users enter items separated by:
     * - Commas (,)
     * - Semicolons (;)
     * - Newlines (\n, \r\n)
     *
     * Each item is trimmed, empty items are removed, duplicates are eliminated.
     *
     * @param mixed  $input Raw input (string or array of strings).
     * @param string $type  'text' or 'url' (applies esc_url_raw to URLs).
     *
     * @return string[] Atomic list items.
     */
    private static function splitListInput(mixed $input, string $type = 'text'): array
    {
        // Normalize to array of strings
        if (is_string($input)) {
            $parts = [$input];
        } elseif (is_array($input)) {
            $parts = array_map('strval', $input);
        } else {
            return [];
        }

        $items = [];
        foreach ($parts as $part) {
            // Split by comma, semicolon, or newline
            $split = preg_split('/[,;\r\n]+/', $part);
            foreach ($split as $item) {
                $item = trim($item);
                if ($item === '') {
                    continue;
                }
                $items[] = $item;
            }
        }

        // Sanitize each item
        $sanitized = [];
        foreach ($items as $item) {
            if ($type === 'url') {
                $item = esc_url_raw($item);
            } else {
                $item = sanitize_text_field($item);
            }
            if ($item !== '') {
                $sanitized[] = $item;
            }
        }

        // Remove duplicates, preserve order
        return array_values(array_unique($sanitized));
    }

    /**
     * Render the dictionary view.
     *
     * @return void
     */
    private function renderView(): void
    {
        $entityType = isset($_GET['type']) && is_string($_GET['type']) ? sanitize_text_field(wp_unslash($_GET['type'])) : 'Place';
        if (!in_array($entityType, self::TYPES, true)) {
            $entityType = 'Place';
        }
        // alpha26: deprecated entries are listed (and editable) too, active first.
        // An older repository file ignores the extra argument: active entries only.
        $entries = $this->repository->findAllByType($entityType, true);

        // Check if we're editing an entry
        $editId    = isset($_GET['edit']) && is_scalar($_GET['edit']) ? absint(wp_unslash($_GET['edit'])) : 0;
        $editEntry = null;
        if ($editId > 0) {
            foreach ($entries as $entry) {
                if ((int) $entry['id'] === $editId) {
                    $editEntry = $entry;
                    break;
                }
            }
        }

        $values    = $this->formState ?? self::stateFromEntry($editEntry, $entityType);
        $isEditing = $values['id'] !== '' && (int) $values['id'] > 0;

        echo '<div class="wrap">';
        echo '<h1 class="wp-heading-inline">' . esc_html__('AEG Site Dictionary', 'aeg-ai-entity-graph') . '</h1>';
        echo '<hr class="wp-header-end">';

        settings_errors('aeg_dictionary');

        self::renderEntityScan();

        echo '<h2 class="nav-tab-wrapper">';
        foreach (self::TYPES as $type) {
            $url   = add_query_arg('type', $type, admin_url('admin.php?page=' . self::PAGE_SLUG));
            $class = $type === $entityType ? 'nav-tab nav-tab-active' : 'nav-tab';
            echo '<a href="' . esc_url($url) . '" class="' . esc_attr($class) . '">' . esc_html(self::typeLabel($type)) . '</a>';
        }
        echo '</h2>';

        // alpha24: People from post titles (People tab, not while editing).
        if ('Person' === $entityType && ! $isEditing && class_exists('\AEG\Admin\DictionaryImport')) {
            DictionaryImport::render($this->repository);
        }

        echo '<h3>' . ($isEditing ? esc_html__('Edit entry', 'aeg-ai-entity-graph') : esc_html__('Add new entry', 'aeg-ai-entity-graph')) . '</h3>';
        echo '<p class="description">' . esc_html__('Changes reach the markup of an article after the article is updated (the Update button).', 'aeg-ai-entity-graph') . '</p>';

        $builtIn = self::builtInEntryFor($entityType, (string) $values['canonical']);
        if (null !== $builtIn) {
            self::renderBuiltInNotice($entityType, $builtIn);
        }

        echo '<form method="post" action="">';
        wp_nonce_field('aeg_dictionary_action', 'aeg_dictionary_nonce');
        echo '<input type="hidden" name="action" value="save" />';
        echo '<input type="hidden" name="entity_type" value="' . esc_attr($entityType) . '" />';
        if ($isEditing) {
            echo '<input type="hidden" name="id" value="' . esc_attr($values['id']) . '" />';
        }

        echo '<table class="form-table">';
        echo '<tr><th><label for="canonical">' . esc_html__('Canonical name', 'aeg-ai-entity-graph') . '</label></th>';
        echo '<td><input type="text" id="canonical" name="canonical" class="regular-text" required value="' . esc_attr($values['canonical']) . '" /></td></tr>';

        echo '<tr><th><label for="variants">' . esc_html__('Variants (comma, semicolon, or newline separated)', 'aeg-ai-entity-graph') . '</label></th>';
        echo '<td><textarea id="variants" name="variants" rows="4" class="large-text">' . esc_textarea($values['variants']) . '</textarea>';
        echo '<p class="description">' . esc_html__('Russian case forms are found automatically (Minsk also finds "in Minsk" and "of Minsk"). Add other spellings here: abbreviations, short and English names.', 'aeg-ai-entity-graph') . '</p></td></tr>';

        echo '<tr><th><label for="description">' . esc_html__('Description', 'aeg-ai-entity-graph') . '</label></th>';
        echo '<td><textarea id="description" name="description" rows="3" class="large-text">' . esc_textarea($values['description']) . '</textarea></td></tr>';

        echo '<tr><th><label for="same_as">' . esc_html__('Same As URLs (comma, semicolon, or newline separated)', 'aeg-ai-entity-graph') . '</label></th>';
        echo '<td><textarea id="same_as" name="same_as" rows="3" class="large-text">' . esc_textarea($values['same_as']) . '</textarea>';
        echo '<p class="description">' . esc_html__('Pages about this very object: its Wikipedia article, Wikidata item, official website.', 'aeg-ai-entity-graph') . '</p>';
        self::renderWikidataHint((string) $values['canonical'], (string) $values['same_as'], $builtIn);
        echo '</td></tr>';

        self::renderPageUrlField($entityType, $values, $isEditing);

        $this->renderTypeFields($entityType, $values);

        self::renderSchemaExtraField($entityType, $values);

        echo '<tr><th><label for="status">' . esc_html__('Status', 'aeg-ai-entity-graph') . '</label></th>';
        echo '<td><select id="status" name="status">';
        foreach (['active', 'deprecated'] as $status) {
            echo '<option value="' . esc_attr($status) . '"' . selected($values['status'], $status, false) . '>' . esc_html(self::statusLabel($status)) . '</option>';
        }
        echo '</select></td></tr>';
        echo '</table>';

        // Developer JSON: collapsed unless it holds something.
        $extraOpen = trim($values['properties_extra']) !== '' ? ' open' : '';
        echo '<details' . esc_attr($extraOpen) . ' style="margin: 0 0 16px;">';
        echo '<summary style="cursor: pointer;"><strong>' . esc_html__('Additional properties (for developers)', 'aeg-ai-entity-graph') . '</strong></summary>';
        echo '<p class="description">' . esc_html__('A JSON object, for example {"key": "value"}. The fields above take precedence over the same keys here. Invalid JSON is not saved.', 'aeg-ai-entity-graph') . '</p>';
        echo '<textarea id="properties_extra" name="properties_extra" rows="5" class="large-text code">' . esc_textarea($values['properties_extra']) . '</textarea>';
        echo '</details>';

        submit_button($isEditing ? __('Update entry', 'aeg-ai-entity-graph') : __('Save entry', 'aeg-ai-entity-graph'));

        if ($isEditing) {
            echo '<a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE_SLUG . '&type=' . $entityType)) . '" class="button">' . esc_html__('Cancel', 'aeg-ai-entity-graph') . '</a>';
        }

        echo '</form>';

        echo '<h3>' . esc_html__('Existing entries', 'aeg-ai-entity-graph') . '</h3>';

        if (empty($entries)) {
            echo '<p>' . esc_html__('No entries found.', 'aeg-ai-entity-graph') . '</p>';
        } else {
            echo '<table class="wp-list-table widefat fixed striped">';
            echo '<thead><tr><th>' . esc_html__('Canonical', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Variants', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Description', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Status', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Actions', 'aeg-ai-entity-graph') . '</th></tr></thead>';
            echo '<tbody>';

            foreach ($entries as $entry) {
                echo '<tr>';
                echo '<td>' . esc_html($entry['canonical']);
                $hasBuiltIn = null !== self::builtInEntryFor($entityType, (string) $entry['canonical']);
                if ('deprecated' === (string) ($entry['status'] ?? '')) {
                    // alpha26: entity detection skips deprecated entries (DictionaryService).
                    $note = $hasBuiltIn
                        ? __('not used: the built-in entry applies', 'aeg-ai-entity-graph')
                        : __('not used when entities are found', 'aeg-ai-entity-graph');
                    echo '<br><span class="description">' . esc_html($note) . '</span>';
                } elseif ($hasBuiltIn) {
                    echo '<br><span class="description">' . esc_html__('supplements the built-in entry', 'aeg-ai-entity-graph') . '</span>';
                }
                // alpha27 (variant Г): the links in use — the entry's own, otherwise the built-in ones.
                $links = (array) ($entry['same_as'] ?? []);
                if ($links === [] && $hasBuiltIn) {
                    $links = (array) ((self::builtInEntryFor($entityType, (string) $entry['canonical']) ?? [])['same_as'] ?? []);
                }
                if (! self::hasWikidataLink($links)) {
                    echo '<br><span class="description" style="color: #b32d2e;">' . esc_html__('no Wikidata link', 'aeg-ai-entity-graph') . '</span>';
                }
                echo '</td>';
                echo '<td>' . esc_html(implode(', ', $entry['variants'] ?? [])) . '</td>';
                echo '<td>' . esc_html($entry['description'] ?? '') . '</td>';
                echo '<td>' . esc_html(self::statusLabel((string) $entry['status'])) . '</td>';
                echo '<td>';

                // Edit button
                $editUrl = add_query_arg(['edit' => $entry['id'], 'type' => $entityType], admin_url('admin.php?page=' . self::PAGE_SLUG));
                echo '<a href="' . esc_url($editUrl) . '" class="button button-small">' . esc_html__('Edit', 'aeg-ai-entity-graph') . '</a> ';

                // Delete button
                echo '<form method="post" style="display:inline;">';
                wp_nonce_field('aeg_dictionary_action', 'aeg_dictionary_nonce');
                echo '<input type="hidden" name="action" value="delete" />';
                echo '<input type="hidden" name="id" value="' . esc_attr((string) $entry['id']) . '" />';
                echo '<button type="submit" class="button button-small" onclick="return confirm(\'' . esc_js(__('Delete this entry?', 'aeg-ai-entity-graph')) . '\');">' . esc_html__('Delete', 'aeg-ai-entity-graph') . '</button>';
                echo '</form>';

                echo '</td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
        }

        echo '</div>';
    }

    /**
     * Built-in AEG dictionary entry with the same canonical name, or null
     * (also null while DictionaryService is an older version).
     *
     * @param string $entityType Entity type.
     * @param string $canonical  Canonical name.
     *
     * @return array<string, mixed>|null
     */
    private static function builtInEntryFor(string $entityType, string $canonical): ?array
    {
        if (trim($canonical) === '' || ! method_exists('\AEG\Entity\DictionaryService', 'builtInEntry')) {
            return null;
        }

        return \AEG\Entity\DictionaryService::builtInEntry($entityType, $canonical);
    }

    /**
     * Notice above the form: this entry supplements a built-in one — the
     * built-in values an empty field falls back to.
     *
     * @param string               $entityType Entity type.
     * @param array<string, mixed> $entry      Built-in entry.
     *
     * @return void
     */
    private static function renderBuiltInNotice(string $entityType, array $entry): void
    {
        $text = static function ($value): string {
            return is_scalar($value) ? trim((string) $value) : '';
        };
        $list = static function ($values) use ($text): string {
            return implode(', ', array_filter(array_map($text, (array) $values), 'strlen'));
        };

        $rows = [
            __('Variants', 'aeg-ai-entity-graph')    => $list($entry['variants'] ?? []),
            __('Description', 'aeg-ai-entity-graph') => $text($entry['description'] ?? ''),
            __('Links', 'aeg-ai-entity-graph')       => $list($entry['same_as'] ?? []),
        ];

        switch ($entityType) {
            case 'Person':
                $rows[__('Position', 'aeg-ai-entity-graph')] = $text($entry['job_title'] ?? '');
                break;

            case 'Organization':
                $orgKind = $text($entry['org_kind'] ?? '');
                $rows[__('Organization type', 'aeg-ai-entity-graph')] = self::orgKindOptions()[$orgKind] ?? $orgKind;
                $rows[__('Logo', 'aeg-ai-entity-graph')]              = $text($entry['logo_url'] ?? '');
                break;

            case 'Place':
                $placeKind = $text($entry['place_kind'] ?? '');
                $rows[__('Place type', 'aeg-ai-entity-graph')]   = self::placeKindOptions()[$placeKind] ?? $placeKind;
                $rows[__('Country code', 'aeg-ai-entity-graph')] = $text($entry['iso_alpha2'] ?? '');
                $rows[__('Latitude', 'aeg-ai-entity-graph')]     = $text($entry['latitude'] ?? '');
                $rows[__('Longitude', 'aeg-ai-entity-graph')]    = $text($entry['longitude'] ?? '');
                break;
        }

        echo '<div class="notice notice-info inline" style="margin: 12px 0;">';
        echo '<p><strong>' . esc_html(sprintf(
            /* translators: %s: canonical name. */
            __('"%s" is also in the built-in AEG dictionary.', 'aeg-ai-entity-graph'),
            $text($entry['canonical'] ?? '')
        )) . '</strong> ';
        echo esc_html__('A field you fill takes precedence; an empty field takes the built-in value below. Variants of both entries are recognized.', 'aeg-ai-entity-graph') . '</p>';
        echo '<ul style="list-style: disc; margin-left: 20px;">';
        foreach ($rows as $label => $value) {
            if ($value === '') {
                continue;
            }
            echo '<li><strong>' . esc_html((string) $label) . ':</strong> ' . esc_html($value) . '</li>';
        }
        echo '</ul></div>';
    }

    /**
     * Type-specific property fields (table rows).
     *
     * @param string                $entityType Entity type.
     * @param array<string, string> $values     Form values.
     *
     * @return void
     */
    private function renderTypeFields(string $entityType, array $values): void
    {
        switch ($entityType) {
            case 'Person':
                echo '<tr><th><label for="job_title">' . esc_html__('Position', 'aeg-ai-entity-graph') . '</label></th>';
                echo '<td><input type="text" id="job_title" name="job_title" class="regular-text" value="' . esc_attr($values['job_title']) . '" />';
                echo '<p class="description">' . esc_html__('For example: Minister of Defence of the Republic of Belarus.', 'aeg-ai-entity-graph') . '</p></td></tr>';
                break;

            case 'Organization':
                echo '<tr><th><label for="org_kind">' . esc_html__('Organization type', 'aeg-ai-entity-graph') . '</label></th>';
                echo '<td><select id="org_kind" name="org_kind">';
                foreach (self::orgKindOptions() as $value => $label) {
                    echo '<option value="' . esc_attr($value) . '"' . selected($values['org_kind'], $value, false) . '>' . esc_html($label) . '</option>';
                }
                echo '<option value="' . esc_attr(self::ORG_KIND_OTHER) . '"' . selected($values['org_kind'], self::ORG_KIND_OTHER, false) . '>' . esc_html__('Other (own link)', 'aeg-ai-entity-graph') . '</option>';
                echo '</select></td></tr>';

                echo '<tr><th><label for="org_kind_other">' . esc_html__('Own type link', 'aeg-ai-entity-graph') . '</label></th>';
                echo '<td><input type="url" id="org_kind_other" name="org_kind_other" class="regular-text" value="' . esc_attr($values['org_kind_other']) . '" />';
                echo '<p class="description">' . esc_html__('Only for "Other (own link)": a link to the type, for example a Wikidata page.', 'aeg-ai-entity-graph') . '</p></td></tr>';

                echo '<tr><th><label for="logo_url">' . esc_html__('Logo', 'aeg-ai-entity-graph') . '</label></th>';
                echo '<td><input type="url" id="logo_url" name="logo_url" class="regular-text" value="' . esc_attr($values['logo_url']) . '" />';
                echo '<p class="description">' . esc_html__('Link to the image: Media → open the image → Copy URL.', 'aeg-ai-entity-graph') . '</p></td></tr>';
                break;

            case 'Thing':
                // alpha28: Schema.org type (closed list) and kind (Wikidata class).
                echo '<tr><th><label for="thing_type">' . esc_html__('Type in the markup', 'aeg-ai-entity-graph') . '</label></th>';
                echo '<td><select id="thing_type" name="thing_type">';
                foreach (self::thingTypeOptions() as $value => $label) {
                    echo '<option value="' . esc_attr($value) . '"' . selected($values['thing_type'] ?? 'Thing', $value, false) . '>' . esc_html($label) . '</option>';
                }
                echo '</select>';
                echo '<p class="description">' . esc_html__('A product that is sold is marked up by the shop plugin (WooCommerce, the SEO plugin) on its product page; here — the object the articles tell about.', 'aeg-ai-entity-graph') . '</p></td></tr>';

                echo '<tr><th><label for="thing_kind">' . esc_html__('Kind of object', 'aeg-ai-entity-graph') . '</label></th>';
                echo '<td><select id="thing_kind" name="thing_kind">';
                foreach (self::thingKindOptions() as $value => $label) {
                    echo '<option value="' . esc_attr($value) . '"' . selected($values['thing_kind'] ?? '', $value, false) . '>' . esc_html($label) . '</option>';
                }
                echo '<option value="' . esc_attr(self::ORG_KIND_OTHER) . '"' . selected($values['thing_kind'] ?? '', self::ORG_KIND_OTHER, false) . '>' . esc_html__('Other (own link)', 'aeg-ai-entity-graph') . '</option>';
                echo '</select>';
                echo '<p class="description">' . esc_html__('What this object is, for search engines and AI (Wikidata class). The model itself (for example a tank model) goes to the links field above as its own Wikidata item.', 'aeg-ai-entity-graph') . '</p></td></tr>';

                echo '<tr><th><label for="thing_kind_other">' . esc_html__('Own kind link', 'aeg-ai-entity-graph') . '</label></th>';
                echo '<td><input type="url" id="thing_kind_other" name="thing_kind_other" class="regular-text" value="' . esc_attr($values['thing_kind_other'] ?? '') . '" />';
                echo '<p class="description">' . esc_html__('Only for "Other (own link)": a link to the kind of object, for example a Wikidata class page (https://www.wikidata.org/wiki/Q…).', 'aeg-ai-entity-graph') . '</p></td></tr>';
                break;

            case 'DefinedTerm':
                // alpha28 (AEO/GEO item 6): a term — a word or notion with a definition.
                echo '<tr><th>' . esc_html__('Term or object?', 'aeg-ai-entity-graph') . '</th>';
                echo '<td><p class="description">' . esc_html__('A term is a word, name, abbreviation or notion with a definition (knowledge graph, RAG, inflation). A concrete object, device or model goes to the tab "Things". The definition goes to the "Description" field: it is shown in the markup where the term is the main topic of the post and is never searched for in the text.', 'aeg-ai-entity-graph') . '</p></td></tr>';

                echo '<tr><th>' . esc_html__('Search in the text', 'aeg-ai-entity-graph') . '</th><td>';
                echo '<label><input type="checkbox" id="term_exact" name="term_exact" value="1"' . checked('1', (string) ($values['term_exact'] ?? ''), false) . ' /> ' . esc_html__('Exact spelling only', 'aeg-ai-entity-graph') . '</label>';
                echo '<p class="description">' . esc_html__('AEG finds a term in its case forms in any letter case ("knowledge graph" also in other grammatical cases); variants in capitals only (RAG, ООН) — in capitals only. Tick for an ambiguous short word ("Мир", "ОС"): then only the exact spelling with the same letter case is found.', 'aeg-ai-entity-graph') . '</p></td></tr>';
                break;

            case 'Place':
                echo '<tr><th><label for="place_kind">' . esc_html__('Place type', 'aeg-ai-entity-graph') . '</label></th>';
                echo '<td><select id="place_kind" name="place_kind">';
                foreach (self::placeKindOptions() as $value => $label) {
                    echo '<option value="' . esc_attr($value) . '"' . selected($values['place_kind'], $value, false) . '>' . esc_html($label) . '</option>';
                }
                echo '</select></td></tr>';

                echo '<tr><th><label for="iso_alpha2">' . esc_html__('Country code', 'aeg-ai-entity-graph') . '</label></th>';
                echo '<td><input type="text" id="iso_alpha2" name="iso_alpha2" class="small-text" maxlength="2" list="aeg-country-codes" value="' . esc_attr($values['iso_alpha2']) . '" />';
                echo '<datalist id="aeg-country-codes">';
                foreach (self::countryOptions() as $code => $label) {
                    echo '<option value="' . esc_attr($code) . '">' . esc_html($label) . '</option>';
                }
                echo '</datalist>';
                echo '<p class="description">' . esc_html__('Two letters: BY — Belarus, RU — Russia, UA — Ukraine. For a city or region: the country it belongs to.', 'aeg-ai-entity-graph') . '</p></td></tr>';

                foreach (['latitude' => __('Latitude', 'aeg-ai-entity-graph'), 'longitude' => __('Longitude', 'aeg-ai-entity-graph')] as $key => $label) {
                    echo '<tr><th><label for="' . esc_attr($key) . '">' . esc_html($label) . '</label></th>';
                    echo '<td><input type="text" inputmode="decimal" id="' . esc_attr($key) . '" name="' . esc_attr($key) . '" class="regular-text" value="' . esc_attr($values[$key]) . '" />';
                    if ('latitude' === $key) {
                        echo '<p class="description">' . esc_html__('For example 53.9045 and 27.5615 — copy them from Yandex Maps or Google Maps.', 'aeg-ai-entity-graph') . '</p>';
                    }
                    echo '</td></tr>';
                }
                break;
        }
    }
}
