<?php
/**
 * Template: batch repair run in progress (1.0.0-beta1).
 *
 * The dry-run and the apply are handled in short admin-ajax steps
 * (BatchActionHandler::ajaxStep) so a large site no longer runs into the
 * web server timeout (gusar.by: nginx 504). Same pattern as the bulk
 * validation progress box (templates/validator-report.php).
 *
 * Variables:
 *   array  $run       Progress (BatchRepairService::runProgress()).
 *   bool   $autostart Start the steps when the page opens.
 *
 * @package AEG
 */

if (! defined('ABSPATH')) {
	exit;
}

$aegApply = \AEG\Repair\Batch\BatchRepairService::MODE_APPLY === $run['mode'];
$aegTexts = [
	'count'   => $aegApply
		/* translators: 1: posts handled, 2: published posts. */
		? __('Apply: %1$d of %2$d posts handled', 'aeg-ai-entity-graph')
		/* translators: 1: posts checked, 2: published posts. */
		: __('Dry-run: %1$d of %2$d posts checked', 'aeg-ai-entity-graph'),
	'running' => __('The run goes in portions while this page is open. If you close the page, it stops and continues from the same post next time.', 'aeg-ai-entity-graph'),
	'paused'  => __('Paused. Press Continue to go on from the same post.', 'aeg-ai-entity-graph'),
	'busy'    => __('Another tab is running this step; waiting…', 'aeg-ai-entity-graph'),
	'retry'   => __('Connection problem; trying again in a few seconds…', 'aeg-ai-entity-graph'),
	'failed'  => __('The run stopped after several failed attempts. Press Continue to try again.', 'aeg-ai-entity-graph'),
	'done'    => __('Done. Loading the result…', 'aeg-ai-entity-graph'),
];

echo '<div class="wrap">';
echo '<h1 class="wp-heading-inline">' . esc_html__('AEG Batch Repair', 'aeg-ai-entity-graph') . '</h1>';
echo '<hr class="wp-header-end">';

if ($aegApply) {
	echo '<div class="notice notice-warning inline"><p>' . esc_html__(
		'Apply is running: every post is re-checked and its auto-class repairs are applied at its step. What is already applied can be rolled back on the result page, even if the run is cancelled.',
		'aeg-ai-entity-graph'
	) . '</p></div>';
}

echo '<div id="aeg-batch-progress" class="notice notice-info inline" style="padding: 8px 12px;"'
	. ' data-nonce="' . esc_attr(wp_create_nonce(\AEG\Admin\BatchActionHandler::NONCE_STEP)) . '"'
	. ' data-ajax="' . esc_url(admin_url('admin-ajax.php')) . '"'
	. ' data-action="' . esc_attr(\AEG\Admin\BatchActionHandler::AJAX_STEP) . '"'
	. ' data-autostart="' . ($autostart ? '1' : '0') . '"'
	. ' data-texts="' . esc_attr((string) wp_json_encode($aegTexts)) . '">';
echo '<p><strong id="aeg-batch-count">' . esc_html(sprintf($aegTexts['count'], (int) $run['scanned'], (int) $run['total'])) . '</strong></p>';
echo '<progress id="aeg-batch-bar" max="' . esc_attr((string) max(1, (int) $run['total'])) . '" value="' . (int) $run['scanned'] . '" style="width: 100%; height: 18px;"></progress>';
echo '<p id="aeg-batch-status">' . esc_html($autostart ? $aegTexts['running'] : $aegTexts['paused']) . '</p>';
echo '<p>'
	. '<button type="button" class="button" id="aeg-batch-pause"' . ($autostart ? '' : ' style="display: none;"') . '>' . esc_html__('Pause', 'aeg-ai-entity-graph') . '</button> '
	. '<button type="button" class="button button-primary" id="aeg-batch-resume"' . ($autostart ? ' style="display: none;"' : '') . '>' . esc_html__('Continue', 'aeg-ai-entity-graph') . '</button>'
	. '</p>';
echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin: 0 0 8px;">';
echo '<input type="hidden" name="action" value="' . esc_attr(\AEG\Admin\BatchActionHandler::ACTION_CANCEL) . '" />';
wp_nonce_field('aeg_batch_cancel');
echo '<button type="submit" class="button-link button-link-delete">' . esc_html__('Cancel the run', 'aeg-ai-entity-graph') . '</button>';
echo '</form>';
echo '</div>';
echo '</div>';
?>
<script>
(function () {
	var box = document.getElementById('aeg-batch-progress');
	if (!box || !window.fetch) { return; }
	var texts = JSON.parse(box.getAttribute('data-texts'));
	var count = document.getElementById('aeg-batch-count');
	var bar = document.getElementById('aeg-batch-bar');
	var status = document.getElementById('aeg-batch-status');
	var pauseBtn = document.getElementById('aeg-batch-pause');
	var resumeBtn = document.getElementById('aeg-batch-resume');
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
		body.append('action', box.getAttribute('data-action'));
		body.append('nonce', box.getAttribute('data-nonce'));
		fetch(box.getAttribute('data-ajax'), { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) { return response.json(); })
			.then(function (result) {
				if (!result || !result.success || !result.data) { throw new Error('bad response'); }
				var data = result.data;
				failures = 0;
				show(data.scanned, data.total);
				if ((data.status === 'done' || data.status === 'none') && data.url) {
					setRunning(false, texts.done);
					resumeBtn.style.display = 'none';
					window.location.href = data.url;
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
