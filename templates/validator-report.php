<?php
/**
 * AEG Validator report template (presentation only; M9.3 + M9.4 + M9.4-UI + M10.5-UI + M10.4-UI).
 *
 * Variables provided by ValidatorReportPage::render():
 *   \AEG\Validator\ValidatorReport|null $report
 *   \AEG\Validator\ValidatorScore|null  $score
 *   int                                 $postId
 *   array<string, mixed>|null           $bulk
 *   array{blocking: array<int, array<string, mixed>>,
 *           recommended: array<int, array<string, mixed>>,
 *           editorial: array<int, array<string, mixed>>} $tiers
 *
 * IMPORTANT: included from a namespaced controller but executes in the
 * GLOBAL namespace: every class reference MUST be fully qualified.
 *
 * M10.5-UI: "What was checked" tranche — renders the passed rules
 * collected by ReportAggregator (ValidatorReport::getPassedRules()).
 * Guarded by method_exists() so an older ValidatorReport generation
 * cannot fatal the admin page (desync safety net): the section is
 * silently omitted when the report generation does not support it.
 *
 * M10.4-UI: Repair column in the diagnostics table + post-repair
 * notice (toast). Guarded by class_exists('\AEG\Repair\RepairUi'):
 * when the Repair layer is not loaded, the table keeps six columns
 * and no notice is rendered (deploy safety net).
 *
 * M10.4.3-UI: positive empty state — when there are no findings,
 * a green success notice is rendered instead of the diagnostics
 * table ("No problems detected …"); the table renders only when
 * findings exist.
 *
 * M10.9-UI: Back to editor link added after per-post report form.
 *
 * @package AEG
 * @since   1.0.0-alpha11
 */

defined('ABSPATH') || exit;

/* M10.7-UI: Detected Entities section styles. */
echo '<style>
.aeg-entities-table { margin: 20px 0; }
.aeg-entity-link { text-decoration: none; font-weight: 500; }
.aeg-entity-link:hover { text-decoration: underline; }
.aeg-badge {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 12px;
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
}
.aeg-badge-primary { background-color: #0073aa; color: #fff; }
.aeg-badge-secondary { background-color: #f0f0f1; color: #50575e; border: 1px solid #c3c4c7; }
</style>';

/* M10.4-UI: Repair layer availability probe (deploy safety net). */
$repair_available = class_exists('\AEG\Repair\RepairUi');

echo '<div class="wrap">';
echo '<h1 class="wp-heading-inline">' . esc_html__('AEG Validator', 'aeg-ai-entity-graph') . '</h1>';
echo '<hr class="wp-header-end">';

/* M10.4-UI: post-repair notice (toast) after admin-post redirect. */
if ($repair_available) {
	echo \AEG\Repair\RepairUi::renderNotice(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RepairUi::renderNotice() builds the notice from esc_html() / esc_attr() parts.
}

/*
 * alpha26: completion notice of a bulk run — the progress script opens the
 * page with bulk=done when the last post is checked; the totals come from
 * the report just saved (same numbers as the quality control line below).
 */
if (is_array($bulk) && isset($_GET['bulk']) && 'done' === sanitize_key(wp_unslash($_GET['bulk']))) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only: picks the notice shown after a redirect.
	$aegDoneCounters = isset($bulk['counters']) && is_array($bulk['counters']) ? $bulk['counters'] : [];
	echo '<div class="notice notice-success inline" style="margin: 12px 0;"><p>' . esc_html(sprintf(
		/* translators: 1: posts checked, 2: AI-ready posts, 3: errors, 4: warnings, 5: notices. */
		__('Bulk validation finished: posts checked: %1$d, AI-ready: %2$d, errors: %3$d, warnings: %4$d, notices: %5$d. The report is below.', 'aeg-ai-entity-graph'),
		(int) ($bulk['posts_scanned'] ?? 0),
		(int) ($bulk['ai_ready_count'] ?? 0),
		(int) ($aegDoneCounters['errors'] ?? 0),
		(int) ($aegDoneCounters['warnings'] ?? 0),
		(int) ($aegDoneCounters['notices'] ?? 0)
	)) . '</p></div>';
}

/* M9.4-UI: site-level quality control block (last bulk run). */
if (is_array($bulk)) {
	$siteCounters = isset($bulk['counters']) && is_array($bulk['counters']) ? $bulk['counters'] : [];

	echo '<h2>' . esc_html__('Knowledge base quality control', 'aeg-ai-entity-graph') . '</h2>';
	echo '<p class="description">'
		. esc_html__('AI-ready is an internal AEG criterion (Overall >= 80 and 0 errors). It does not guarantee inclusion in AI search.', 'aeg-ai-entity-graph')
		. '</p>';
	echo '<p><strong>'
		. esc_html(sprintf(/* translators: 1: AI-ready posts, 2: posts scanned */ __('AI-ready: %1$d / %2$d', 'aeg-ai-entity-graph'), (int) ($bulk['ai_ready_count'] ?? 0), (int) ($bulk['posts_scanned'] ?? 0)))
		. '</strong>'
		. ' | ' . esc_html(sprintf(/* translators: %d: quality score out of 100 */ __('Quality: %d/100', 'aeg-ai-entity-graph'), (int) ($bulk['overall_avg'] ?? 0)))
		. ' | ' . esc_html(sprintf(/* translators: %d: number of errors */ __('Errors: %d', 'aeg-ai-entity-graph'), (int) ($siteCounters['errors'] ?? 0)))
		. ' | ' . esc_html(sprintf(/* translators: %d: number of warnings */ __('Warnings: %d', 'aeg-ai-entity-graph'), (int) ($siteCounters['warnings'] ?? 0)))
		. ' | ' . esc_html(sprintf(/* translators: %d: number of notices */ __('Notices: %d', 'aeg-ai-entity-graph'), (int) ($siteCounters['notices'] ?? 0)))
		. ' | ' . esc_html(sprintf(/* translators: %s: date and time the report was generated */ __('Generated: %s', 'aeg-ai-entity-graph'), (string) ($bulk['generated_at'] ?? '')))
		. '</p>';

	$tierLabels = [
		'blocking'    => __('Blocking (ERROR)', 'aeg-ai-entity-graph'),
		'recommended' => __('Recommended fix (WARNING)', 'aeg-ai-entity-graph'),
		'editorial'   => __('Editorial review (NOTICE)', 'aeg-ai-entity-graph'),
	];

	foreach ($tierLabels as $tierKey => $tierLabel) {
		$tierRows = isset($tiers[$tierKey]) && is_array($tiers[$tierKey]) ? $tiers[$tierKey] : [];
		if ($tierRows === []) {
			continue;
		}

		echo '<h3>' . esc_html($tierLabel) . ' — ' . (int) count($tierRows) . '</h3>';
		echo '<ul>';
		foreach ($tierRows as $tierRow) {
			$tierPostId = (int) ($tierRow['post_id'] ?? 0);
			$tierRules  = array_merge(
				(array) ($tierRow['error_rules'] ?? []),
				(array) ($tierRow['warning_rules'] ?? []),
				(array) ($tierRow['notice_rules'] ?? [])
			);

			echo '<li>'
				. esc_html(sprintf(/* translators: %d: post ID */ __('Post %d', 'aeg-ai-entity-graph'), $tierPostId))
				. ' — ' . (int) ($tierRow['overall'] ?? 0) . '/100'
				. ' — <code>' . esc_html(implode(', ', $tierRules)) . '</code>'
				. ' — <a href="' . esc_url((string) get_edit_post_link($tierPostId)) . '">' . esc_html__('Open', 'aeg-ai-entity-graph') . '</a>'
				. ' | <a href="' . esc_url(\AEG\Admin\ValidatorReportPage::reportUrl($tierPostId)) . '">' . esc_html__('Verify', 'aeg-ai-entity-graph') . '</a>'
				. '</li>';
		}
		echo '</ul>';
	}
}

/* Per-post report form. */
echo '<h2>' . esc_html__('Per-post report', 'aeg-ai-entity-graph') . '</h2>';
echo '<form method="get">';
echo '<input type="hidden" name="page" value="' . esc_attr(\AEG\Admin\ValidatorReportPage::PAGE_SLUG) . '" />';
\AEG\Admin\ValidatorReportPage::nonceField();
echo '<label for="report_post" style="margin-right:6px;">' . esc_html__('Post ID:', 'aeg-ai-entity-graph') . '</label>';
echo '<input type="number" id="report_post" name="report_post" min="1" value="' . esc_attr((string) $postId) . '" />';
submit_button(__('Run report', 'aeg-ai-entity-graph'), 'secondary', 'submit', false);
echo '</form>';

/* M10.9-UI: Back to editor link (when coming from post editor). */
if ($postId > 0) {
	$editUrl = get_edit_post_link($postId);
	if ($editUrl) {
		echo '<p style="margin-top: 12px;">';
		echo '<a href="' . esc_url($editUrl) . '" class="button button-small">' . esc_html__('← Back to editor', 'aeg-ai-entity-graph') . '</a>';
		echo '</p>';
	}
}

if ($report instanceof \AEG\Validator\ValidatorReport) {
	$counters = $report->counters();

	/* alpha28: a report that was not built has no status line (no "Quality 100/100"). */
	if (isset($reportFailed) && '' !== (string) $reportFailed) {
		echo '<div class="notice notice-error inline"><p>'
			. esc_html(sprintf(
				/* translators: %s: reason. */
				__('The report was not built: %s', 'aeg-ai-entity-graph'),
				(string) $reportFailed
			))
			. '</p></div>';
	} else {
	/* M9.4-UI status line: status → quality → reasons. */
	echo '<p><strong>'
		. esc_html(sprintf(
			/* translators: %s: AI-ready status (yes / no) */ __('AI-ready: %s', 'aeg-ai-entity-graph'),
			($score instanceof \AEG\Validator\ValidatorScore && $score->aiReady)
				? __('yes', 'aeg-ai-entity-graph')
				: __('no', 'aeg-ai-entity-graph')
		))
		. '</strong>'
		. ' | ' . esc_html(sprintf(/* translators: %d: quality score out of 100 */ __('Quality: %d/100', 'aeg-ai-entity-graph'), $score instanceof \AEG\Validator\ValidatorScore ? $score->overall : 0))
		. ' | ' . esc_html(sprintf(
			/* translators: 1: errors, 2: warnings, 3: notices, 4: passed checks */ __('Errors: %1$d | Warnings: %2$d | Notices: %3$d | Passed: %4$d', 'aeg-ai-entity-graph'),
			$counters['errors'],
			$counters['warnings'],
			$counters['notices'],
			$report->passedCount
		))
		. ' | ' . esc_html(sprintf(/* translators: %s: date and time the report was generated */ __('Generated: %s', 'aeg-ai-entity-graph'), $report->generatedAt))
		. '</p>';
	}

	/* M10.7-UI: Detected Entities section. */
	if ($postId > 0 && $report instanceof \AEG\Validator\ValidatorReport) {
		$linkRepo   = new \AEG\Repository\EntityLinkRepository();
		$entityRepo = new \AEG\Repository\EntityRepository();
		$links      = $linkRepo->findByPost($postId);

		$detectedEntities = [];
		foreach ($links as $link) {
			$entity = $entityRepo->findById((int) $link['entity_id']);
			if ($entity) {
				$detectedEntities[] = [
					'id'         => $entity->getId(),
					'name'       => $entity->getName(),
					'type'       => $entity->getType(),
					'context'    => $link['context'] ?? 'mentions',
					'confidence' => (float) ($link['confidence'] ?? 1.0),
					'status'     => $entity->getStatus(),
				];
			}
		}

		// Sort: 'about' first, then alphabetically by name
		usort($detectedEntities, function ($a, $b) {
			if ($a['context'] === $b['context']) {
				return strcmp($a['name'], $b['name']);
			}
			return $a['context'] === 'about' ? -1 : 1;
		});

		echo '<h3>' . esc_html__('Detected Entities', 'aeg-ai-entity-graph') . '</h3>';

		if (empty($detectedEntities)) {
			echo '<div class="notice notice-info inline" style="margin-top:12px;"><p>'
				. esc_html__('No entities were detected in this post. Check the text or add variants to AEG → Dictionary.', 'aeg-ai-entity-graph')
				. '</p></div>';
		} else {
			echo '<table class="widefat striped aeg-entities-table">';
			echo '<thead><tr>'
				. '<th style="width: 40%;">' . esc_html__('Entity Name', 'aeg-ai-entity-graph') . '</th>'
				. '<th style="width: 15%;">' . esc_html__('Type', 'aeg-ai-entity-graph') . '</th>'
				. '<th style="width: 15%;">' . esc_html__('Context', 'aeg-ai-entity-graph') . '</th>'
				. '<th style="width: 15%;">' . esc_html__('Confidence', 'aeg-ai-entity-graph') . '</th>'
				. '<th style="width: 15%;">' . esc_html__('Status', 'aeg-ai-entity-graph') . '</th>'
				. '</tr></thead><tbody>';

			foreach ($detectedEntities as $ent) {
				$edit_url    = admin_url('admin.php?page=aeg-entities&action=edit&id=' . $ent['id']);
				$badge_class = $ent['context'] === 'about' ? 'aeg-badge-primary' : 'aeg-badge-secondary';

				echo '<tr>'
					. '<td><a href="' . esc_url($edit_url) . '" class="aeg-entity-link">' . esc_html($ent['name']) . '</a></td>'
					. '<td>' . esc_html($ent['type']) . '</td>'
					. '<td><span class="aeg-badge ' . esc_attr($badge_class) . '">' . esc_html(ucfirst($ent['context'])) . '</span></td>'
					. '<td>' . esc_html(number_format($ent['confidence'], 2)) . '</td>'
					. '<td>' . esc_html(\AEG\Entity\EntityService::statusLabel((string) $ent['status'])) . '</td>'
					. '</tr>';
			}

			echo '</tbody></table>';
		}
	}

	/* M10.5-UI: "What was checked" tranche (passed rules, tech leg). */
	$passed_rules = method_exists($report, 'getPassedRules') ? $report->getPassedRules() : [];
	if ([] !== $passed_rules) {
		echo '<h3>' . esc_html(sprintf(/* translators: %d: number of passed checks */ __('What was checked: %d', 'aeg-ai-entity-graph'), count($passed_rules))) . '</h3>';
		echo '<table class="widefat striped">';
		echo '<thead><tr>'
			. '<th>' . esc_html__('Rule ID', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Dimension', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Evidence', 'aeg-ai-entity-graph') . '</th>'
			. '</tr></thead><tbody>';
		foreach ($passed_rules as $passed) {
			echo '<tr>'
				. '<td><code>' . esc_html((string) ($passed['rule_id'] ?? '')) . '</code> ✅</td>'
				. '<td>' . esc_html((string) ($passed['dimension'] ?? '')) . '</td>'
				. '<td>' . esc_html((string) ($passed['evidence'] ?? '')) . '</td>'
				. '</tr>';
		}
		echo '</tbody></table>';
	}

	/* M10.4.3-UI: findings table, or a positive empty-state notice. */
	if ($report->diagnostics === []) {
		if ($report->passedCount > 0) {
			echo '<div class="notice notice-success inline" style="margin-top:12px;"><p>'
				. esc_html__('No problems detected: all executed rules passed. See the "What was checked" list above for evidence.', 'aeg-ai-entity-graph')
				. '</p></div>';
		} else {
			echo '<div class="notice notice-info inline" style="margin-top:12px;"><p>'
				. esc_html__('No diagnostics recorded for this post (no rules were executed).', 'aeg-ai-entity-graph')
				. '</p></div>';
		}
	} else {
		echo '<table class="widefat striped">';
		echo '<thead><tr>'
			. '<th>' . esc_html__('Rule ID', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Severity', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Dimension', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Source', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Message', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Ref', 'aeg-ai-entity-graph') . '</th>'
			. ($repair_available ? '<th>' . esc_html__('Repair', 'aeg-ai-entity-graph') . '</th>' : '')
			. '</tr></thead><tbody>';

		foreach ($report->diagnostics as $diagnostic) {
			echo '<tr>'
				. '<td><code>' . esc_html($diagnostic['rule_id']) . '</code></td>'
				. '<td>' . esc_html($diagnostic['severity']) . '</td>'
				. '<td>' . esc_html($diagnostic['dimension']) . '</td>'
				. '<td>' . esc_html($diagnostic['source']) . '</td>'
				. '<td>' . esc_html($diagnostic['message']) . '</td>'
				. '<td>' . esc_html((string) $diagnostic['ref']) . '</td>'
				. ($repair_available ? '<td>' . \AEG\Repair\RepairUi::renderCell($diagnostic, $report->postId) . '</td>' : '') // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RepairUi::renderCell() builds the form from esc_html() / esc_attr() / esc_url() parts.
				. '</tr>';
		}
		echo '</tbody></table>';
	}
}

/* M9.4 bulk section (compact table: Error rules column hidden at zero errors). */
echo '<h2>' . esc_html__('Bulk validation', 'aeg-ai-entity-graph') . '</h2>';

/*
 * alpha24: step-by-step run. While a run exists, the progress box
 * replaces the start button; the page script validates the posts in
 * short admin-ajax steps (no web server timeout on large sites).
 */
$aegBulkProgress = method_exists('\AEG\Admin\ValidatorReportPage', 'bulkProgress')
	? \AEG\Admin\ValidatorReportPage::bulkProgress()
	: null;
$aegBulkRun = is_array($aegBulkProgress) ? $aegBulkProgress['run'] : null;

if (isset($_GET['bulk']) && 'cancelled' === sanitize_key(wp_unslash($_GET['bulk'])) && null === $aegBulkRun) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only: picks the notice shown after a redirect.
	echo '<div class="notice notice-info inline"><p>' . esc_html__('The bulk check was cancelled. The previous report, if any, is kept.', 'aeg-ai-entity-graph') . '</p></div>';
}

if (null === $aegBulkRun) {
	echo '<form method="post">';
	\AEG\Admin\ValidatorReportPage::bulkNonceField();
	submit_button(__('Run bulk validation (published posts)', 'aeg-ai-entity-graph'), 'secondary', 'aeg_run_bulk', false);
	echo '</form>';
	echo '<p class="description">' . esc_html__('The posts are checked in portions while this page is open; on a large site this takes a while.', 'aeg-ai-entity-graph') . '</p>';
} else {
	$aegTexts = [
		'count'   => /* translators: 1: posts checked, 2: posts in total */ __('Checked: %1$d of %2$d posts', 'aeg-ai-entity-graph'),
		'running' => __('The check runs in portions while this page is open. If you close the page, the check stops and continues from the same post next time.', 'aeg-ai-entity-graph'),
		'paused'  => __('Paused. Press Continue to go on from the same post.', 'aeg-ai-entity-graph'),
		'busy'    => __('Another tab is running this check; waiting…', 'aeg-ai-entity-graph'),
		'retry'   => __('Connection problem; trying again in a few seconds…', 'aeg-ai-entity-graph'),
		'failed'  => __('The check stopped after several failed attempts. Press Continue to try again.', 'aeg-ai-entity-graph'),
		'done'    => __('Done. Loading the report…', 'aeg-ai-entity-graph'),
	];
	echo '<div id="aeg-bulk-progress" class="notice notice-info inline" style="padding: 8px 12px;"'
		. ' data-nonce="' . esc_attr($aegBulkProgress['nonce']) . '"'
		. ' data-ajax="' . esc_url($aegBulkProgress['ajax_url']) . '"'
		. ' data-done="' . esc_url($aegBulkProgress['done_url']) . '"'
		. ' data-autostart="' . ($aegBulkProgress['autostart'] ? '1' : '0') . '"'
		. ' data-texts="' . esc_attr((string) wp_json_encode($aegTexts)) . '">';
	echo '<p><strong id="aeg-bulk-count">' . esc_html(sprintf($aegTexts['count'], (int) $aegBulkRun['scanned'], (int) $aegBulkRun['total'])) . '</strong></p>';
	echo '<progress id="aeg-bulk-bar" max="' . esc_attr((string) max(1, (int) $aegBulkRun['total'])) . '" value="' . (int) $aegBulkRun['scanned'] . '" style="width: 100%; height: 18px;"></progress>';
	echo '<p id="aeg-bulk-status">' . esc_html($aegBulkProgress['autostart'] ? $aegTexts['running'] : $aegTexts['paused']) . '</p>';
	echo '<p>'
		. '<button type="button" class="button" id="aeg-bulk-pause"' . ($aegBulkProgress['autostart'] ? '' : ' style="display: none;"') . '>' . esc_html__('Pause', 'aeg-ai-entity-graph') . '</button> '
		. '<button type="button" class="button button-primary" id="aeg-bulk-resume"' . ($aegBulkProgress['autostart'] ? ' style="display: none;"' : '') . '>' . esc_html__('Continue', 'aeg-ai-entity-graph') . '</button> ';
	echo '</p>';
	echo '<form method="post" style="margin: 0 0 8px;">';
	\AEG\Admin\ValidatorReportPage::bulkNonceField();
	echo '<button type="submit" class="button-link button-link-delete" name="aeg_cancel_bulk" value="1">' . esc_html__('Cancel the check', 'aeg-ai-entity-graph') . '</button>';
	echo '</form>';
	echo '</div>';
	?>
<script>
(function () {
	var box = document.getElementById('aeg-bulk-progress');
	if (!box || !window.fetch) { return; }
	var texts = JSON.parse(box.getAttribute('data-texts'));
	var count = document.getElementById('aeg-bulk-count');
	var bar = document.getElementById('aeg-bulk-bar');
	var status = document.getElementById('aeg-bulk-status');
	var pauseBtn = document.getElementById('aeg-bulk-pause');
	var resumeBtn = document.getElementById('aeg-bulk-resume');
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
		status.textContent = message;
		if (!on && timer) { clearTimeout(timer); timer = null; }
	}
	function later(ms) { timer = setTimeout(step, ms); }
	function step() {
		timer = null;
		if (!running) { return; }
		var body = new FormData();
		body.append('action', 'aeg_bulk_step');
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
				if (data.status === 'busy') { status.textContent = texts.busy; later(5000); return; }
				status.textContent = texts.running;
				later(300);
			})
			.catch(function () {
				if (!running) { return; }
				failures++;
				if (failures >= 5) { setRunning(false, texts.failed); return; }
				status.textContent = texts.retry;
				later(10000);
			});
	}

	pauseBtn.addEventListener('click', function () { setRunning(false, texts.paused); });
	resumeBtn.addEventListener('click', function () { failures = 0; setRunning(true, texts.running); step(); });

	if (box.getAttribute('data-autostart') === '1') { setRunning(true, texts.running); step(); }
})();
</script>
	<?php
}

if (is_array($bulk)) {
	$bulkCounters = isset($bulk['counters']) && is_array($bulk['counters']) ? $bulk['counters'] : [];
	$showErrors   = ((int) ($bulkCounters['errors'] ?? 0)) > 0;
	$bulkPosts    = isset($bulk['posts']) && is_array($bulk['posts']) ? $bulk['posts'] : [];

	if ($bulkPosts !== []) {
		echo '<table class="widefat striped">';
		echo '<thead><tr>'
			. '<th>' . esc_html__('Post ID', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Overall', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('ai_ready', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Errors', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Warnings', 'aeg-ai-entity-graph') . '</th>'
			. '<th>' . esc_html__('Notices', 'aeg-ai-entity-graph') . '</th>'
			. ($showErrors ? '<th>' . esc_html__('Error rules', 'aeg-ai-entity-graph') . '</th>' : '')
			. '<th>' . esc_html__('Actions', 'aeg-ai-entity-graph') . '</th>'
			. '</tr></thead><tbody>';

		foreach ($bulkPosts as $row) {
			$rowPostId = (int) ($row['post_id'] ?? 0);
			echo '<tr>'
				. '<td>' . (int) $rowPostId . '</td>'
				. '<td>' . (int) ($row['overall'] ?? 0) . '</td>'
				. '<td>' . esc_html(empty($row['ai_ready']) ? __('no', 'aeg-ai-entity-graph') : __('yes', 'aeg-ai-entity-graph')) . '</td>'
				. '<td>' . (int) ($row['errors'] ?? 0) . '</td>'
				. '<td>' . (int) ($row['warnings'] ?? 0) . '</td>'
				. '<td>' . (int) ($row['notices'] ?? 0) . '</td>'
				. ($showErrors ? '<td><code>' . esc_html(implode(', ', (array) ($row['error_rules'] ?? []))) . '</code></td>' : '')
				. '<td><a href="' . esc_url((string) get_edit_post_link($rowPostId)) . '">' . esc_html__('Open', 'aeg-ai-entity-graph') . '</a>'
				. ' | <a href="' . esc_url(\AEG\Admin\ValidatorReportPage::reportUrl($rowPostId)) . '">' . esc_html__('Verify', 'aeg-ai-entity-graph') . '</a></td>'
				. '</tr>';
		}
		echo '</tbody></table>';
	}
}

echo '</div>';