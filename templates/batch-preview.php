<?php
/**
 * AEG Batch Repair preview template (presentation only; M10.4.4).
 *
 * Variables provided by BatchRepairPage::render():
 *   array  $plan      Stored plan projection (batch_id, counters, items).
 *   string $cancelUrl Return URL (batch page default mode).
 *   bool   $locked    Whether a batch run holds the site lock.
 *
 * IMPORTANT: executes in the GLOBAL namespace: every class reference
 * MUST be fully qualified.
 *
 * @package AEG
 * @since   1.0.0-alpha15
 */

defined('ABSPATH') || exit;

$counters = isset($plan['counters']) && is_array($plan['counters']) ? $plan['counters'] : [];
$items    = isset($plan['items']) && is_array($plan['items']) ? $plan['items'] : [];

echo '<div class="wrap">';
echo '<h1 class="wp-heading-inline">' . esc_html__('AEG Batch Repair — preview', 'aeg-ai-entity-graph') . '</h1>';
echo '<hr class="wp-header-end">';

echo '<p><strong>'
	. esc_html(sprintf(
		/* translators: 1: posts, 2: rules, 3: proposed changes. */
		__('Posts: %1$d | Rules: %2$d | Proposed changes: %3$d', 'aeg-ai-entity-graph'),
		(int) ($counters['posts'] ?? 0),
		(int) ($counters['rules'] ?? 0),
		(int) ($counters['changes'] ?? 0)
	))
	. '</strong> | batch <code>' . esc_html((string) ($plan['batch_id'] ?? '')) . '</code></p>';

echo '<p class="description">' . esc_html__(
	'The plan is informational: confirming re-proposes from the current state and applies only auto-class repairs that still exist at that moment.',
	'aeg-ai-entity-graph'
) . '</p>';

if ($locked) {
	echo '<div class="notice notice-warning inline"><p>' . esc_html__(
		'Another batch run is in progress; confirmation will be rejected until the lock expires.',
		'aeg-ai-entity-graph'
	) . '</p></div>';
}

if ([] === $items) {
	echo '<div class="notice notice-info inline"><p>' . esc_html__(
		'No auto-class repairs proposed.',
		'aeg-ai-entity-graph'
	) . '</p></div>';
} else {
	echo '<table class="widefat striped">';
	echo '<thead><tr>'
		. '<th>' . esc_html__('Post', 'aeg-ai-entity-graph') . '</th>'
		. '<th>' . esc_html__('Rule ID', 'aeg-ai-entity-graph') . '</th>'
		. '<th>' . esc_html__('Proposed change', 'aeg-ai-entity-graph') . '</th>'
		. '</tr></thead><tbody>';

	foreach ($items as $item) {
		echo '<tr>'
			. '<td>' . (int) ($item['post_id'] ?? 0) . ' — ' . esc_html((string) ($item['post_title'] ?? '')) . '</td>'
			. '<td><code>' . esc_html((string) ($item['rule_id'] ?? '')) . '</code></td>'
			. '<td>' . wp_kses_post((string) ($item['preview'] ?? '')) . '</td>'
			. '</tr>';
	}

	echo '</tbody></table>';

	echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:12px;">';
	echo '<input type="hidden" name="action" value="' . esc_attr(\AEG\Admin\BatchActionHandler::ACTION_APPLY) . '" />';
	wp_nonce_field('aeg_batch_apply');
	submit_button(__('Confirm and apply all', 'aeg-ai-entity-graph'), 'primary', 'submit', false);
	echo '</form>';
}

echo '<p><a href="' . esc_url($cancelUrl) . '">' . esc_html__('Cancel', 'aeg-ai-entity-graph') . '</a></p>';
echo '</div>';