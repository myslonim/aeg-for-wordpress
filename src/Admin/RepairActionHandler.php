<?php
/**
 * Admin handler for repair actions (admin-post.php).
 *
 * Actions:
 * - aeg_repair_preview (M10.4.3): renders the confirmation page with
 *   the strategy preview for assisted rules (trust chain step 2);
 * - aeg_repair_apply: executes the repair (step 3 for assisted,
 *   single step for auto).
 *
 * M10.4.3-hotfix: explicit redirect_to chain. The return destination
 * (validator report URL) is carried as a hidden field through the
 * preview step, because the HTTP referer of the apply request points
 * at the transient admin-post.php preview document (or is absent),
 * which previously fell back to admin_url() and landed on the
 * Dashboard without the result toast.
 *
 * POST params: rule_id, post_id, aeg_repair_nonce, redirect_to
 * (nonce name: aeg_repair_{rule_id}_{post_id}).
 *
 * @package AEG\Admin
 * @since   1.0.0-alpha14
 */

declare(strict_types=1);

namespace AEG\Admin;

use AEG\Repair\RepairEngine;
use AEG\Repair\RepairInstruction;
use AEG\Validator\ReportAggregator;

final class RepairActionHandler
{
	public const ACTION         = 'aeg_repair_apply';
	public const ACTION_PREVIEW = 'aeg_repair_preview';

	public function register(): void
	{
		add_action('admin_post_' . self::ACTION, [ $this, 'handle' ]);
		add_action('admin_post_' . self::ACTION_PREVIEW, [ $this, 'handlePreview' ]);
	}

	/**
	 * Execute a repair instruction (PRG redirect with status params).
	 *
	 * Redirect target resolution: explicit redirect_to (validated),
	 * then HTTP referer, then the post report URL, then admin_url().
	 *
	 * @return void
	 */
	public function handle(): void
	{
		$ruleId = isset($_POST['rule_id']) && is_string($_POST['rule_id']) ? sanitize_text_field(wp_unslash($_POST['rule_id'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce action contains the rule and the post, so they are read first; RepairEngine::verifyRequest() checks it below.
		$postId = isset($_POST['post_id']) && is_scalar($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce action contains the rule and the post, so they are read first; RepairEngine::verifyRequest() checks it below.

		$redirect = $this->resolveRedirect($postId);

		if ('' === $ruleId || $postId <= 0) {
			wp_safe_redirect(add_query_arg('aeg_repair', 'invalid', $redirect));
			exit;
		}

		if (! RepairEngine::verifyRequest($ruleId, $postId)) {
			wp_safe_redirect(add_query_arg('aeg_repair', 'denied', $redirect));
			exit;
		}

		if (RepairEngine::isLocked($postId)) {
			wp_safe_redirect(add_query_arg('aeg_repair', 'locked', $redirect));
			exit;
		}

		$instruction = $this->findInstruction($ruleId, $postId);
		if (null === $instruction) {
			wp_safe_redirect(add_query_arg('aeg_repair', 'no_proposal', $redirect));
			exit;
		}

		RepairEngine::lock($postId);
		$engine = new RepairEngine();
		$result = $engine->apply($instruction);

		wp_safe_redirect(add_query_arg([
			'aeg_repair'         => $result->status,
			'aeg_repair_rule'    => $result->ruleId,
			'aeg_repair_message' => rawurlencode($result->message),
		], $redirect));
		exit;
	}

	/**
	 * Render the preview / confirmation page for assisted rules.
	 *
	 * @return void
	 */
	public function handlePreview(): void
	{
		$ruleId = isset($_POST['rule_id']) && is_string($_POST['rule_id']) ? sanitize_text_field(wp_unslash($_POST['rule_id'])) : '';
		$postId = isset($_POST['post_id']) && is_scalar($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;

		if ('' === $ruleId || $postId <= 0 || ! current_user_can('manage_options')) {
			wp_die(esc_html__('Invalid repair preview request.', 'aeg-ai-entity-graph'));
		}

		$nonce = isset($_POST['aeg_repair_nonce']) && is_string($_POST['aeg_repair_nonce']) ? sanitize_text_field(wp_unslash($_POST['aeg_repair_nonce'])) : '';
		if (! wp_verify_nonce($nonce, 'aeg_repair_' . $ruleId . '_' . $postId)) {
			wp_die(esc_html__('Nonce verification failed.', 'aeg-ai-entity-graph'));
		}

		$instruction = $this->findInstruction($ruleId, $postId);
		if (null === $instruction) {
			wp_die(esc_html__('No repair proposal for this rule.', 'aeg-ai-entity-graph'));
		}

		$redirectTo = $this->resolveRedirect($postId);
		$cancelUrl  = $redirectTo;

		include AEG_PLUGIN_PATH . 'templates/repair-preview.php';
		exit;
	}

	/**
	 * Resolve the post-action redirect target.
	 *
	 * Priority: explicit redirect_to (same-site validated) → HTTP
	 * referer → validator report URL of the post → admin_url().
	 *
	 * @param int $postId Post ID (fallback destination: its report).
	 *
	 * @return string
	 */
	private function resolveRedirect(int $postId): string
	{
		$raw = isset($_POST['redirect_to']) && is_string($_POST['redirect_to']) ? wp_unslash($_POST['redirect_to']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only the return address, also for a denied request; nothing is changed with it and wp_validate_redirect() keeps it on this site.
		if ('' !== $raw) {
			$validated = wp_validate_redirect($raw, false);
			if (false !== $validated) {
				return $validated;
			}
		}

		$referer = wp_get_referer();
		if ($referer) {
			return $referer;
		}

		if ($postId > 0) {
			return ValidatorReportPage::reportUrl($postId);
		}

		return admin_url();
	}

	/**
	 * Build the repair instruction for a rule on a post.
	 *
	 * @param string $ruleId Rule ID.
	 * @param int    $postId Post ID.
	 *
	 * @return RepairInstruction|null
	 */
	private function findInstruction(string $ruleId, int $postId): ?RepairInstruction
	{
		$report = ReportAggregator::forPost($postId);
		$engine = new RepairEngine();

		foreach ($engine->proposeForReport($report) as $candidate) {
			if ($candidate->ruleId === $ruleId) {
				return $candidate;
			}
		}

		return null;
	}
} 