<?php
/**
 * AEG Batch Repair admin page (M10.4.4).
 *
 * Presentation controller with three modes:
 * - default: intro + dry-run button;
 * - preview: stored plan table + confirm form (trust chain step 2);
 * - result:  last batch summary + rollback form.
 *
 * Business logic lives in BatchRepairService; this class only reads
 * request params, enforces capability and includes templates
 * (ARCHITECTURE §4.2: admin UI contains no business logic).
 *
 * @package AEG\Admin
 * @since   1.0.0-alpha15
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

use AEG\Repair\Batch\BatchRepairService;

final class BatchRepairPage
{
	/** Admin page slug (submenu under AEG). */
	public const PAGE_SLUG = 'aeg-batch-repair';

	/**
	 * Render the page for the requested mode.
	 *
	 * @return void
	 */
	public static function render(): void
	{
		if (! current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'aeg-ai-entity-graph'));
		}

		$mode     = isset($_GET['mode']) && is_string($_GET['mode']) ? sanitize_key(wp_unslash($_GET['mode'])) : 'default';
		$status   = isset($_GET['aeg_batch_status']) && is_string($_GET['aeg_batch_status']) ? sanitize_key(wp_unslash($_GET['aeg_batch_status'])) : '';
		$counters = [
			'applied' => isset($_GET['applied']) && is_scalar($_GET['applied']) ? absint(wp_unslash($_GET['applied'])) : 0,
			'skipped' => isset($_GET['skipped']) && is_scalar($_GET['skipped']) ? absint(wp_unslash($_GET['skipped'])) : 0,
			'failed'  => isset($_GET['failed']) && is_scalar($_GET['failed']) ? absint(wp_unslash($_GET['failed'])) : 0,
			'rolled'  => isset($_GET['rolled']) && is_scalar($_GET['rolled']) ? absint(wp_unslash($_GET['rolled'])) : 0,
		];

		$locked    = BatchRepairService::isLocked();
		$cancelUrl = admin_url('admin.php?page=' . self::PAGE_SLUG);

		self::renderStatusNotice($status, $counters);

		/*
		 * 1.0.0-beta1: while a step-by-step run exists, the progress box
		 * replaces every mode (the run continues from the same post).
		 */
		$current = BatchRepairService::currentRun();
		if (null !== $current) {
			$run       = BatchRepairService::runProgress($current, 'running');
			$autostart = 'run' === $mode && isset($_GET['autostart']) && is_string($_GET['autostart'])
				&& '1' === sanitize_key(wp_unslash($_GET['autostart']));
			include AEG_PLUGIN_PATH . 'templates/batch-progress.php';
			return;
		}

		if ('preview' === $mode) {
			$batchId = isset($_GET['batch']) && is_string($_GET['batch']) ? sanitize_text_field(wp_unslash($_GET['batch'])) : '';
			$stored  = get_transient(BatchActionHandler::PLAN_TRANSIENT_PREFIX . $batchId);
			$plan    = is_array($stored) ? $stored : null;

			if (null === $plan) {
				self::renderStatusNotice('expired', $counters);
				self::renderIntro($locked);
				return;
			}

			include AEG_PLUGIN_PATH . 'templates/batch-preview.php';
			return;
		}

		if ('result' === $mode) {
			$summary = (new BatchRepairService())->getLastSummary();
			include AEG_PLUGIN_PATH . 'templates/batch-result.php';
			return;
		}

		self::renderIntro($locked);
	}

	/**
	 * Render the intro block with the dry-run form.
	 *
	 * @param bool $locked Whether a batch run holds the site lock.
	 *
	 * @return void
	 */
	private static function renderIntro(bool $locked): void
	{
		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__('AEG Batch Repair', 'aeg-ai-entity-graph') . '</h1>';
		echo '<hr class="wp-header-end">';

		echo '<p>' . esc_html__(
			'Batch repair applies auto-class repair strategies (Repair Class: auto) to all published posts. Assisted rules keep the per-post Preview → Confirm chain; manual rules stay editorial and are never touched here.',
			'aeg-ai-entity-graph'
		) . '</p>';

		if ($locked) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__(
				'Another batch run is in progress (site lock active). Wait for the lock to expire before starting a new run.',
				'aeg-ai-entity-graph'
			) . '</p></div>';
		}

		self::renderAutoRules();

		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr(BatchActionHandler::ACTION_PREVIEW) . '" />';
		wp_nonce_field('aeg_batch_preview');
		submit_button(__('Run dry-run', 'aeg-ai-entity-graph'), 'secondary', 'submit', false);
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Render the rules with automatic repair and their state (1.0.0-beta1),
	 * so "nothing to apply" is read correctly: with no usable rule a dry-run
	 * can propose nothing on any site.
	 *
	 * @return void
	 */
	private static function renderAutoRules(): void
	{
		$rules  = BatchRepairService::autoRules();
		$states = [
			'ready'       => __('ready: the dry-run proposes it where the check fails', 'aeg-ai-entity-graph'),
			'no_check'    => __('the check is not implemented yet, so the rule never reports a problem', 'aeg-ai-entity-graph'),
			'no_strategy' => __('no automatic repair strategy yet: the rule is repaired by hand', 'aeg-ai-entity-graph'),
			'inactive'    => __('the rule is not active', 'aeg-ai-entity-graph'),
		];

		echo '<h2>' . esc_html__('Rules with automatic repair', 'aeg-ai-entity-graph') . '</h2>';
		echo '<ul style="list-style: disc; margin-left: 20px;">';
		foreach ($rules as $rule) {
			echo '<li><code>' . esc_html($rule['rule_id']) . '</code> ' . esc_html($rule['name']) . ' — '
				. esc_html($states[ $rule['state'] ] ?? $rule['state']) . '</li>';
		}
		echo '</ul>';

		$ready = array_filter($rules, static fn (array $rule): bool => 'ready' === $rule['state']);
		if ([] === $ready) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__(
				'At the moment no rule can be applied by batch repair, so a dry-run ends with "nothing to apply" on any site. This is expected and does not mean that the posts have no problems: semi-automatic and manual repairs are offered per post in the Validator report.',
				'aeg-ai-entity-graph'
			) . '</p></div>';
		}
	}

	/**
	 * Render the redirect status notice (toast) for batch actions.
	 *
	 * @param string              $status   Status key from redirect params.
	 * @param array<string,int>   $counters applied / skipped / failed / rolled.
	 *
	 * @return void
	 */
	private static function renderStatusNotice(string $status, array $counters): void
	{
		if ('' === $status) {
			return;
		}

		$class   = 'notice-info';
		$message = '';

		switch ($status) {
			case 'applied':
				$class   = 'notice-success';
				$message = sprintf(
					/* translators: 1: applied, 2: skipped, 3: failed. */
					__('Batch repair applied: %1$d applied, %2$d skipped, %3$d failed.', 'aeg-ai-entity-graph'),
					(int) $counters['applied'],
					(int) $counters['skipped'],
					(int) $counters['failed']
				);
				break;
			case 'rolled':
				$class   = 'notice-success';
				$message = sprintf(
					/* translators: 1: rolled back, 2: failed. */
					__('Batch rollback finished: %1$d restored, %2$d failed.', 'aeg-ai-entity-graph'),
					(int) $counters['rolled'],
					(int) $counters['failed']
				);
				break;
			case 'locked':
				$class   = 'notice-warning';
				$message = __('Another batch run is in progress; this request was rejected.', 'aeg-ai-entity-graph');
				break;
			case 'empty':
				$message = __('No auto-class repairs proposed: nothing to apply.', 'aeg-ai-entity-graph');
				break;
			case 'cancelled':
				$message = __('The run was cancelled. Repairs already applied stay in the last batch and can be rolled back on the result page.', 'aeg-ai-entity-graph');
				break;
			case 'expired':
				$class   = 'notice-warning';
				$message = __('Preview plan expired or not found; run a new dry-run.', 'aeg-ai-entity-graph');
				break;
			case 'denied':
				$class   = 'notice-error';
				$message = __('Batch request denied: capability or nonce verification failed.', 'aeg-ai-entity-graph');
				break;
		}

		if ('' !== $message) {
			echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
		}
	}
}