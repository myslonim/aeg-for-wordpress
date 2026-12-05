<?php
/**
 * AEG Bulk Entity Scan (alpha24).
 *
 * Finds entities in all published posts and pages without saving them:
 * AEG detects entities on save_post only, so on a site where AEG is
 * installed after the content exists (MnSVU.org: 1514 posts) no post had
 * entities until it was updated by hand. Each post goes through the same
 * detection → storage → graph refresh as a save (Hooks::detectForPost(),
 * no validation and no page fetch).
 *
 * Step-by-step like the bulk validation: start() creates the run
 * (`aeg_entity_scan_run`), each step() processes the next posts (ID ASC)
 * for at most STEP_POSTS posts / STEP_SECONDS seconds and saves the
 * progress, so a closed tab pauses the run; a short lock
 * (`aeg_entity_scan_lock`) keeps two tabs from scanning at once. When
 * the last post is done, a summary is stored in `aeg_entity_scan_report`.
 *
 * @package AEG\Entity
 * @since   1.0.0-alpha24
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

namespace AEG\Entity;

use AEG\Support\Logger;

final class BulkEntityScan
{
	/** Option key of the last finished scan summary. */
	public const REPORT_OPTION = 'aeg_entity_scan_report';

	/** Option key of the scan in progress. */
	public const RUN_OPTION = 'aeg_entity_scan_run';

	/** Option key of the step lock (value: expiry timestamp). */
	public const LOCK_OPTION = 'aeg_entity_scan_lock';

	/** Posts processed by one step at most. */
	public const STEP_POSTS = 25;

	/** Seconds after which a step stops taking the next post. */
	public const STEP_SECONDS = 20.0;

	/** Lock lifetime in seconds (a step that died frees it after this). */
	private const LOCK_TTL = 120;

	/**
	 * Post types scanned (filter `aeg_entity_scan_post_types`, default
	 * post and page — the types with the AEG box).
	 *
	 * @return string[]
	 */
	public static function postTypes(): array
	{
		$types = apply_filters('aeg_entity_scan_post_types', [ 'post', 'page' ]);
		$clean = [];
		foreach ((array) $types as $type) {
			$type = sanitize_key((string) $type);
			if ($type !== '' && ! in_array($type, $clean, true)) {
				$clean[] = $type;
			}
		}

		return $clean !== [] ? $clean : [ 'post' ];
	}

	/**
	 * Start a scan (replaces a stopped earlier one). Refused while another
	 * tab holds the step lock.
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
	 * Process the next posts of the scan and save the progress; on the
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
				update_option(
					self::REPORT_OPTION,
					[
						'finished_at'         => time(),
						'posts_scanned'       => (int) $state['scanned'],
						'posts_with_entities' => (int) $state['with_entities'],
						'links'               => (int) $state['links'],
					],
					false
				);
				delete_option(self::RUN_OPTION);
				return self::progress($state, 'done');
			}

			update_option(self::RUN_OPTION, $state, false);

			return self::progress($state, 'running');
		} finally {
			delete_option(self::LOCK_OPTION);
		}
	}

	/**
	 * Drop the scan in progress (entities found so far stay).
	 *
	 * @return void
	 */
	public static function cancel(): void
	{
		delete_option(self::RUN_OPTION);
		delete_option(self::LOCK_OPTION);
	}

	/**
	 * Scan in progress (started, not finished), or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function currentRun(): ?array
	{
		$value = get_option(self::RUN_OPTION);
		return is_array($value) && isset($value['last_id']) ? $value : null;
	}

	/**
	 * Summary of the last finished scan, or null.
	 *
	 * @return array{finished_at: int, posts_scanned: int, posts_with_entities: int, links: int}|null
	 */
	public static function lastReport(): ?array
	{
		$value = get_option(self::REPORT_OPTION);
		return is_array($value) && isset($value['posts_scanned']) ? $value : null;
	}

	/**
	 * Progress of the scan in progress for the screen, or null.
	 *
	 * @return array{status: string, scanned: int, total: int}|null
	 */
	public static function currentProgress(): ?array
	{
		$run = self::currentRun();
		return null === $run ? null : self::progress($run, 'running');
	}

	/**
	 * Fresh scan state.
	 *
	 * @return array<string, mixed>
	 */
	private static function newState(): array
	{
		$total = 0;
		foreach (self::postTypes() as $type) {
			$counts = wp_count_posts($type);
			if (is_object($counts) && isset($counts->publish)) {
				$total += (int) $counts->publish;
			}
		}

		return [
			'started_at'    => time(),
			'total'         => $total,
			'last_id'       => 0,
			'scanned'       => 0,
			'with_entities' => 0,
			'links'         => 0,
		];
	}

	/**
	 * Next published post IDs of the scanned types after $afterId, ID ASC.
	 *
	 * @param int $afterId Last processed post ID (0 = from the start).
	 * @param int $limit   Number of IDs.
	 *
	 * @return int[]
	 */
	private static function nextIds(int $afterId, int $limit): array
	{
		global $wpdb;

		$types        = self::postTypes();
		$placeholders = implode(', ', array_fill(0, count($types), '%s'));
		$args         = array_merge($types, [ $afterId, max(1, $limit) ]);

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$placeholders}) AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
				...$args
			)
		);

		return array_map('intval', is_array($ids) ? $ids : []);
	}

	/**
	 * Detect the entities of one post and count it. A post that fails is
	 * skipped (logged), so one broken post cannot stall the scan.
	 *
	 * @param int                  $postId Post ID.
	 * @param array<string, mixed> $state  Scan state (by reference).
	 *
	 * @return void
	 */
	private static function processPost(int $postId, array &$state): void
	{
		$state['last_id'] = $postId;

		if (! method_exists('\AEG\Hooks', 'detectForPost')) {
			return;
		}

		try {
			$found = \AEG\Hooks::detectForPost($postId);
		} catch (\Throwable $e) {
			Logger::warning(
				'Entity scan: post skipped',
				[
					'context' => 'entity_scan',
					'post_id' => $postId,
					'error'   => $e->getMessage(),
				]
			);
			return;
		}

		if ($found < 0) {
			return;
		}

		$state['scanned']++;
		if ($found > 0) {
			$state['with_entities']++;
			$state['links'] += $found;
		}
	}

	/**
	 * Progress for the screen.
	 *
	 * @param array<string, mixed> $state  Scan state.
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
