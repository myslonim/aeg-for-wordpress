<?php
/**
 * AEG Batch Repair result template (presentation only; M10.4.4).
 *
 * Variables provided by BatchRepairPage::render():
 *   array<string,mixed>|null $summary   Last-batch summary (option aeg_batch_last).
 *   array<string,int>        $counters  Redirect counters (applied/skipped/failed/rolled).
 *   string                   $status    Redirect status key.
 *   string                   $cancelUrl Return URL (batch page default mode).
 *
 * IMPORTANT: executes in the GLOBAL namespace: every class reference
 * MUST be fully qualified.
 *
 * @package AEG
 * @since   1.0.0-alpha15
 */

defined('ABSPATH') || exit;

echo '<div class="wrap">';
echo '<h1 class="wp-heading-inline">' . esc_html__('AEG Batch Repair — result', 'aeg-ai-entity-graph') . '</h1>';
echo '<hr class="wp-header-end">';

if (! is_array($summary)) {
	echo '<div class="notice notice-info inline"><p>' . esc_html__(
		'No batch history yet: run a dry-run first.',
		'aeg-ai-entity-graph'
	) . '</p></div>';
	echo '<p><a href="' . esc_url($cancelUrl) . '">' . esc_html__('Back to Batch Repair', 'aeg-ai-entity-graph') . '</a></p>';
	echo '</div>';
	return;
}

$batchId = (string) ($summary['batch_id'] ?? '');
$details = isset($summary['details']) && is_array($summary['details']) ? $summary['details'] : [];

echo '<p><strong>'
	. esc_html(sprintf(
		/* translators: 1: applied, 2: skipped, 3: failed. */
		__('Last batch: %1$d applied, %2$d skipped, %3$d failed.', 'aeg-ai-entity-graph'),
		(int) ($summary['applied'] ?? 0),
		(int) ($summary['skipped'] ?? 0),
		(int) ($summary['failed'] ?? 0)
	))
	. '</strong> | batch <code>' . esc_html($batchId) . '</code></p>';

if ([] !== $details) {
	echo '<table class="widefat striped">';
	echo '<thead><tr>'
		. '<th>' . esc_html__('Post', 'aeg-ai-entity-graph') . '</th>'
		. '<th>' . esc_html__('Rule ID', 'aeg-ai-entity-graph') . '</th>'
		. '<th>' . esc_html__('Status', 'aeg-ai-entity-graph') . '</th>'
		. '<th>' . esc_html__('Message', 'aeg-ai-entity-graph') . '</th>'
		. '</tr></thead><tbody>';

	foreach ($details as $detail) {
		echo '<tr>'
			. '<td>' . (int) ($detail['post_id'] ?? 0) . '</td>'
			. '<td><code>' . esc_html((string) ($detail['rule_id'] ?? '')) . '</code></td>'
			. '<td>' . esc_html(\AEG\Repair\RepairResult::statusLabel((string) ($detail['status'] ?? ''))) . '</td>'
			. '<td>' . esc_html((string) ($detail['message'] ?? '')) . '</td>'
			. '</tr>';
	}

	echo '</tbody></table>';
}

if ((int) ($summary['applied'] ?? 0) > 0 && '' !== $batchId) {
	echo '<h2>' . esc_html__('Rollback', 'aeg-ai-entity-graph') . '</h2>';
	echo '<p class="description">' . esc_html__(
		'Rollback restores post content via the revisions created by the batch update and restores post meta from the before-snapshot. Only the last batch can be rolled back (v1).',
		'aeg-ai-entity-graph'
	) . '</p>';

	echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
	echo '<input type="hidden" name="action" value="' . esc_attr(\AEG\Admin\BatchActionHandler::ACTION_ROLLBACK) . '" />';
	echo '<input type="hidden" name="batch_id" value="' . esc_attr($batchId) . '" />';
	wp_nonce_field('aeg_batch_rollback_' . $batchId);
	submit_button(__('Rollback this batch', 'aeg-ai-entity-graph'), 'secondary', 'submit', false);
	echo '</form>';
}

echo '<p><a href="' . esc_url($cancelUrl) . '">' . esc_html__('Back to Batch Repair', 'aeg-ai-entity-graph') . '</a></p>';
echo '</div>';