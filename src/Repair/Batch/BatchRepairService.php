<?php
/**
 * Batch repair service (M10.4.4).
 *
 * Site-wide application of auto-class repair strategies with:
 * - dry-run by default (plan is informational; apply re-runs fresh);
 * - site-wide lock (transient, TTL 10 min) against parallel runs;
 * - per-item rollback payload: content via the revision created by
 *   the apply update, meta via a before-snapshot diff;
 * - last-batch summary in option `aeg_batch_last` (v1: last only);
 * - audit logging with context `batch_repair` and batch_id.
 *
 * Scope: Repair Class = auto only. Assisted rules keep the per-post
 * trust chain (Preview → Confirm); manual rules stay editorial.
 *
 * @package AEG\Repair\Batch
 * @since   1.0.0-alpha15
 */

declare(strict_types=1);

/*
 * Justified exceptions (SECURITY-AUDIT.md §8), checked by hand:
 * - direct queries: the plugin's own aeg_* tables and set-based reads of core tables that the
 *   WordPress API cannot express; results are used once per request or batch, not cached;
 * - interpolated SQL: only table names ($wpdb->prefix . 'aeg_*', $wpdb->posts, ...) and
 *   placeholder lists built as implode(',', array_fill(..., '%s')); every value goes through
 *   $wpdb->prepare(), so the placeholder-count sniffs misread the spread arguments.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

namespace AEG\Repair\Batch;

use AEG\Repair\RepairEngine;
use AEG\Repair\RepairInstruction;
use AEG\Repair\RepairResult;
use AEG\Support\Logger;
use AEG\Validator\ReportAggregator;

final class BatchRepairService
{
	/** Option key of the last-batch summary (v1: last batch only). */
	public const OPTION_LAST = 'aeg_batch_last';

	/** Transient key of the site-wide batch lock. */
	private const LOCK_KEY = 'aeg_batch_repair_lock';

	/** Lock TTL in seconds. */
	private const LOCK_TTL = 600;

	/** Option key of the step-by-step run in progress (1.0.0-beta1). */
	public const RUN_OPTION = 'aeg_batch_run';

	/** Option key of the short step lock (value: expiry timestamp). */
	private const STEP_LOCK_OPTION = 'aeg_batch_step_lock';

	/** Step lock lifetime in seconds (a step that died frees it after this). */
	private const STEP_LOCK_TTL = 120;

	/** Posts processed by one step at most. */
	public const STEP_POSTS = 20;

	/** Seconds after which a step stops taking the next post. */
	public const STEP_SECONDS = 20.0;

	/** Run mode: dry-run (build the plan). */
	public const MODE_PREVIEW = 'preview';

	/** Run mode: apply (re-propose per post and apply). */
	public const MODE_APPLY = 'apply';

	/**
	 * Build the dry-run plan across all published posts.
	 *
	 * Only executable auto-class instructions are included; assisted
	 * and manual classes are excluded by design.
	 *
	 * @return BatchPlan
	 */
	public function dryRun(): BatchPlan
	{
		$postIds = get_posts(
			[
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
			]
		);

		$items  = [];
		$engine = new RepairEngine();

		foreach ($postIds as $postId) {
			$postId = (int) $postId;
			$report = ReportAggregator::forPost($postId);

			foreach ($engine->proposeForReport($report) as $instruction) {
				if (RepairInstruction::CLASS_AUTO !== $instruction->repairClass
					|| ! $instruction->executable) {
					continue;
				}

				$items[] = new BatchPlanItem(
					$postId,
					(string) get_the_title($postId),
					$instruction->ruleId,
					$instruction->preview,
					$instruction
				);
			}
		}

		return new BatchPlan(
			'batch-' . wp_generate_password(12, false),
			time(),
			$items,
			[
				'posts'   => count(array_unique(array_map(static fn (BatchPlanItem $i): int => $i->postId, $items))),
				'rules'   => count(array_unique(array_map(static fn (BatchPlanItem $i): string => $i->ruleId, $items))),
				'changes' => count($items),
			]
		);
	}

	/**
	 * Apply every item of a plan and record the rollback payloads.
	 *
	 * The caller (handler) MUST hold the site lock and MUST pass a
	 * freshly built plan (apply re-runs dry-run at handler level).
	 *
	 * @param BatchPlan $plan Plan to apply.
	 *
	 * @return BatchResult
	 */
	public function applyPlan(BatchPlan $plan): BatchResult
	{
		$details = [];
		$applied = 0;
		$skipped = 0;
		$failed  = 0;
		$engine  = new RepairEngine();

		foreach ($plan->items as $item) {
			$detail = $this->applyItem($engine, $item, $plan->batchId);

			if (RepairResult::STATUS_APPLIED === $detail['status']) {
				$applied++;
			} elseif (RepairResult::STATUS_SKIPPED === $detail['status']) {
				$skipped++;
			} else {
				$failed++;
			}

			$details[] = $detail;
		}

		$batchResult = new BatchResult($plan->batchId, time(), $applied, $skipped, $failed, $details);
		$this->storeSummary($batchResult);

		Logger::info(
			'Batch repair finished.',
			[
				'context'  => 'batch_repair',
				'batch_id' => $plan->batchId,
				'applied'  => $applied,
				'skipped'  => $skipped,
				'failed'   => $failed,
			]
		);

		return $batchResult;
	}

	/**
	 * Roll back the last batch by its identifier.
	 *
	 * Per applied item: restore post_content via the stored revision
	 * (the revision created by the apply update holds pre-apply
	 * content), then restore meta from the before-snapshot and delete
	 * meta keys added by the apply.
	 *
	 * @param string $batchId Batch identifier to roll back.
	 *
	 * @return BatchRollbackResult
	 */
	public function rollbackLast(string $batchId): BatchRollbackResult
	{
		$summary = get_option(self::OPTION_LAST, null);

		if (! is_array($summary) || ($summary['batch_id'] ?? '') !== $batchId) {
			return new BatchRollbackResult($batchId, 0, 0, [ [ 'error' => 'summary_not_found' ] ]);
		}

		$rolled = 0;
		$failed = 0;
		$details = [];

		foreach ((array) ($summary['details'] ?? []) as $detail) {
			if ('applied' !== ($detail['status'] ?? '')) {
				continue;
			}

			$postId  = (int) ($detail['post_id'] ?? 0);
			$restored = false;

			if ($postId > 0 && ! empty($detail['revision_id'])) {
				$restored = false !== wp_restore_post_revision((int) $detail['revision_id']);
			}

			if ($postId > 0 && ! empty($detail['meta_before']) && is_array($detail['meta_before'])) {
				foreach ($detail['meta_before'] as $key => $values) {
					delete_post_meta($postId, (string) $key);
					foreach ((array) $values as $value) {
						add_post_meta($postId, (string) $key, $value);
					}
				}
				$restored = true;
			}

			if ($postId > 0 && ! empty($detail['meta_added']) && is_array($detail['meta_added'])) {
				foreach ($detail['meta_added'] as $key) {
					delete_post_meta($postId, (string) $key);
				}
				$restored = true;
			}

			if ($restored) {
				$rolled++;
			} else {
				$failed++;
			}

			$details[] = [
				'post_id'  => $postId,
				'rule_id'  => (string) ($detail['rule_id'] ?? ''),
				'restored' => $restored,
			];
		}

		Logger::info(
			'Batch rollback finished.',
			[
				'context'     => 'batch_repair',
				'batch_id'    => $batchId,
				'rolled_back' => $rolled,
				'failed'      => $failed,
			]
		);

		return new BatchRollbackResult($batchId, $rolled, $failed, $details);
	}

	/**
	 * Step-by-step run (1.0.0-beta1). dryRun() and the apply in one request
	 * validated every published post (each report fetches the post page):
	 * on gusar.by the dry-run ran into the web server timeout (nginx 504),
	 * and an apply could go on in PHP after the 504 without a visible
	 * result. startRun() creates the run state (`aeg_batch_run`); each
	 * stepRun() handles the next posts for at most STEP_POSTS posts /
	 * STEP_SECONDS seconds and saves the progress, like BulkValidator.
	 *
	 * Preview: the auto-class instructions of the processed posts are
	 * collected; at the end the plan is returned (the handler stores it).
	 * Apply: each post is re-proposed from its current state at the moment
	 * of the step (trust chain invariant, as before) and applied; the
	 * last-batch summary is written after every step, so the applied part
	 * can be rolled back even if the run is left unfinished. The site lock
	 * is held for the whole apply run and refreshed on every step.
	 *
	 * @param string $mode MODE_PREVIEW or MODE_APPLY.
	 *
	 * @return array<string, mixed>|null Progress, or null when a run is already in progress or (apply) the site lock is taken.
	 */
	public function startRun(string $mode): ?array
	{
		if (null !== self::currentRun()) {
			return null;
		}
		if (self::MODE_APPLY === $mode && ! self::acquireLock()) {
			return null;
		}
		$mode   = self::MODE_APPLY === $mode ? self::MODE_APPLY : self::MODE_PREVIEW;
		$counts = function_exists('wp_count_posts') ? wp_count_posts('post') : null;
		$state  = [
			'mode'       => $mode,
			'batch_id'   => 'batch-' . wp_generate_password(12, false),
			'started_at' => time(),
			'updated_at' => time(),
			'total'      => is_object($counts) && isset($counts->publish) ? (int) $counts->publish : 0,
			'last_id'    => 0,
			'scanned'    => 0,
			'items'      => [],
			'details'    => [],
			'applied'    => 0,
			'skipped'    => 0,
			'failed'     => 0,
		];
		update_option(self::RUN_OPTION, $state, false);

		Logger::info(
			'Batch run started.',
			[
				'context'  => 'batch_repair',
				'batch_id' => $state['batch_id'],
				'mode'     => $mode,
			]
		);

		return self::runProgress($state, 'running');
	}

	/**
	 * Handle the next posts of the run and save the progress.
	 *
	 * @return array<string, mixed> Progress; status: running | done | busy | none.
	 *                              On done: preview — 'plan' (BatchPlan::toArray() shape),
	 *                              apply — applied / skipped / failed.
	 */
	public function stepRun(): array
	{
		$state = self::currentRun();
		if (null === $state) {
			return [ 'status' => 'none', 'mode' => '', 'scanned' => 0, 'total' => 0 ];
		}
		if (! self::acquireStepLock()) {
			return self::runProgress($state, 'busy');
		}

		try {
			$apply = self::MODE_APPLY === $state['mode'];
			if ($apply) {
				// Hold the site lock for the whole apply run (refresh its TTL).
				set_transient(self::LOCK_KEY, time(), self::LOCK_TTL);
			}

			$engine  = new RepairEngine();
			$started = microtime(true);
			foreach (self::nextPostIds((int) $state['last_id'], self::STEP_POSTS) as $postId) {
				$this->stepPost($engine, $postId, $state);
				$state['last_id'] = $postId;
				$state['scanned']++;
				if (microtime(true) - $started >= self::STEP_SECONDS) {
					break;
				}
			}
			$state['updated_at'] = time();

			if ($apply) {
				$this->storeSummary(
					new BatchResult(
						(string) $state['batch_id'],
						time(),
						(int) $state['applied'],
						(int) $state['skipped'],
						(int) $state['failed'],
						(array) $state['details']
					)
				);
			}

			if (self::nextPostIds((int) $state['last_id'], 1) !== []) {
				update_option(self::RUN_OPTION, $state, false);
				return self::runProgress($state, 'running');
			}

			delete_option(self::RUN_OPTION);
			$done = self::runProgress($state, 'done');
			if ($apply) {
				self::releaseLock();
				$done += [
					'applied' => (int) $state['applied'],
					'skipped' => (int) $state['skipped'],
					'failed'  => (int) $state['failed'],
				];
				Logger::info(
					'Batch repair finished.',
					[
						'context'  => 'batch_repair',
						'batch_id' => $state['batch_id'],
						'applied'  => $state['applied'],
						'skipped'  => $state['skipped'],
						'failed'   => $state['failed'],
					]
				);
			} else {
				$items        = (array) $state['items'];
				$done['plan'] = [
					'batch_id'     => (string) $state['batch_id'],
					'generated_at' => time(),
					'items'        => $items,
					'counters'     => [
						'posts'   => count(array_unique(array_map(static fn (array $i): int => (int) $i['post_id'], $items))),
						'rules'   => count(array_unique(array_map(static fn (array $i): string => (string) $i['rule_id'], $items))),
						'changes' => count($items),
					],
				];
			}

			return $done;
		} finally {
			delete_option(self::STEP_LOCK_OPTION);
		}
	}

	/**
	 * Drop the run in progress. An apply run releases the site lock; what it
	 * has applied stays in the last-batch summary and can be rolled back.
	 *
	 * @return void
	 */
	public static function cancelRun(): void
	{
		$state = self::currentRun();
		delete_option(self::RUN_OPTION);
		delete_option(self::STEP_LOCK_OPTION);
		if (null !== $state && self::MODE_APPLY === $state['mode']) {
			self::releaseLock();
		}
	}

	/**
	 * Run in progress (started, not finished), or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function currentRun(): ?array
	{
		$value = get_option(self::RUN_OPTION);
		return is_array($value) && isset($value['last_id'], $value['mode']) ? $value : null;
	}

	/**
	 * Progress of a run for the page script.
	 *
	 * @param array<string, mixed> $state  Run state.
	 * @param string               $status Status.
	 *
	 * @return array<string, mixed>
	 */
	public static function runProgress(array $state, string $status): array
	{
		return [
			'status'   => $status,
			'mode'     => (string) $state['mode'],
			'batch_id' => (string) $state['batch_id'],
			'scanned'  => (int) $state['scanned'],
			'total'    => max((int) $state['scanned'], (int) $state['total']),
		];
	}

	/**
	 * One post of a step: propose auto-class instructions from the current
	 * state; preview collects them, apply applies them. A post whose report
	 * fails is skipped (logged), so one broken post cannot stall the run.
	 *
	 * @param RepairEngine         $engine Repair engine.
	 * @param int                  $postId Post ID.
	 * @param array<string, mixed> $state  Run state (by reference).
	 *
	 * @return void
	 */
	private function stepPost(RepairEngine $engine, int $postId, array &$state): void
	{
		try {
			$report = ReportAggregator::forPost($postId);
		} catch (\Throwable $e) {
			Logger::warning(
				'Batch run: post report failed, post skipped.',
				[
					'context'  => 'batch_repair',
					'batch_id' => $state['batch_id'],
					'post_id'  => $postId,
					'message'  => $e->getMessage(),
				]
			);
			return;
		}

		foreach ($engine->proposeForReport($report) as $instruction) {
			if (RepairInstruction::CLASS_AUTO !== $instruction->repairClass || ! $instruction->executable) {
				continue;
			}
			$item = new BatchPlanItem($postId, (string) get_the_title($postId), $instruction->ruleId, $instruction->preview, $instruction);
			if (self::MODE_APPLY === $state['mode']) {
				$detail                = $this->applyItem($engine, $item, (string) $state['batch_id']);
				$state['details'][]    = $detail;
				$key                   = RepairResult::STATUS_APPLIED === $detail['status'] ? 'applied' : (RepairResult::STATUS_SKIPPED === $detail['status'] ? 'skipped' : 'failed');
				$state[$key]           = (int) $state[$key] + 1;
			} else {
				$state['items'][] = $item->toArray();
			}
		}
	}

	/**
	 * Apply one plan item and return its detail row (with the rollback
	 * payload when applied). Shared by applyPlan() and the apply run.
	 *
	 * @param RepairEngine  $engine  Repair engine.
	 * @param BatchPlanItem $item    Item.
	 * @param string        $batchId Batch identifier.
	 *
	 * @return array<string, mixed>
	 */
	private function applyItem(RepairEngine $engine, BatchPlanItem $item, string $batchId): array
	{
		$snapshot = $this->snapshotBefore($item->postId);
		$result   = $engine->apply($item->instruction);

		$detail = [
			'post_id' => $item->postId,
			'rule_id' => $item->ruleId,
			'status'  => $result->status,
			'message' => $result->message,
		];

		if (RepairResult::STATUS_APPLIED === $result->status) {
			$detail += $this->rollbackPayload($item->postId, $snapshot);
			Logger::info(
				'Batch repair item applied.',
				[
					'context'  => 'batch_repair',
					'batch_id' => $batchId,
					'post_id'  => $item->postId,
					'rule_id'  => $item->ruleId,
				]
			);
		} elseif (RepairResult::STATUS_SKIPPED !== $result->status) {
			Logger::warning(
				'Batch repair item failed.',
				[
					'context'  => 'batch_repair',
					'batch_id' => $batchId,
					'post_id'  => $item->postId,
					'rule_id'  => $item->ruleId,
					'message'  => $result->message,
				]
			);
		}

		return $detail;
	}

	/**
	 * Next published post ids after $afterId (ID ASC).
	 *
	 * @param int $afterId Last processed post ID.
	 * @param int $limit   Maximum ids.
	 *
	 * @return int[]
	 */
	private static function nextPostIds(int $afterId, int $limit): array
	{
		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
				$afterId,
				max(1, $limit)
			)
		);

		return array_map('intval', is_array($ids) ? $ids : []);
	}

	/**
	 * Take the short step lock (one step at a time, two tabs cannot run
	 * steps in parallel); an expired lock is replaced.
	 *
	 * @return bool
	 */
	private static function acquireStepLock(): bool
	{
		$expiry = time() + self::STEP_LOCK_TTL;
		if (add_option(self::STEP_LOCK_OPTION, $expiry, '', false)) {
			return true;
		}
		if ((int) get_option(self::STEP_LOCK_OPTION, 0) > time()) {
			return false;
		}
		delete_option(self::STEP_LOCK_OPTION);

		return add_option(self::STEP_LOCK_OPTION, $expiry, '', false);
	}

	/**
	 * Rules with Repair Class = auto and whether batch repair can use them
	 * (1.0.0-beta1). A dry-run proposes a rule only when its check exists
	 * (not 'pending') and an automatic strategy is registered for it; the
	 * admin page lists the states so "nothing to apply" is not mistaken for
	 * "no problems".
	 *
	 * @return array<int, array{rule_id: string, name: string, state: string}> state: ready | no_check | no_strategy | inactive.
	 */
	public static function autoRules(): array
	{
		$rules = [];
		foreach (\AEG\Validator\RuleRegistry::all() as $definition) {
			if ('auto' !== $definition->repairClass) {
				continue;
			}
			if ('active' !== $definition->status) {
				$state = 'inactive';
			} elseif (\AEG\Validator\RuleRegistry::PENDING === $definition->implementedBy) {
				$state = 'no_check';
			} elseif (! (\AEG\Repair\RepairStrategyRegistry::resolve($definition->ruleId) instanceof \AEG\Repair\Strategies\AutoStrategy)) {
				$state = 'no_strategy';
			} else {
				$state = 'ready';
			}
			$rules[] = [
				'rule_id' => $definition->ruleId,
				'name'    => $definition->name,
				'state'   => $state,
			];
		}

		return $rules;
	}

	/**
	 * Whether a batch run is currently in progress.
	 *
	 * @return bool
	 */
	public static function isLocked(): bool
	{
		return false !== get_transient(self::LOCK_KEY);
	}

	/**
	 * Acquire the site-wide batch lock.
	 *
	 * @return bool False when another run holds the lock.
	 */
	public static function acquireLock(): bool
	{
		if (self::isLocked()) {
			return false;
		}
		set_transient(self::LOCK_KEY, time(), self::LOCK_TTL);
		return true;
	}

	/**
	 * Release the site-wide batch lock.
	 *
	 * @return void
	 */
	public static function releaseLock(): void
	{
		delete_transient(self::LOCK_KEY);
	}

	/**
	 * Read the last-batch summary (for the result page and rollback).
	 *
	 * @return array<string,mixed>|null
	 */
	public function getLastSummary(): ?array
	{
		$summary = get_option(self::OPTION_LAST, null);
		return is_array($summary) ? $summary : null;
	}

	/**
	 * Capture pre-apply state: latest revision id and full post meta.
	 *
	 * @param int $postId Post ID.
	 *
	 * @return array{rev_id: int|null, meta: array<string,mixed>}
	 */
	private function snapshotBefore(int $postId): array
	{
		$revisions = wp_get_post_revisions($postId, [ 'posts_per_page' => 1 ]);
		$revId     = null;
		foreach ($revisions as $revision) {
			$revId = (int) $revision->ID;
			break;
		}

		return [
			'rev_id' => $revId,
			'meta'   => get_post_meta($postId),
		];
	}

	/**
	 * Build the rollback payload after a successful apply.
	 *
	 * Content: the revision created by the apply update (holds the
	 * pre-apply content). Meta: diff of the before-snapshot against
	 * the current meta (changed keys keep before-values; keys added
	 * by the apply are listed for deletion on rollback).
	 *
	 * @param int $postId   Post ID.
	 * @param array{rev_id: int|null, meta: array<string,mixed>} $snapshot Pre-apply snapshot.
	 *
	 * @return array<string,mixed>
	 */
	private function rollbackPayload(int $postId, array $snapshot): array
	{
		$payload = [];

		$revisions = wp_get_post_revisions($postId, [ 'posts_per_page' => 1 ]);
		foreach ($revisions as $revision) {
			$newRevId = (int) $revision->ID;
			if ($newRevId !== $snapshot['rev_id']) {
				$payload['revision_id'] = $newRevId;
			}
			break;
		}

		$metaNow    = get_post_meta($postId);
		$metaBefore = [];
		foreach ((array) $snapshot['meta'] as $key => $values) {
			if (! isset($metaNow[$key]) || $metaNow[$key] !== $values) {
				$metaBefore[$key] = $values;
			}
		}
		if ([] !== $metaBefore) {
			$payload['meta_before'] = $metaBefore;
		}

		$metaAdded = [];
		foreach ($metaNow as $key => $values) {
			if (! isset($snapshot['meta'][$key])) {
				$metaAdded[] = $key;
			}
		}
		if ([] !== $metaAdded) {
			$payload['meta_added'] = $metaAdded;
		}

		return $payload;
	}

	/**
	 * Persist the last-batch summary (v1: last batch only).
	 *
	 * @param BatchResult $result Execution result.
	 *
	 * @return void
	 */
	private function storeSummary(BatchResult $result): void
	{
		update_option(self::OPTION_LAST, $result->toArray(), false);
	}
} 