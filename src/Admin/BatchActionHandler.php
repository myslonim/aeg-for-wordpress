<?php
/**
 * Admin-post handler for batch repair actions (M10.4.4).
 *
 * Actions:
 * - aeg_batch_preview:  start a step-by-step dry-run (1.0.0-beta1) and
 *                       redirect to the progress mode; at the end the plan
 *                       is stored in a transient (TTL 10 min) and the page
 *                       goes to the preview mode;
 * - aeg_batch_apply:    start a step-by-step apply under the site lock:
 *                       every post is re-proposed FRESH at its step (stored
 *                       plan is informational only), the last-batch summary
 *                       is written after every step; at the end — result;
 * - aeg_batch_cancel:   drop the run in progress (an apply keeps what it
 *                       applied, rollback stays available);
 * - aeg_batch_rollback: restore the last batch by batch_id.
 * - wp_ajax_aeg_batch_step: one step of the run (JSON progress).
 *
 * 1.0.0-beta1: the dry-run and the apply no longer validate every post in
 * one request (gusar.by: nginx 504 on the dry-run).
 *
 * All actions require manage_options + nonce (PRG redirects only).
 *
 * @package AEG\Admin
 * @since   1.0.0-alpha15
 */

declare(strict_types=1);

namespace AEG\Admin;

use AEG\Repair\Batch\BatchRepairService;
use AEG\Support\Logger;

final class BatchActionHandler
{
	/** admin-post action: dry-run + preview. */
	public const ACTION_PREVIEW = 'aeg_batch_preview';

	/** admin-post action: apply the fresh plan. */
	public const ACTION_APPLY = 'aeg_batch_apply';

	/** admin-post action: cancel the run in progress. */
	public const ACTION_CANCEL = 'aeg_batch_cancel';

	/** admin-ajax action: one step of the run. */
	public const AJAX_STEP = 'aeg_batch_step';

	/** Nonce action of a run step. */
	public const NONCE_STEP = 'aeg_batch_step';

	/** admin-post action: rollback the last batch. */
	public const ACTION_ROLLBACK = 'aeg_batch_rollback';

	/** Transient key prefix for stored preview plans. */
	public const PLAN_TRANSIENT_PREFIX = 'aeg_batch_plan_';

	/** Preview plan TTL in seconds. */
	public const PLAN_TTL = 600;

	/**
	 * Register admin-post hooks.
	 *
	 * @return void
	 */
	public function register(): void
	{
		add_action('admin_post_' . self::ACTION_PREVIEW, [ $this, 'handlePreview' ]);
		add_action('admin_post_' . self::ACTION_APPLY, [ $this, 'handleApply' ]);
		add_action('admin_post_' . self::ACTION_ROLLBACK, [ $this, 'handleRollback' ]);
		add_action('admin_post_' . self::ACTION_CANCEL, [ $this, 'handleCancel' ]);
		add_action('wp_ajax_' . self::AJAX_STEP, [ $this, 'ajaxStep' ]);
	}

	/**
	 * Start a step-by-step dry-run, redirect to the progress mode.
	 *
	 * @return void
	 */
	public function handlePreview(): void
	{
		$this->startAndRedirect('aeg_batch_preview', BatchRepairService::MODE_PREVIEW);
	}

	/**
	 * Start a step-by-step apply under the site lock, redirect to the
	 * progress mode. The stored preview plan is NOT executed: content may
	 * have changed between preview and confirm, so every post is
	 * re-proposed from its current state at its step (trust chain
	 * invariant).
	 *
	 * @return void
	 */
	public function handleApply(): void
	{
		$this->startAndRedirect('aeg_batch_apply', BatchRepairService::MODE_APPLY);
	}

	/**
	 * Cancel the run in progress.
	 *
	 * @return void
	 */
	public function handleCancel(): void
	{
		$redirect = admin_url('admin.php?page=' . BatchRepairPage::PAGE_SLUG);

		if (! $this->verify('aeg_batch_cancel')) {
			wp_safe_redirect(add_query_arg('aeg_batch_status', 'denied', $redirect));
			exit;
		}

		BatchRepairService::cancelRun();
		wp_safe_redirect(add_query_arg('aeg_batch_status', 'cancelled', $redirect));
		exit;
	}

	/**
	 * One step of the run (admin-ajax): handles the next posts and answers
	 * with the progress as JSON. On the last step of a dry-run the plan is
	 * stored and the answer carries the preview URL; on the last step of an
	 * apply — the result URL.
	 *
	 * @return void
	 */
	public function ajaxStep(): void
	{
		if (! current_user_can('manage_options')) {
			wp_send_json_error([ 'message' => 'forbidden' ], 403);
		}
		check_ajax_referer(self::NONCE_STEP, 'nonce');

		$progress = (new BatchRepairService())->stepRun();
		$page     = admin_url('admin.php?page=' . BatchRepairPage::PAGE_SLUG);

		if ('done' === $progress['status']) {
			if (BatchRepairService::MODE_APPLY === $progress['mode']) {
				$progress['url'] = add_query_arg(
					[
						'mode'             => 'result',
						'aeg_batch_status' => 'applied',
						'applied'          => (int) ($progress['applied'] ?? 0),
						'skipped'          => (int) ($progress['skipped'] ?? 0),
						'failed'           => (int) ($progress['failed'] ?? 0),
					],
					$page
				);
			} else {
				$plan = (array) ($progress['plan'] ?? []);
				unset($progress['plan']);
				if ([] === (array) ($plan['items'] ?? [])) {
					$progress['url'] = add_query_arg('aeg_batch_status', 'empty', $page);
				} else {
					set_transient(self::PLAN_TRANSIENT_PREFIX . $plan['batch_id'], $plan, self::PLAN_TTL);
					$progress['url'] = add_query_arg([ 'mode' => 'preview', 'batch' => $plan['batch_id'] ], $page);
				}
			}
		} elseif ('none' === $progress['status']) {
			$progress['url'] = $page;
		}

		wp_send_json_success($progress);
	}

	/**
	 * Verify the request, start a run of the given mode and redirect to the
	 * progress mode (or back with a status when it cannot start).
	 *
	 * @param string $nonceAction Nonce action.
	 * @param string $mode        Run mode.
	 *
	 * @return void
	 */
	private function startAndRedirect(string $nonceAction, string $mode): void
	{
		$redirect = admin_url('admin.php?page=' . BatchRepairPage::PAGE_SLUG);

		if (! $this->verify($nonceAction)) {
			wp_safe_redirect(add_query_arg('aeg_batch_status', 'denied', $redirect));
			exit;
		}

		if (null !== BatchRepairService::currentRun()) {
			wp_safe_redirect(add_query_arg('mode', 'run', $redirect));
			exit;
		}

		if (null === (new BatchRepairService())->startRun($mode)) {
			wp_safe_redirect(add_query_arg('aeg_batch_status', 'locked', $redirect));
			exit;
		}

		wp_safe_redirect(add_query_arg([ 'mode' => 'run', 'autostart' => '1' ], $redirect));
		exit;
	}

	/**
	 * Roll back the last batch by its identifier.
	 *
	 * @return void
	 */
	public function handleRollback(): void
	{
		$redirect = admin_url('admin.php?page=' . BatchRepairPage::PAGE_SLUG . '&mode=result');
		$batchId  = isset($_POST['batch_id']) && is_string($_POST['batch_id']) ? sanitize_text_field(wp_unslash($_POST['batch_id'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the batch id is part of the nonce action; verify() checks it on the next line.

		if ('' === $batchId || ! $this->verify('aeg_batch_rollback_' . $batchId)) {
			wp_safe_redirect(add_query_arg('aeg_batch_status', 'denied', $redirect));
			exit;
		}

		// 1.0.0-beta1: no rollback while a run (an apply) is still going.
		if (null !== BatchRepairService::currentRun()) {
			wp_safe_redirect(add_query_arg('aeg_batch_status', 'locked', $redirect));
			exit;
		}

		$result = (new BatchRepairService())->rollbackLast($batchId);

		wp_safe_redirect(
			add_query_arg(
				[
					'aeg_batch_status' => 'rolled',
					'rolled'           => $result->rolledBack,
					'failed'           => $result->failed,
				],
				$redirect
			)
		);
		exit;
	}

	/**
	 * Verify capability and nonce for a batch action.
	 *
	 * @param string $nonceAction Nonce action name.
	 *
	 * @return bool
	 */
	private function verify(string $nonceAction): bool
	{
		if (! current_user_can('manage_options')) {
			Logger::warning(
				'Batch repair denied: insufficient capability.',
				[
					'context' => 'batch_repair',
					'user_id' => get_current_user_id(),
				]
			);
			return false;
		}

		$nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';

		if (! wp_verify_nonce($nonce, $nonceAction)) {
			Logger::warning(
				'Batch repair denied: nonce verification failed.',
				[ 'context' => 'batch_repair' ]
			);
			return false;
		}

		return true;
	}
}