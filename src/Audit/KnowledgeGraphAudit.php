<?php
/**
 * Knowledge graph audit of the site (alpha29-dev, AEO/GEO stage 2 step 1;
 * AEG-RULES v1.13, domain KNOW): indicators of the graph and the rules
 * AEG-KNOW-950 (orphans), 951 (without Wikidata), 952 (incomplete data),
 * 953 / 954 (possible duplicates, step 2) and 955 (candidates for the Site
 * Dictionary, step 3a — AEG\Audit\DictionaryCandidates).
 *
 * A site-level diagnosis, not a post check: run from the screen
 * «AEG → Граф знаний» by a button, from the AEG tables and the posts in the
 * database (no request to the site), entities read in chunks; the report is stored apart from the
 * post reports (OPTION_REPORT) and never changes the Score of posts. AEG
 * only reports: it does not merge, delete or create anything.
 *
 * Every finding has a stable key (rule + entity ID): a new run marks
 * findings "new" / "kept" and lists the ones gone since as "resolved".
 * Editor decisions (OPTION_DECISIONS) are kept per finding key — e.g.
 * "Wikidata not expected" for one entity in 951 — and never switch a rule
 * off as a whole.
 *
 * @package AEG\Audit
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

namespace AEG\Audit;

final class KnowledgeGraphAudit
{
	/** Option: last report (not autoloaded). */
	public const OPTION_REPORT = 'aeg_kg_audit';

	/** Option: editor decisions, finding key => {decision, at, user}. */
	public const OPTION_DECISIONS = 'aeg_kg_decisions';

	/** Decision of 951: this entity has no Wikidata item by nature. */
	public const DECISION_NO_WIKIDATA = 'wikidata_not_expected';

	/** Decision of 954: the two entities are different. */
	public const DECISION_DIFFERENT = 'different_entities';

	/** Pairs compared at most by 954 (bounded work on large graphs). */
	private const MAX_PAIRS = 20000;

	/** Posts read per entity for the "shared posts" match of 954. */
	private const MAX_POSTS_PER_ENTITY = 300;

	/** An entity is "frequent" from this number of published posts. */
	public const MIN_POSTS = 3;

	/** Entities read per query. */
	private const CHUNK = 500;

	/** Longest list kept per rule / summary. */
	private const LIST_MAX = 100;

	/** Statuses of entities that reach the markup. */
	private const ACTIVE = [ 'verified', 'detected' ];

	/**
	 * Run the audit and store the report.
	 *
	 * @return array<string, mixed> Report.
	 */
	public static function run(): array
	{
		global $wpdb;

		$entities = $wpdb->prefix . 'aeg_entities';
		$links    = $wpdb->prefix . 'aeg_entity_links';
		$started  = (string) $wpdb->get_var('SELECT NOW()');

		// Published posts per entity (any post type with status publish).
		$postCounts = [];
		$rows       = $wpdb->get_results(
			"SELECT l.entity_id, COUNT(DISTINCT l.post_id) AS posts
			 FROM {$links} l INNER JOIN {$wpdb->posts} p ON p.ID = l.post_id
			 WHERE p.post_status = 'publish'
			 GROUP BY l.entity_id",
			ARRAY_A
		);
		foreach (is_array($rows) ? $rows : [] as $row) {
			$postCounts[(int) $row['entity_id']] = (int) $row['posts'];
		}

		$decisions  = self::decisions();
		$statuses   = [];
		$findings   = [];
		$indicators = [
			'active'           => 0,
			'linked'           => 0,
			'with_wikidata'    => 0,
			'without_wikidata' => 0,
			'with_description' => 0,
			'duplicates'       => null, // step 2 (KNOW-953 / 954)
			'candidates'       => null, // step 3 (KNOW-955)
		];
		$byType      = [];
		$frequent    = [];
		$pool        = [];
		$checkedPost = (int) $wpdb->get_var("SELECT COUNT(DISTINCT l.post_id) FROM {$links} l INNER JOIN {$wpdb->posts} p ON p.ID = l.post_id WHERE p.post_status = 'publish'");

		$rows = $wpdb->get_results("SELECT status, COUNT(*) AS n FROM {$entities} GROUP BY status", ARRAY_A);
		foreach (is_array($rows) ? $rows : [] as $row) {
			$statuses[(string) $row['status']] = (int) $row['n'];
		}

		$placeholders = implode(',', array_fill(0, count(self::ACTIVE), '%s'));
		$lastId       = 0;
		do {
			$chunk = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, entity_type, name, description, same_as, metadata, status, created_at
					 FROM {$entities}
					 WHERE status IN ({$placeholders}) AND id > %d
					 ORDER BY id ASC LIMIT %d",
					...array_merge(self::ACTIVE, [ $lastId, self::CHUNK ])
				),
				ARRAY_A
			);
			$chunk = is_array($chunk) ? $chunk : [];

			foreach ($chunk as $row) {
				$id     = (int) $row['id'];
				$lastId = $id;
				$type   = (string) $row['entity_type'];
				$posts  = $postCounts[$id] ?? 0;
				$sameAs = self::decodeList($row['same_as'] ?? '');
				$meta   = self::decodeMap($row['metadata'] ?? '');
				$desc   = trim((string) ($row['description'] ?? ''));
				$hasWd  = self::hasWikidata($sameAs);
				$base   = [ 'entity_id' => $id, 'name' => (string) $row['name'], 'type' => $type, 'posts' => $posts ];

				$indicators['active']++;
				$byType[$type] = $byType[$type] ?? [ 'active' => 0, 'with_wikidata' => 0 ];
				$byType[$type]['active']++;
				if ($posts > 0) {
					$indicators['linked']++;
				}
				if ('' !== $desc) {
					$indicators['with_description']++;
				}

				// 950: no published post.
				if (0 === $posts) {
					$findings['950:' . $id] = $base + [ 'rule' => 'AEG-KNOW-950', 'created' => (string) $row['created_at'] ];
				}

				// 951: Wikidata (statistics; frequent ones without it listed).
				$noWdDecision = isset($decisions['951:' . $id]);
				if ($hasWd) {
					$indicators['with_wikidata']++;
					$byType[$type]['with_wikidata']++;
				} elseif (! $noWdDecision) {
					$indicators['without_wikidata']++;
					if ($posts >= self::MIN_POSTS) {
						$findings['951:' . $id] = $base + [ 'rule' => 'AEG-KNOW-951' ];
					}
				}

				// 953 / 954: kept for the duplicate search after the loop.
				$pool[$id] = [
					'id'      => $id,
					'type'    => $type,
					'name'    => (string) $row['name'],
					'posts'   => $posts,
					'aliases' => array_values(array_filter(array_map('strval', (array) ($meta['aliases'] ?? [])))),
					'q'       => self::wikidataIds($sameAs),
					'same_as' => $sameAs,
				];

				// 952: completeness by type, frequent entities only.
				if ($posts >= self::MIN_POSTS) {
					$missing = self::missing($type, $desc, $sameAs, $meta);
					if ($missing !== []) {
						$findings['952:' . $id] = $base + [ 'rule' => 'AEG-KNOW-952', 'missing' => $missing ];
					}
					$frequent[] = $base;
				}
			}
		} while (count($chunk) === self::CHUNK);

		usort($frequent, static fn (array $a, array $b): int => $b['posts'] <=> $a['posts']);

		// 953 / 954 (stage 2 step 2): possible duplicates.
		$duplicates               = self::duplicates($pool, $decisions);
		$findings                += $duplicates;
		$indicators['duplicates'] = count($duplicates);

		// 955 (stage 2 step 3a): candidates for the Site Dictionary. A failure
		// here never breaks the rest of the audit.
		$candidateStats = null;
		if (class_exists(DictionaryCandidates::class)) {
			try {
				$candidates               = DictionaryCandidates::find($pool, $decisions);
				$findings                += $candidates['findings'];
				$candidateStats           = $candidates['stats'];
				$indicators['candidates'] = $candidateStats['total'];
			} catch (\Throwable $e) {
				$candidateStats = [ 'error' => $e->getMessage() ];
			}
		}

		$previous = self::report();
		$report   = [
			'version'         => 1,
			'started_db'      => $started,
			'finished_db'     => (string) $wpdb->get_var('SELECT NOW()'),
			'finished_gmt'    => gmdate('Y-m-d H:i:s'),
			'status'          => 'done',
			'checked_posts'   => $checkedPost,
			'statuses'        => $statuses,
			'indicators'      => $indicators,
			'previous'        => is_array($previous) ? ($previous['indicators'] ?? null) : null,
			'previous_at'     => is_array($previous) ? ($previous['finished_gmt'] ?? null) : null,
			'by_type'         => $byType,
			'top_entities'    => array_slice($frequent, 0, 20),
			'central'         => self::central(),
			'candidates'      => $candidateStats,
			'findings'        => self::limitPerRule(self::markNew($findings, $previous)),
			'resolved'        => self::resolved($findings, $previous),
		];

		update_option(self::OPTION_REPORT, $report, false);

		return $report;
	}

	/**
	 * Stored report, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function report(): ?array
	{
		$report = get_option(self::OPTION_REPORT, null);
		return is_array($report) ? $report : null;
	}

	/**
	 * Whether entities or the Site Dictionary changed after the report.
	 *
	 * @param array<string, mixed> $report Report.
	 *
	 * @return bool
	 */
	public static function isStale(array $report): bool
	{
		global $wpdb;

		$finished = (string) ($report['finished_db'] ?? '');
		if ('' === $finished) {
			return true;
		}
		$changed = (string) $wpdb->get_var(
			"SELECT GREATEST(
				COALESCE((SELECT MAX(updated_at) FROM {$wpdb->prefix}aeg_entities), '1970-01-01'),
				COALESCE((SELECT MAX(updated_at) FROM {$wpdb->prefix}aeg_dictionary), '1970-01-01'),
				COALESCE((SELECT MAX(created_at) FROM {$wpdb->prefix}aeg_entity_links), '1970-01-01')
			)"
		);
		return '' !== $changed && strcmp($changed, $finished) > 0;
	}

	/**
	 * Editor decisions.
	 *
	 * @return array<string, array{decision: string, at: string, user: int}>
	 */
	public static function decisions(): array
	{
		$stored = get_option(self::OPTION_DECISIONS, []);
		return is_array($stored) ? $stored : [];
	}

	/**
	 * Store or remove an editor decision for one finding key.
	 *
	 * @param string               $key      Finding key (rule number : entity ID).
	 * @param string               $decision Decision, '' = remove.
	 * @param array<string, mixed> $extra    Kept with the decision (955: name, posts).
	 *
	 * @return void
	 */
	public static function decide(string $key, string $decision, array $extra = []): void
	{
		if (! preg_match('/^95[0-9]:[0-9a-z:_-]+$/', $key)) {
			return;
		}
		$decisions = self::decisions();
		if ('' === $decision) {
			unset($decisions[$key]);
		} else {
			$decisions[$key] = $extra + [ 'decision' => $decision, 'at' => gmdate('Y-m-d H:i:s'), 'user' => get_current_user_id() ];
			$decisions[$key]['decision'] = $decision;
		}
		update_option(self::OPTION_DECISIONS, $decisions, false);
	}

	/**
	 * What a frequent entity lacks, by type (AEG-KNOW-952).
	 *
	 * @param string               $type   Entity type.
	 * @param string               $desc   Description.
	 * @param string[]             $sameAs Links.
	 * @param array<string, mixed> $meta   Entity metadata.
	 *
	 * @return string[] Missing items (keys, labelled on the screen).
	 */
	private static function missing(string $type, string $desc, array $sameAs, array $meta): array
	{
		$missing = [];
		if ('' === $desc) {
			$missing[] = 'DefinedTerm' === $type ? 'definition' : 'description';
		}
		if ('DefinedTerm' !== $type && [] === $sameAs) {
			$missing[] = 'links';
		}
		$has = static fn (string $key): bool => '' !== trim((string) ($meta[$key] ?? ''));
		switch ($type) {
			case 'Organization':
				if (! $has('org_kind')) {
					$missing[] = 'org_kind';
				}
				break;
			case 'Place':
				$kind = trim((string) ($meta['place_kind'] ?? ''));
				if ('' === $kind) {
					$missing[] = 'place_kind';
				} elseif ('country' === $kind && ! $has('iso_alpha2')) {
					$missing[] = 'iso_alpha2';
				} elseif ('country' !== $kind && ! ($has('latitude') && $has('longitude')) && ! $has('contained_in')) {
					$missing[] = 'geo';
				}
				break;
			case 'Thing':
				if (! $has('thing_kind')) {
					$missing[] = 'thing_kind';
				}
				break;
		}
		return $missing;
	}

	/**
	 * Possible duplicates: AEG-KNOW-953 (the same Wikidata item) and
	 * AEG-KNOW-954 (similar names; levels "check" and "info").
	 *
	 * @param array<int, array<string, mixed>> $pool      Active entities.
	 * @param array<string, mixed>             $decisions Editor decisions.
	 *
	 * @return array<string, array<string, mixed>> Findings.
	 */
	private static function duplicates(array $pool, array $decisions): array
	{
		$findings = [];

		// 953: groups of active entities sharing a Q number.
		$byQ = [];
		foreach ($pool as $entity) {
			foreach ($entity['q'] as $q) {
				$byQ[$q][] = $entity['id'];
			}
		}
		$sameQPairs = [];
		$archived   = self::archivedByQ(array_keys($byQ));
		foreach ($byQ as $q => $ids) {
			$ids = array_values(array_unique($ids));
			if (count($ids) < 2) {
				continue;
			}
			sort($ids);
			$members = [];
			$posts   = 0;
			foreach ($ids as $id) {
				$members[] = [ 'entity_id' => $id, 'name' => $pool[$id]['name'], 'type' => $pool[$id]['type'], 'posts' => $pool[$id]['posts'] ];
				$posts     = max($posts, $pool[$id]['posts']);
				foreach ($ids as $other) {
					$sameQPairs[min($id, $other) . '-' . max($id, $other)] = true;
				}
			}
			$findings['953:' . strtolower($q)] = [
				'rule'      => 'AEG-KNOW-953',
				'entity_id' => $ids[0],
				'name'      => $pool[$ids[0]]['name'],
				'type'      => $pool[$ids[0]]['type'],
				'posts'     => $posts,
				'q'         => $q,
				'members'   => $members,
				'archived'  => $archived[$q] ?? [],
			];
		}

		// 954: candidate pairs from shared name tokens (blocking), then compared.
		$norm   = [];
		$tokens = [];
		$index  = [];
		foreach ($pool as $id => $entity) {
			$norm[$id]   = self::normalize($entity['name']);
			$tokens[$id] = self::tokens($norm[$id]);
			foreach ($tokens[$id] as $token) {
				if (mb_strlen($token, 'UTF-8') >= 3) {
					$index[mb_substr($token, 0, 4, 'UTF-8')][] = $id;
				}
			}
		}

		$pairs = [];
		foreach ($index as $ids) {
			$ids = array_values(array_unique($ids));
			$n   = count($ids);
			for ($i = 0; $i < $n && count($pairs) < self::MAX_PAIRS; $i++) {
				for ($j = $i + 1; $j < $n && count($pairs) < self::MAX_PAIRS; $j++) {
					$a = min($ids[$i], $ids[$j]);
					$b = max($ids[$i], $ids[$j]);
					$pairs[$a . '-' . $b] = [ $a, $b ];
				}
			}
		}

		$postSets = $pairs === [] ? [] : self::postSets(array_keys($pool));

		foreach ($pairs as $pairKey => [ $a, $b ]) {
			if (isset($sameQPairs[$pairKey]) || isset($decisions['954:' . $pairKey])) {
				continue;
			}
			$ea = $pool[$a];
			$eb = $pool[$b];
			// Different Wikidata items: different entities.
			if ($ea['q'] !== [] && $eb['q'] !== [] && array_intersect($ea['q'], $eb['q']) === []) {
				continue;
			}
			$reason = self::nameSimilarity($norm[$a], $tokens[$a], $norm[$b], $tokens[$b]);
			if ('' === $reason) {
				continue;
			}

			$extra = [];
			if (self::aliasMatch($ea, $norm[$b]) || self::aliasMatch($eb, $norm[$a])) {
				$extra[] = 'alias';
			}
			if (array_intersect($ea['same_as'], $eb['same_as']) !== []) {
				$extra[] = 'same_as';
			}
			if (isset($postSets[$a], $postSets[$b]) && array_intersect_key($postSets[$a], $postSets[$b]) !== []) {
				$extra[] = 'posts';
			}
			$level = ($ea['type'] === $eb['type'] && ('same_tokens' === $reason || $extra !== [])) ? 'check' : 'info';

			$findings['954:' . $pairKey] = [
				'rule'      => 'AEG-KNOW-954',
				'entity_id' => $a,
				'name'      => $ea['name'],
				'type'      => $ea['type'],
				'posts'      => max($ea['posts'], $eb['posts']),
				'posts_self' => $ea['posts'],
				'other'      => [ 'entity_id' => $b, 'name' => $eb['name'], 'type' => $eb['type'], 'posts' => $eb['posts'] ],
				'level'     => $level,
				'reason'    => $reason,
				'extra'     => $extra,
			];
		}

		return $findings;
	}

	/**
	 * How two normalized names are alike: same_tokens (same words in any
	 * order), contained (all words of one are in the other), typo (1–2
	 * letters apart, names of 5+ letters); '' when not alike.
	 *
	 * @param string   $a       Normalized name A.
	 * @param string[] $tokensA Words of A.
	 * @param string   $b       Normalized name B.
	 * @param string[] $tokensB Words of B.
	 *
	 * @return string
	 */
	public static function nameSimilarity(string $a, array $tokensA, string $b, array $tokensB): string
	{
		if ('' === $a || '' === $b) {
			return '';
		}
		$sortedA = $tokensA;
		$sortedB = $tokensB;
		sort($sortedA);
		sort($sortedB);
		if ($sortedA === $sortedB) {
			return 'same_tokens';
		}
		$small = count($tokensA) <= count($tokensB) ? $tokensA : $tokensB;
		$large = count($tokensA) <= count($tokensB) ? $tokensB : $tokensA;
		if ($small !== [] && array_diff($small, $large) === []) {
			return 'contained';
		}
		if (min(mb_strlen($a, 'UTF-8'), mb_strlen($b, 'UTF-8')) >= 5 && self::distance($a, $b) <= 2) {
			return 'typo';
		}
		return '';
	}

	/**
	 * Name for comparison: lower case, ё → е, without quotes and punctuation,
	 * hyphen inside a word removed (parts joined), single spaces.
	 *
	 * @param string $name Name.
	 *
	 * @return string
	 */
	public static function normalize(string $name): string
	{
		$name = str_replace('ё', 'е', mb_strtolower($name, 'UTF-8'));
		$name = (string) preg_replace('/[«»"„“”\'’`.,;:()\[\]!?]+/u', ' ', $name);
		// A hyphen inside a word joins its parts: «северо-западное» is one word,
		// otherwise «Западное …» would look contained in «Северо-западное …».
		$name = (string) preg_replace('/(?<=[\p{L}\p{N}])-(?=[\p{L}\p{N}])/u', '', $name);
		$name = (string) preg_replace('/[\s\x{00A0}\-–—]+/u', ' ', $name);
		return trim($name);
	}

	/**
	 * Words of a normalized name.
	 *
	 * @param string $norm Normalized name.
	 *
	 * @return string[]
	 */
	public static function tokens(string $norm): array
	{
		return '' === $norm ? [] : array_values(array_unique(explode(' ', $norm)));
	}

	/**
	 * Levenshtein distance by letters (multibyte safe: letters mapped to bytes).
	 *
	 * @param string $a String A.
	 * @param string $b String B.
	 *
	 * @return int
	 */
	private static function distance(string $a, string $b): int
	{
		$map = [];
		$enc = static function (string $s) use (&$map): string {
			$out = '';
			foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
				if (! isset($map[$char])) {
					$map[$char] = chr(count($map) % 256);
				}
				$out .= $map[$char];
			}
			return $out;
		};
		return levenshtein($enc($a), $enc($b));
	}

	/**
	 * Whether an alias of an entity equals a normalized name.
	 *
	 * @param array<string, mixed> $entity Entity of the pool.
	 * @param string               $norm   Normalized name.
	 *
	 * @return bool
	 */
	private static function aliasMatch(array $entity, string $norm): bool
	{
		foreach ((array) $entity['aliases'] as $alias) {
			if (self::normalize((string) $alias) === $norm) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Wikidata Q numbers of links.
	 *
	 * @param string[] $sameAs Links.
	 *
	 * @return string[]
	 */
	private static function wikidataIds(array $sameAs): array
	{
		$out = [];
		foreach ($sameAs as $url) {
			if (preg_match('#wikidata\.org/(?:wiki|entity)/(Q\d+)#i', $url, $m)) {
				$out[] = strtoupper($m[1]);
			}
		}
		return array_values(array_unique($out));
	}

	/**
	 * Merged / deprecated entities by Q number (shown next to a 953 group).
	 *
	 * @param string[] $qs Q numbers.
	 *
	 * @return array<string, array<int, array{entity_id: int, name: string, status: string}>>
	 */
	private static function archivedByQ(array $qs): array
	{
		global $wpdb;

		if ($qs === []) {
			return [];
		}
		$rows = $wpdb->get_results(
			"SELECT id, name, status, same_as FROM {$wpdb->prefix}aeg_entities WHERE status IN ('merged', 'deprecated') AND same_as LIKE '%wikidata.org%' LIMIT 2000",
			ARRAY_A
		);
		$wanted = array_flip($qs);
		$out    = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			foreach (self::wikidataIds(self::decodeList($row['same_as'] ?? '')) as $q) {
				if (isset($wanted[$q])) {
					$out[$q][] = [ 'entity_id' => (int) $row['id'], 'name' => (string) $row['name'], 'status' => (string) $row['status'] ];
				}
			}
		}
		return $out;
	}

	/**
	 * Published posts per entity (at most MAX_POSTS_PER_ENTITY), as sets.
	 *
	 * @param int[] $ids Entity IDs.
	 *
	 * @return array<int, array<int, true>>
	 */
	private static function postSets(array $ids): array
	{
		global $wpdb;

		$links = $wpdb->prefix . 'aeg_entity_links';
		$rows  = $wpdb->get_results(
			"SELECT l.entity_id, l.post_id FROM {$links} l INNER JOIN {$wpdb->posts} p ON p.ID = l.post_id WHERE p.post_status = 'publish'",
			ARRAY_A
		);
		$wanted = array_flip($ids);
		$out    = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			$entity = (int) $row['entity_id'];
			if (isset($wanted[$entity]) && count($out[$entity] ?? []) < self::MAX_POSTS_PER_ENTITY) {
				$out[$entity][(int) $row['post_id']] = true;
			}
		}
		return $out;
	}

	/**
	 * Central entities: most other entities sharing published posts.
	 *
	 * @return array<int, array{entity_id: int, name: string, type: string, neighbours: int}>
	 */
	private static function central(): array
	{
		global $wpdb;

		$links    = $wpdb->prefix . 'aeg_entity_links';
		$entities = $wpdb->prefix . 'aeg_entities';
		$rows     = $wpdb->get_results(
			"SELECT a.entity_id, e.name, e.entity_type, COUNT(DISTINCT b.entity_id) AS neighbours
			 FROM {$links} a
			 INNER JOIN {$links} b ON b.post_id = a.post_id AND b.entity_id <> a.entity_id
			 INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id AND p.post_status = 'publish'
			 INNER JOIN {$entities} e ON e.id = a.entity_id AND e.status IN ('verified', 'detected')
			 GROUP BY a.entity_id, e.name, e.entity_type
			 ORDER BY neighbours DESC
			 LIMIT 10",
			ARRAY_A
		);
		$out = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			$out[] = [
				'entity_id'  => (int) $row['entity_id'],
				'name'       => (string) $row['name'],
				'type'       => (string) $row['entity_type'],
				'neighbours' => (int) $row['neighbours'],
			];
		}
		return $out;
	}

	/**
	 * Mark findings new / kept against the previous report.
	 *
	 * @param array<string, array<string, mixed>> $findings Findings.
	 * @param array<string, mixed>|null           $previous Previous report.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function markNew(array $findings, ?array $previous): array
	{
		$before = is_array($previous) && is_array($previous['findings'] ?? null) ? $previous['findings'] : null;
		foreach ($findings as $key => &$finding) {
			$finding['state'] = null === $before ? 'first' : (isset($before[$key]) ? 'kept' : 'new');
		}
		unset($finding);
		return $findings;
	}

	/**
	 * Findings of the previous report that are gone now.
	 *
	 * @param array<string, array<string, mixed>> $findings Findings.
	 * @param array<string, mixed>|null           $previous Previous report.
	 *
	 * @return array<int, array{rule: string, name: string, entity_id: int}>
	 */
	private static function resolved(array $findings, ?array $previous): array
	{
		$before = is_array($previous) && is_array($previous['findings'] ?? null) ? $previous['findings'] : [];
		$out    = [];
		foreach ($before as $key => $finding) {
			if (! isset($findings[$key]) && is_array($finding)) {
				$out[] = [
					'rule'      => (string) ($finding['rule'] ?? ''),
					'name'      => (string) ($finding['name'] ?? ''),
					'entity_id' => (int) ($finding['entity_id'] ?? 0),
				];
			}
		}
		return array_slice($out, 0, self::LIST_MAX);
	}

	/**
	 * Keep at most LIST_MAX findings per rule (most posts first) and the
	 * total per rule.
	 *
	 * @param array<string, array<string, mixed>> $findings Findings.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function limitPerRule(array $findings): array
	{
		uasort($findings, static fn (array $a, array $b): int => [ $a['rule'], -$a['posts'] ] <=> [ $b['rule'], -$b['posts'] ]);
		$count = [];
		$out   = [];
		foreach ($findings as $key => $finding) {
			$rule         = (string) $finding['rule'];
			$count[$rule] = ($count[$rule] ?? 0) + 1;
			if ($count[$rule] <= self::LIST_MAX) {
				$out[$key] = $finding;
			}
		}
		return $out;
	}

	/**
	 * Whether links contain a Wikidata item.
	 *
	 * @param string[] $sameAs Links.
	 *
	 * @return bool
	 */
	private static function hasWikidata(array $sameAs): bool
	{
		foreach ($sameAs as $url) {
			if (preg_match('#wikidata\.org/(?:wiki|entity)/Q\d+#i', $url)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param mixed $raw JSON list.
	 *
	 * @return string[]
	 */
	private static function decodeList($raw): array
	{
		$data = is_string($raw) ? json_decode($raw, true) : null;
		return is_array($data) ? array_values(array_filter(array_map('strval', array_filter($data, 'is_scalar')), static fn (string $s): bool => '' !== trim($s))) : [];
	}

	/**
	 * @param mixed $raw JSON object.
	 *
	 * @return array<string, mixed>
	 */
	private static function decodeMap($raw): array
	{
		$data = is_string($raw) ? json_decode($raw, true) : null;
		return is_array($data) ? $data : [];
	}
}
