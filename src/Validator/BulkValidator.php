<?php
/**
 * AEG Bulk Validator (M9.4; M9.4-UI row extension; alpha24 steps).
 *
 * Runs the per-post report + score over all published posts in
 * deterministic order (ID ASC) and stores an aggregate summary in the
 * `aeg_bulk_report` option.
 *
 * Step-by-step run (alpha24): the admin screen no longer validates the
 * whole site in one request — on a site with 1514 posts (MnSVU.org) that
 * took longer than the web server waits (nginx 504 after ~4 minutes;
 * every post report fetches the post page). start() creates a run state
 * (`aeg_bulk_run`), each step() validates the next posts for at most
 * STEP_POSTS posts / STEP_SECONDS seconds and saves the progress, so the
 * run survives a closed tab and continues from the same post. A short
 * lock (`aeg_bulk_lock`) keeps two tabs from validating at the same time.
 * The summary is written only when the last post is done.
 *
 * runAll() keeps the single-request pass for WP-CLI and the integration
 * smoke test (same summary format).
 *
 * M9.4-UI: per-post rows additionally carry unique warning and notice
 * rule ids (meta notices excluded) so the attention tiers can display
 * the driving rules without re-running per-post reports. Stored
 * summaries from M9.4 (without these keys) remain readable: consumers
 * use `?? []`.
 *
 * @package AEG\Validator
 * @since   1.0.0-alpha11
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

namespace AEG\Validator;

use AEG\Support\Logger;

final class BulkValidator
{
	/** Option key of the stored summary. */
	public const OPTION_KEY = 'aeg_bulk_report';

	/** Option key of the run in progress (step-by-step mode). */
	public const RUN_OPTION = 'aeg_bulk_run';

	/** Option key of the step lock (value: expiry timestamp). */
	public const LOCK_OPTION = 'aeg_bulk_lock';

	/** Maximum posts per batch (deterministic order ID ASC). */
	public const BATCH_SIZE = 50;

	/** Posts validated by one step at most. */
	public const STEP_POSTS = 20;

	/** Seconds after which a step stops taking the next post. */
	public const STEP_SECONDS = 20.0;

	/** Lock lifetime in seconds (a step that died frees it after this). */
	private const LOCK_TTL = 120;

	/**
	 * Validate all published posts in one request and store the summary
	 * (WP-CLI / integration smoke; the admin screen uses start() + step()).
	 *
	 * @param int $batchSize Batch size (clamped to 1..BATCH_SIZE).
	 *
	 * @return array<string, mixed> Stored summary.
	 */
	public static function runAll(int $batchSize = self::BATCH_SIZE): array
	{
		$batchSize = max(1, min(self::BATCH_SIZE, $batchSize));
		$state     = self::newState();

		while (true) {
			$ids = self::nextIds((int) $state['last_id'], $batchSize);
			if ($ids === []) {
				break;
			}
			foreach ($ids as $postId) {
				self::processPost($postId, $state);
			}
			if (count($ids) < $batchSize) {
				break;
			}
		}

		$summary = self::summary($state);
		update_option(self::OPTION_KEY, $summary, false);

		return $summary;
	}

	/**
	 * Start a step-by-step run (replaces a stopped earlier run). Refused
	 * while another tab holds the step lock.
	 *
	 * @return array{status: string, scanned: int, total: int}
	 */
	public static function start(): array
	{
		if (self::lockHeld()) {
			$run = self::currentRun();
			return self::progress(is_array($run) ? $run : self::newState(), 'busy');
		}

		$state = self::newState();
		update_option(self::RUN_OPTION, $state, false);

		return self::progress($state, 'running');
	}

	/**
	 * Validate the next posts of the run (at most STEP_POSTS posts, stops
	 * taking new posts after STEP_SECONDS) and save the progress; on the
	 * last post the summary is stored and the run removed.
	 *
	 * @return array{status: string, scanned: int, total: int} status: running | done | busy | none.
	 */
	public static function step(): array
	{
		$state = self::currentRun();
		if (null === $state) {
			return [ 'status' => 'none', 'scanned' => 0, 'total' => 0 ];
		}
		if (! self::acquireLock()) {
			return self::progress($state, 'busy');
		}

		try {
			$started = microtime(true);
			foreach (self::nextIds((int) $state['last_id'], self::STEP_POSTS) as $postId) {
				self::processPost($postId, $state);
				if (microtime(true) - $started >= self::STEP_SECONDS) {
					break;
				}
			}

			if (self::nextIds((int) $state['last_id'], 1) === []) {
				update_option(self::OPTION_KEY, self::summary($state), false);
				delete_option(self::RUN_OPTION);
				return self::progress($state, 'done');
			}

			$state['updated_at'] = time();
			update_option(self::RUN_OPTION, $state, false);

			return self::progress($state, 'running');
		} finally {
			delete_option(self::LOCK_OPTION);
		}
	}

	/**
	 * Drop the run in progress (the last stored summary stays).
	 *
	 * @return void
	 */
	public static function cancel(): void
	{
		delete_option(self::RUN_OPTION);
		delete_option(self::LOCK_OPTION);
	}

	/**
	 * Run in progress (started, not finished), or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function currentRun(): ?array
	{
		$value = get_option(self::RUN_OPTION);
		return is_array($value) && isset($value['last_id']) ? $value : null;
	}

	/**
	 * Last stored summary, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function lastReport(): ?array
	{
		$value = get_option(self::OPTION_KEY);
		return is_array($value) ? $value : null;
	}

	/**
	 * Fresh run state.
	 *
	 * @return array<string, mixed>
	 */
	private static function newState(): array
	{
		$counts = function_exists('wp_count_posts') ? wp_count_posts('post') : null;

		return [
			'started_at'     => gmdate('Y-m-d\TH:i:s\Z'),
			'updated_at'     => time(),
			'total'          => is_object($counts) && isset($counts->publish) ? (int) $counts->publish : 0,
			'last_id'        => 0,
			'scanned'        => 0,
			'counters'       => [ 'errors' => 0, 'warnings' => 0, 'notices' => 0 ],
			'dim_accum'      => [],
			'overall_sum'    => 0,
			'ai_ready_count' => 0,
			'rows'           => [],
		];
	}

	/**
	 * Next published post IDs after $afterId, ID ASC.
	 *
	 * @param int $afterId Last processed post ID (0 = from the start).
	 * @param int $limit   Number of IDs.
	 *
	 * @return int[]
	 */
	private static function nextIds(int $afterId, int $limit): array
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
	 * Validate one post and add it to the run state. A post whose report
	 * fails is skipped (logged), so one broken post cannot stall the run.
	 *
	 * @param int                  $postId Post ID.
	 * @param array<string, mixed> $state  Run state (by reference).
	 *
	 * @return void
	 */
	private static function processPost(int $postId, array &$state): void
	{
		$state['last_id'] = $postId;

		try {
			$report = ReportAggregator::forPost($postId);
			$score  = ScoreCalculator::forReport($report);
		} catch (\Throwable $e) {
			Logger::warning(
				'Bulk validation: post skipped',
				[
					'context' => 'validator',
					'post_id' => $postId,
					'error'   => $e->getMessage(),
				]
			);
			return;
		}

		$state['scanned']++;
		$state['counters']['errors']   += $score->errors;
		$state['counters']['warnings'] += $score->warnings;
		$state['counters']['notices']  += $score->notices;
		$state['overall_sum']          += $score->overall;
		if ($score->aiReady) {
			$state['ai_ready_count']++;
		}

		foreach ($score->dimensions as $dimension => $value) {
			if (! isset($state['dim_accum'][$dimension])) {
				$state['dim_accum'][$dimension] = [ 'sum' => 0, 'count' => 0 ];
			}
			$state['dim_accum'][$dimension]['sum']   += $value;
			$state['dim_accum'][$dimension]['count'] += 1;
		}

		$errorRules   = [];
		$warningRules = [];
		$noticeRules  = [];
		foreach ($report->diagnostics as $diagnostic) {
			$ruleId = (string) $diagnostic['rule_id'];
			if (ReportAggregator::META_RULE_ID === $ruleId) {
				continue;
			}
			switch ($diagnostic['severity']) {
				case 'ERROR':
					if (! in_array($ruleId, $errorRules, true)) {
						$errorRules[] = $ruleId;
					}
					break;
				case 'WARNING':
					if (! in_array($ruleId, $warningRules, true)) {
						$warningRules[] = $ruleId;
					}
					break;
				default:
					if (! in_array($ruleId, $noticeRules, true)) {
						$noticeRules[] = $ruleId;
					}
					break;
			}
		}

		$state['rows'][] = [
			'post_id'       => $postId,
			'overall'       => $score->overall,
			'ai_ready'      => $score->aiReady,
			'errors'        => $score->errors,
			'warnings'      => $score->warnings,
			'notices'       => $score->notices,
			'error_rules'   => $errorRules,
			'warning_rules' => $warningRules,
			'notice_rules'  => $noticeRules,
		];
	}

	/**
	 * Summary of a finished run (the `aeg_bulk_report` format).
	 *
	 * @param array<string, mixed> $state Run state.
	 *
	 * @return array<string, mixed>
	 */
	private static function summary(array $state): array
	{
		$dimensions = [];
		foreach ((array) $state['dim_accum'] as $dimension => $data) {
			$dimensions[$dimension] = (int) round($data['sum'] / max(1, $data['count']));
		}

		$scanned = (int) $state['scanned'];

		return [
			'generated_at'   => gmdate('Y-m-d\TH:i:s\Z'),
			'posts_scanned'  => $scanned,
			'counters'       => $state['counters'],
			'dimensions_avg' => $dimensions,
			'overall_avg'    => $scanned > 0 ? (int) round($state['overall_sum'] / $scanned) : 0,
			'ai_ready_count' => (int) $state['ai_ready_count'],
			'posts'          => $state['rows'],
		];
	}

	/**
	 * Progress for the screen.
	 *
	 * @param array<string, mixed> $state  Run state.
	 * @param string               $status running | done | busy.
	 *
	 * @return array{status: string, scanned: int, total: int}
	 */
	private static function progress(array $state, string $status): array
	{
		$scanned = (int) ($state['scanned'] ?? 0);

		return [
			'status'  => $status,
			'scanned' => $scanned,
			'total'   => max($scanned, (int) ($state['total'] ?? 0)),
		];
	}

	/**
	 * Take the step lock (atomic add_option); an expired lock is replaced.
	 *
	 * @return bool
	 */
	private static function acquireLock(): bool
	{
		$expiry = time() + self::LOCK_TTL;
		if (add_option(self::LOCK_OPTION, $expiry, '', false)) {
			return true;
		}
		if (self::lockHeld()) {
			return false;
		}
		delete_option(self::LOCK_OPTION);

		return add_option(self::LOCK_OPTION, $expiry, '', false);
	}

	/**
	 * Whether a live (not expired) step lock exists.
	 *
	 * @return bool
	 */
	private static function lockHeld(): bool
	{
		return (int) get_option(self::LOCK_OPTION, 0) > time();
	}
}
