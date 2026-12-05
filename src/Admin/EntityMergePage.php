<?php
/**
 * AEG Entity Merge Page.
 *
 * M6.3 Entity Merger UI.
 *
 * Flow: select source/canonical → preview (transfer plan) →
 * confirm merge. All business logic lives in EntityMergeService;
 * this controller only routes and renders
 * (ENTITY-MANAGER-DESIGN §12.7).
 *
 * @package AEG
 * @since   1.0.0-alpha7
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

use AEG\Entity\EntityMergeService;
use AEG\Entity\EntityService;
use AEG\Repository\EntityRepository;

/**
 * Entity Merger page controller.
 */
final class EntityMergePage
{
	/**
	 * Admin page slug.
	 *
	 * @var string
	 */
	public const PAGE_SLUG = 'aeg-entity-merge';

	/**
	 * Nonce action for merge forms.
	 *
	 * @var string
	 */
	private const NONCE_ACTION = 'aeg_entity_merge';

	/**
	 * Nonce field name.
	 *
	 * @var string
	 */
	private const NONCE_FIELD = '_aeg_entity_merge_nonce';

	/**
	 * Maximum entities listed in the selection dropdowns.
	 *
	 * @var int
	 */
	private const SELECT_LIMIT = 500;

	/**
	 * Run a confirmed merge before any admin output (admin_init).
	 *
	 * alpha26: handleMerge() ran inside render(), after the admin header,
	 * so its redirect worked only on sites whose admin output is buffered
	 * (MnSVU.org: the site's PHP setting or a plugin — same server as
	 * topseo.by) and left a blank page elsewhere (topseo.by); the merge
	 * itself was saved. Same fix as ValidatorReportPage::handlePostback()
	 * (M9.4). Preview still renders inline in render().
	 *
	 * @return void
	 */
	public static function handlePostback(): void
	{
		if (! isset($_SERVER['REQUEST_METHOD']) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! isset($_POST[self::NONCE_FIELD])) {
			return;
		}

		$page   = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
		$action = isset($_POST['aeg_merge_action']) ? sanitize_key(wp_unslash($_POST['aeg_merge_action'])) : '';
		if (self::PAGE_SLUG !== $page || 'merge' !== $action || ! current_user_can(AdminMenu::CAPABILITY)) {
			return;
		}

		check_admin_referer(self::NONCE_ACTION, self::NONCE_FIELD);

		self::handleMerge(
			new EntityMergeService(new EntityRepository()),
			isset($_POST['aeg_merge_source']) ? (int) $_POST['aeg_merge_source'] : 0,
			isset($_POST['aeg_merge_canonical']) ? (int) $_POST['aeg_merge_canonical'] : 0
		);
		// Unreachable: handleMerge() redirects and exits.
	}

	/**
	 * Render the Entity Merger page.
	 *
	 * @return void
	 */
	public static function render(): void
	{
		if (! current_user_can(AdminMenu::CAPABILITY)) {
			wp_die(
				esc_html__(
					'You do not have permission to access this page.',
					'aeg-ai-entity-graph'
				)
			);
		}

		$mergeService  = new EntityMergeService(new EntityRepository());
		$entityService = new EntityService(new EntityRepository());

		$selectedSource    = isset($_GET['source']) ? (int) $_GET['source'] : 0;
		// alpha29-dev: preselected from the Knowledge graph screen (possible duplicates).
		$selectedCanonical = isset($_GET['target']) ? (int) $_GET['target'] : 0;
		$preview           = null;

		/*
		 * POST handling: merge redirects (PRG), preview renders
		 * inline.
		 */
		if (isset($_SERVER['REQUEST_METHOD']) && 'POST' === sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))
			&& isset($_POST[self::NONCE_FIELD])
		) {
			check_admin_referer(self::NONCE_ACTION, self::NONCE_FIELD);

			if (! current_user_can(AdminMenu::CAPABILITY)) {
				wp_die(
					esc_html__(
						'You do not have permission to access this page.',
						'aeg-ai-entity-graph'
					)
				);
			}

			$action            = isset($_POST['aeg_merge_action'])
				? sanitize_key(wp_unslash($_POST['aeg_merge_action']))
				: '';
			$selectedSource    = isset($_POST['aeg_merge_source'])
				? (int) $_POST['aeg_merge_source']
				: 0;
			$selectedCanonical = isset($_POST['aeg_merge_canonical'])
				? (int) $_POST['aeg_merge_canonical']
				: 0;

			if ('merge' === $action) {
				self::handleMerge($mergeService, $selectedSource, $selectedCanonical);
				// Unreachable: handleMerge() redirects and exits.
			}

			if ('preview' === $action) {
				$preview = $mergeService->preview($selectedSource, $selectedCanonical);
			}
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__('AEG Entity Merger', 'aeg-ai-entity-graph') . '</h1>';

		self::renderGetNotices();
		self::renderSelectionForm($entityService, $selectedSource, $selectedCanonical);

		if (is_array($preview)) {
			self::renderPreview($preview, $selectedSource, $selectedCanonical);
		}

		echo '</div>';
	}

	/**
	 * Execute the merge and redirect with an accurate notice.
	 *
	 * Validation is re-checked via preview() before merge() so the
	 * UI can distinguish merge_rejected from merge_partial;
	 * EntityMergeService::merge() repeats all validations
	 * internally (§12.5).
	 *
	 * @param EntityMergeService $service     Merge service.
	 * @param int                $sourceId    Source (duplicate) entity ID.
	 * @param int                $canonicalId Canonical entity ID.
	 *
	 * @return void
	 */
	private static function handleMerge(
		EntityMergeService $service,
		int $sourceId,
		int $canonicalId
	): void {
		$redirectBase = admin_url('admin.php?page=' . self::PAGE_SLUG);

		$check = $service->preview($sourceId, $canonicalId);

		if ($check['errors'] !== []) {
			wp_safe_redirect(
				add_query_arg('aeg_notice', 'merge_rejected', $redirectBase)
			);
			exit;
		}

		$merged = $service->merge($sourceId, $canonicalId);

		wp_safe_redirect(
			add_query_arg(
				[
					'aeg_notice' => $merged ? 'merge_done' : 'merge_partial',
					'canonical'  => $canonicalId,
				],
				$redirectBase
			)
		);
		exit;
	}

	/**
	 * Render notices passed via redirect (aeg_notice).
	 *
	 * Supported values (see handleMerge()):
	 *   merge_done, merge_rejected, merge_partial.
	 *
	 * @return void
	 */
	private static function renderGetNotices(): void
	{
		$notice = isset($_GET['aeg_notice'])
			? sanitize_key(wp_unslash($_GET['aeg_notice']))
			: '';

		if ('merge_done' === $notice) {
			$text = esc_html__('Entities merged. The duplicate is now status = merged; links and relations transferred.', 'aeg-ai-entity-graph');

			if (isset($_GET['canonical'])) {
				$canonicalId = absint(wp_unslash($_GET['canonical']));
				$url         = admin_url('admin.php?page=' . EntityEditPage::PAGE_SLUG . '&id=' . $canonicalId);

				$text .= ' <a href="' . esc_url($url) . '">' . sprintf(
					/* translators: %d: entity ID */ esc_html__('Open canonical entity #%d', 'aeg-ai-entity-graph'),
					$canonicalId
				) . '</a>';
			}

			echo '<div class="notice notice-success"><p>' . $text . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $text is built from esc_html__() and esc_url() parts above.
		}

		if ('merge_rejected' === $notice) {
			echo '<div class="notice notice-warning"><p>' . esc_html__(
				'Merge rejected by validation. See the audit log for reasons.',
				'aeg-ai-entity-graph'
			) . '</p></div>';
		}

		if ('merge_partial' === $notice) {
			echo '<div class="notice notice-error"><p>' . esc_html__(
				'Merge completed partially: status changed, but the transfer of links/relations did not finish. Check the audit log.',
				'aeg-ai-entity-graph'
			) . '</p></div>';
		}
	}

	/**
	 * Render the source/canonical selection form.
	 *
	 * @param EntityService $service           Entity service (listing only).
	 * @param int           $selectedSource    Preselected source ID.
	 * @param int           $selectedCanonical Preselected canonical ID.
	 *
	 * @return void
	 */
	private static function renderSelectionForm(
		EntityService $service,
		int $selectedSource,
		int $selectedCanonical
	): void {
		$result = $service->findFiltered(null, null, null, 1, self::SELECT_LIMIT);
		$items  = $result['items'];

		echo '<h2>' . esc_html__('Select entities', 'aeg-ai-entity-graph') . '</h2>';
		echo '<form method="post" action="">';
		wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
		echo '<input type="hidden" name="aeg_merge_action" value="preview" />';
		echo '<table class="form-table" role="presentation">';

		self::renderEntitySelect(
			'aeg_merge_source',
			$items,
			$selectedSource,
			__('Source (duplicate)', 'aeg-ai-entity-graph')
		);

		self::renderEntitySelect(
			'aeg_merge_canonical',
			$items,
			$selectedCanonical,
			__('Canonical entity', 'aeg-ai-entity-graph')
		);

		echo '</table>';
		submit_button(__('Preview merge', 'aeg-ai-entity-graph'));
		echo '</form>';
	}

	/**
	 * Render one entity dropdown.
	 *
	 * @param string               $name     Input name.
	 * @param array<int, array<string, mixed>> $items  Entity rows.
	 * @param int                  $selected Selected ID.
	 * @param string               $label    Field label.
	 *
	 * @return void
	 */
	private static function renderEntitySelect(
		string $name,
		array $items,
		int $selected,
		string $label
	): void {
		echo '<tr><th scope="row"><label for="' . esc_attr($name) . '">'
			. esc_html($label) . '</label></th><td>';
		echo '<select name="' . esc_attr($name) . '" id="' . esc_attr($name) . '">';
		echo '<option value="0">' . esc_html__('— select —', 'aeg-ai-entity-graph') . '</option>';

		foreach ($items as $item) {
			$id          = (int) ($item['id'] ?? 0);
			$optionLabel = sprintf(
				'#%d %s (%s, %s)',
				$id,
				(string) ($item['name'] ?? ''),
				(string) ($item['entity_type'] ?? ''),
				EntityService::statusLabel((string) ($item['status'] ?? ''))
			);

			printf(
				'<option value="%d"%s>%s</option>',
				(int) $id,
				selected($selected, $id, false),
				esc_html($optionLabel)
			);
		}

		echo '</select></td></tr>';
	}

	/**
	 * Render the merge preview (transfer plan) and confirm form.
	 *
	 * @param array<string, mixed> $preview           Preview result from EntityMergeService.
	 * @param int                  $selectedSource    Source ID.
	 * @param int                  $selectedCanonical Canonical ID.
	 *
	 * @return void
	 */
	private static function renderPreview(
		array $preview,
		int $selectedSource,
		int $selectedCanonical
	): void {
		echo '<h2>' . esc_html__('Merge preview', 'aeg-ai-entity-graph') . '</h2>';

		if ($preview['errors'] !== []) {
			echo '<div class="notice notice-error"><p>'
				. esc_html__('Merge is not possible:', 'aeg-ai-entity-graph')
				. ' ' . esc_html(implode(', ', $preview['errors']))
				. '</p></div>';

			if (null !== ($preview['suggested_canonical_id'] ?? null)) {
				$suggestedId = (int) $preview['suggested_canonical_id'];
				$url         = admin_url('admin.php?page=' . self::PAGE_SLUG . '&source=' . $selectedSource . '#aeg_merge_canonical');

				echo '<p>' . sprintf(
					/* translators: %d: suggested canonical entity ID */ esc_html__('The chosen canonical is itself merged. Suggested canonical: #%d.', 'aeg-ai-entity-graph'),
					(int) $suggestedId
				) . '</p>';
			}

			return;
		}

		if (is_array($preview['source'])) {
			self::renderSummary(
				__('Source (duplicate)', 'aeg-ai-entity-graph'),
				$preview['source']
			);
		}

		if (is_array($preview['canonical'])) {
			self::renderSummary(
				__('Canonical entity', 'aeg-ai-entity-graph'),
				$preview['canonical']
			);
		}

		/*
		 * Links plan.
		 */
		echo '<h3>' . esc_html__('Linked posts plan', 'aeg-ai-entity-graph') . '</h3>';

		if ($preview['links_plan'] === []) {
			echo '<p>' . esc_html__('No linked posts to transfer.', 'aeg-ai-entity-graph') . '</p>';
		} else {
			echo '<table class="widefat striped" style="max-width:720px;">';
			echo '<thead><tr>'
				. '<th>' . esc_html__('Post ID', 'aeg-ai-entity-graph') . '</th>'
				. '<th>' . esc_html__('Context', 'aeg-ai-entity-graph') . '</th>'
				. '<th>' . esc_html__('Decision', 'aeg-ai-entity-graph') . '</th>'
				. '</tr></thead><tbody>';

			foreach ($preview['links_plan'] as $row) {
				echo '<tr>'
					. '<td>' . esc_html((string) (int) $row['post_id']) . '</td>'
					. '<td>' . esc_html((string) $row['context']) . '</td>'
					. '<td>' . esc_html((string) $row['decision']) . '</td>'
					. '</tr>';
			}

			echo '</tbody></table>';
		}

		/*
		 * Relations plan.
		 */
		echo '<h3>' . esc_html__('Relations plan', 'aeg-ai-entity-graph') . '</h3>';

		if ($preview['relations_plan'] === []) {
			echo '<p>' . esc_html__('No relations to transfer.', 'aeg-ai-entity-graph') . '</p>';
		} else {
			echo '<table class="widefat striped" style="max-width:720px;">';
			echo '<thead><tr>'
				. '<th>' . esc_html__('Relation', 'aeg-ai-entity-graph') . '</th>'
				. '<th>' . esc_html__('Direction', 'aeg-ai-entity-graph') . '</th>'
				. '<th>' . esc_html__('Other entity', 'aeg-ai-entity-graph') . '</th>'
				. '<th>' . esc_html__('Decision', 'aeg-ai-entity-graph') . '</th>'
				. '</tr></thead><tbody>';

			foreach ($preview['relations_plan'] as $row) {
				echo '<tr>'
					. '<td>' . esc_html((string) $row['relation_type']) . '</td>'
					. '<td>' . esc_html((string) $row['direction']) . '</td>'
					. '<td>#' . esc_html((string) (int) $row['other_entity_id']) . '</td>'
					. '<td>' . esc_html((string) $row['decision']) . '</td>'
					. '</tr>';
			}

			echo '</tbody></table>';
		}

		/*
		 * Counts and confirm form.
		 */
		$counts = $preview['counts'];

		echo '<p>' . sprintf(
			/* translators: 1: links moved, 2: links dropped, 3: relations moved, 4: relations dropped */ esc_html__('Links: %1$d will be moved, %2$d dropped. Relations: %3$d will be moved, %4$d dropped.', 'aeg-ai-entity-graph'),
			(int) $counts['links_moved'],
			(int) $counts['links_dropped'],
			(int) $counts['relations_moved'],
			(int) $counts['relations_dropped']
		) . '</p>';

		echo '<p><em>' . esc_html__(
			'This operation cannot be undone in M6.3 (unmerge is deferred to M6.4+).',
			'aeg-ai-entity-graph'
		) . '</em></p>';

		echo '<form method="post" action="">';
		wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
		echo '<input type="hidden" name="aeg_merge_action" value="merge" />';
		echo '<input type="hidden" name="aeg_merge_source" value="' . esc_attr((string) $selectedSource) . '" />';
		echo '<input type="hidden" name="aeg_merge_canonical" value="' . esc_attr((string) $selectedCanonical) . '" />';
		submit_button(__('Confirm merge', 'aeg-ai-entity-graph'));
		echo '</form>';
	}

	/**
	 * Render a short entity summary line.
	 *
	 * @param string               $title  Summary title.
	 * @param array<string, mixed> $entity Entity summary.
	 *
	 * @return void
	 */
	private static function renderSummary(string $title, array $entity): void
	{
		echo '<p><strong>' . esc_html($title) . ':</strong> ' . esc_html(
			sprintf(
				'#%d %s (%s, %s)',
				(int) $entity['id'],
				(string) $entity['name'],
				(string) $entity['entity_type'],
				EntityService::statusLabel((string) $entity['status'])
			)
		) . '</p>';
	}
} 