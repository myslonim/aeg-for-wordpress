<?php
/**
 * Fact registry of the site (alpha29-dev, AEO/GEO stage 4 step 1;
 * AEG-RULES v1.15, «Критерии этапа 4 — реестр фактов»): a snapshot of the
 * fact units of published posts, collected by hand in steps.
 *
 * - posts of public types with status publish, text from the database
 *   (post_content), no request to the pages;
 * - a run is started by a button and goes on step by step (STEP_POSTS posts or
 *   STEP_SECONDS seconds); the progress is saved, so a closed tab continues
 *   from the same post; a short lock keeps two steps from overlapping;
 * - the facts of every step are stored in an option of their own
 *   (aeg_facts_part_N), the summary in aeg_facts_report — apart from the
 *   posts; a new run removes the previous parts;
 * - entity candidates: only entities AEG linked to the post, searched in the
 *   fact text with the Dictionary search (WordForms: name, spellings, case
 *   forms); the canonical name and the form found are kept; nothing is linked
 *   or created;
 * - a post that cannot be read is listed with the reason and does not stop
 *   the run.
 *
 * Nothing on the site is changed: no HTML, no markup, no Score.
 *
 * @package AEG\Facts
 * @since   1.0.0-alpha29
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

namespace AEG\Facts;

use AEG\Entity\Detectors\WordForms;

final class FactRegistry
{
	/** Option: finished snapshot (summary). */
	public const OPTION_REPORT = 'aeg_facts_report';

	/** Option: run in progress. */
	public const OPTION_RUN = 'aeg_facts_run';

	/** Option prefix: facts of one step. */
	public const PART_PREFIX = 'aeg_facts_part_';

	/** Option: step lock (value: expiry timestamp). */
	private const LOCK = 'aeg_facts_lock';

	/** Posts per step at most. */
	private const STEP_POSTS = 25;

	/** Seconds after which a step stops taking the next post. */
	private const STEP_SECONDS = 15.0;

	/** Lock lifetime, seconds. */
	private const LOCK_TTL = 90;

	/** Errors kept in the report. */
	private const ERRORS_MAX = 100;

	/** Entity statuses that reach the markup. */
	private const ACTIVE = [ 'verified', 'detected' ];

	/**
	 * Start a new run (the previous parts of a run in progress are removed;
	 * the last finished snapshot stays until this run finishes).
	 *
	 * @return array<string, mixed> Run state.
	 */
	public static function start(): array
	{
		$old = self::run();
		if (is_array($old)) {
			self::deleteParts((int) ($old['parts'] ?? 0), (string) ($old['token'] ?? ''));
		}
		$state = [
			'token'      => substr(md5(uniqid('', true)), 0, 8),
			'started'    => gmdate('Y-m-d H:i:s'),
			'total'      => self::countPosts(),
			'last_id'    => 0,
			'scanned'    => 0,
			'parts'      => 0,
			'counters'   => self::emptyCounters(),
			'entities'   => [],
			'errors'     => [],
		];
		update_option(self::OPTION_RUN, $state, false);
		return $state;
	}

	/**
	 * Run one step. Returns the state: status running | done | busy | none.
	 *
	 * @return array{status: string, scanned: int, total: int}
	 */
	public static function step(): array
	{
		$state = self::run();
		if (! is_array($state)) {
			return [ 'status' => 'none', 'scanned' => 0, 'total' => 0 ];
		}
		if (! self::lock()) {
			return [ 'status' => 'busy', 'scanned' => (int) $state['scanned'], 'total' => (int) $state['total'] ];
		}

		try {
			$begin = microtime(true);
			$facts = [];
			$done  = false;
			$ids   = self::nextIds((int) $state['last_id'], self::STEP_POSTS);
			if ($ids === []) {
				$done = true;
			}
			foreach ($ids as $postId) {
				$state['last_id'] = $postId;
				$state['scanned']++;
				self::processPost($postId, $state, $facts);
				if (microtime(true) - $begin > self::STEP_SECONDS) {
					break;
				}
			}

			if ($facts !== []) {
				$state['parts']++;
				update_option(self::PART_PREFIX . $state['token'] . '_' . $state['parts'], $facts, false);
			}

			if ($done) {
				$previous = self::report();
				$report   = self::summary($state);
				update_option(self::OPTION_REPORT, $report, false);
				delete_option(self::OPTION_RUN);
				if (is_array($previous)) {
					self::deleteParts((int) ($previous['parts'] ?? 0), (string) ($previous['token'] ?? ''));
				}
				return [ 'status' => 'done', 'scanned' => (int) $state['scanned'], 'total' => (int) $state['total'] ];
			}

			update_option(self::OPTION_RUN, $state, false);
			return [ 'status' => 'running', 'scanned' => (int) $state['scanned'], 'total' => (int) $state['total'] ];
		} finally {
			delete_option(self::LOCK);
		}
	}

	/**
	 * Stop the run in progress (its parts are removed, the last snapshot stays).
	 *
	 * @return void
	 */
	public static function cancel(): void
	{
		$state = self::run();
		if (is_array($state)) {
			self::deleteParts((int) ($state['parts'] ?? 0), (string) ($state['token'] ?? ''));
		}
		delete_option(self::OPTION_RUN);
		delete_option(self::LOCK);
	}

	/**
	 * Run in progress, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function run(): ?array
	{
		$state = get_option(self::OPTION_RUN, null);
		return is_array($state) ? $state : null;
	}

	/**
	 * Last finished snapshot (summary), or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function report(): ?array
	{
		$report = get_option(self::OPTION_REPORT, null);
		return is_array($report) ? $report : null;
	}

	/**
	 * Facts of the last snapshot.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function facts(): array
	{
		$report = self::report();
		if (null === $report) {
			return [];
		}
		$out = [];
		for ($i = 1; $i <= (int) ($report['parts'] ?? 0); $i++) {
			$part = get_option(self::PART_PREFIX . (string) ($report['token'] ?? '') . '_' . $i, []);
			foreach (is_array($part) ? $part : [] as $fact) {
				if (is_array($fact)) {
					$out[] = $fact;
				}
			}
		}
		return $out;
	}

	/**
	 * Facts of one post, with entity candidates; adds to the counters.
	 *
	 * @param int                              $postId Post ID.
	 * @param array<string, mixed>             $state  Run state (by reference).
	 * @param array<int, array<string, mixed>> $facts  Facts of the step (by reference).
	 *
	 * @return void
	 */
	private static function processPost(int $postId, array &$state, array &$facts): void
	{
		try {
			$content = (string) get_post_field('post_content', $postId, 'raw');
			$result  = FactExtractor::extract($content);
		} catch (\Throwable $e) {
			self::error($state, $postId, $e->getMessage());
			return;
		}
		if (null !== $result['error']) {
			self::error($state, $postId, (string) $result['error']);
			return;
		}
		if ($result['sections'] > 0) {
			$state['counters']['posts_with_sections']++;
		}
		if ($result['units'] === []) {
			return;
		}
		$state['counters']['posts_with_facts']++;

		$entities = self::postEntities($postId);
		foreach ($result['units'] as $index => $unit) {
			$candidates = $entities !== [] ? self::candidates((string) $unit['text'], $entities) : [];
			$status     = (string) $unit['status'];

			$state['counters']['units']++;
			$state['counters']['status'][$status] = ($state['counters']['status'][$status] ?? 0) + 1;
			if ($unit['sources'] !== []) {
				$state['counters']['with_source']++;
			}
			if ($candidates !== []) {
				$state['counters']['with_candidates']++;
			}
			foreach ($candidates as $candidate) {
				$id = (int) $candidate['id'];
				$state['entities'][$id] = [
					'name'  => (string) $candidate['name'],
					'facts' => (int) ($state['entities'][$id]['facts'] ?? 0) + 1,
				];
			}

			$facts[] = [
				'post_id'    => $postId,
				'n'          => $index + 1,
				'section'    => (int) $unit['section'],
				'text'       => (string) $unit['text'],
				'context'    => $unit['context'],
				'status'     => $status,
				'inherited'  => (bool) ($unit['status_inherited'] ?? false),
				'sources'    => $unit['sources'],
				'candidates' => $candidates,
			];
		}
	}

	/**
	 * Active entities AEG linked to a post: id, canonical name, type, spellings.
	 *
	 * @param int $postId Post ID.
	 *
	 * @return array<int, array{id: int, name: string, type: string, spellings: string[]}>
	 */
	private static function postEntities(int $postId): array
	{
		global $wpdb;

		$placeholders = implode(',', array_fill(0, count(self::ACTIVE), '%s'));
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.id, e.name, e.entity_type, e.metadata
				 FROM {$wpdb->prefix}aeg_entity_links l
				 INNER JOIN {$wpdb->prefix}aeg_entities e ON e.id = l.entity_id
				 WHERE l.post_id = %d AND e.status IN ({$placeholders})
				 GROUP BY e.id, e.name, e.entity_type, e.metadata",
				...array_merge([ $postId ], self::ACTIVE)
			),
			ARRAY_A
		);
		$out = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			$meta      = json_decode((string) ($row['metadata'] ?? ''), true);
			$spellings = [ (string) $row['name'] ];
			foreach (is_array($meta) ? (array) ($meta['aliases'] ?? []) : [] as $alias) {
				if (is_string($alias) && '' !== trim($alias)) {
					$spellings[] = trim($alias);
				}
			}
			$out[] = [
				'id'        => (int) $row['id'],
				'name'      => (string) $row['name'],
				'type'      => (string) $row['entity_type'],
				'spellings' => array_values(array_unique($spellings)),
			];
		}
		return $out;
	}

	/**
	 * Entity candidates found in a fact text: id, canonical name, form found.
	 *
	 * @param string                           $text     Fact text.
	 * @param array<int, array<string, mixed>> $entities Entities of the post.
	 *
	 * @return array<int, array{id: int, name: string, form: string}>
	 */
	public static function candidates(string $text, array $entities): array
	{
		if (! class_exists(WordForms::class)) {
			return [];
		}
		$out = [];
		foreach ($entities as $entity) {
			$kind    = 'Person' === $entity['type'] ? WordForms::PERSON : ('DefinedTerm' === $entity['type'] ? WordForms::TERM : WordForms::NAME);
			$matched = WordForms::match($text, (array) $entity['spellings'], $kind);
			if ($matched === []) {
				continue;
			}
			$out[] = [
				'id'   => (int) $entity['id'],
				'name' => (string) $entity['name'],
				'form' => self::formFound($text, $matched, $kind),
			];
		}
		return $out;
	}

	/**
	 * The word form found in the text for the matched spellings.
	 *
	 * @param string   $text    Text.
	 * @param string[] $matched Matched spellings.
	 * @param string   $kind    WordForms kind.
	 *
	 * @return string
	 */
	private static function formFound(string $text, array $matched, string $kind): string
	{
		foreach ($matched as $spelling) {
			$spelling = (string) $spelling;
			foreach (array_merge([ $spelling ], WordForms::forms($spelling, $kind)) as $form) {
				$pattern = '/(?<![\p{L}\p{N}])' . str_replace([ 'е', 'ё', 'Е', 'Ё' ], [ '[её]', '[её]', '[ЕЁ]', '[ЕЁ]' ], preg_quote((string) $form, '/')) . '(?![\p{L}\p{N}])/iu';
				if (1 === preg_match($pattern, $text, $found)) {
					return $found[0];
				}
			}
		}
		return (string) ($matched[0] ?? '');
	}

	/**
	 * Summary of a finished run.
	 *
	 * @param array<string, mixed> $state Run state.
	 *
	 * @return array<string, mixed>
	 */
	private static function summary(array $state): array
	{
		$entities = (array) $state['entities'];
		uasort($entities, static fn (array $a, array $b): int => [ -$a['facts'], $a['name'] ] <=> [ -$b['facts'], $b['name'] ]);
		return [
			'token'    => (string) $state['token'],
			'parts'    => (int) $state['parts'],
			'started'  => (string) $state['started'],
			'finished' => gmdate('Y-m-d H:i:s'),
			'scanned'  => (int) $state['scanned'],
			'counters' => $state['counters'],
			'entities' => $entities,
			'errors'   => (array) $state['errors'],
		];
	}

	/**
	 * @param array<string, mixed> $state  Run state (by reference).
	 * @param int                  $postId Post ID.
	 * @param string               $reason Reason.
	 *
	 * @return void
	 */
	private static function error(array &$state, int $postId, string $reason): void
	{
		$state['counters']['errors']++;
		if (count($state['errors']) < self::ERRORS_MAX) {
			$state['errors'][] = [ 'post_id' => $postId, 'reason' => mb_substr($reason, 0, 200, 'UTF-8') ];
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function emptyCounters(): array
	{
		return [
			'posts_with_sections' => 0,
			'posts_with_facts'    => 0,
			'units'               => 0,
			'status'              => [ 'confirmed' => 0, 'estimated' => 0, 'disputed' => 0, 'none' => 0, 'other' => 0 ],
			'with_source'         => 0,
			'with_candidates'     => 0,
			'errors'              => 0,
		];
	}

	/**
	 * Public post types (no attachments).
	 *
	 * @return string[]
	 */
	private static function postTypes(): array
	{
		$types = get_post_types([ 'public' => true ], 'names');
		unset($types['attachment']);
		$types = array_values(array_map('strval', (array) $types));
		return $types !== [] ? $types : [ 'post', 'page' ];
	}

	/**
	 * @return int
	 */
	private static function countPosts(): int
	{
		global $wpdb;
		$types        = self::postTypes();
		$placeholders = implode(',', array_fill(0, count($types), '%s'));
		return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$placeholders})", ...$types));
	}

	/**
	 * Next published post IDs after $afterId, ID ASC.
	 *
	 * @param int $afterId Last processed ID.
	 * @param int $limit   Number of IDs.
	 *
	 * @return int[]
	 */
	private static function nextIds(int $afterId, int $limit): array
	{
		global $wpdb;
		$types        = self::postTypes();
		$placeholders = implode(',', array_fill(0, count($types), '%s'));
		$ids          = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$placeholders}) AND ID > %d ORDER BY ID ASC LIMIT %d",
				...array_merge($types, [ $afterId, $limit ])
			)
		);
		return array_map('intval', is_array($ids) ? $ids : []);
	}

	/**
	 * Remove the parts of a run.
	 *
	 * @param int    $parts Number of parts.
	 * @param string $token Run token.
	 *
	 * @return void
	 */
	private static function deleteParts(int $parts, string $token): void
	{
		if ('' === $token) {
			return;
		}
		for ($i = 1; $i <= $parts; $i++) {
			delete_option(self::PART_PREFIX . $token . '_' . $i);
		}
	}

	/**
	 * Take the step lock.
	 *
	 * @return bool
	 */
	private static function lock(): bool
	{
		$expiry = time() + self::LOCK_TTL;
		if (add_option(self::LOCK, $expiry, '', false)) {
			return true;
		}
		if ((int) get_option(self::LOCK, 0) > time()) {
			return false;
		}
		delete_option(self::LOCK);
		return add_option(self::LOCK, $expiry, '', false);
	}
}
