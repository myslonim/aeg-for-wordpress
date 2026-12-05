<?php
/**
 * AEG-KNOW-955 «кандидаты в Словарь», step 3a (alpha29-dev; AEG-RULES,
 * «Критерии KNOW-955»): names that occur on the site but are not in the
 * Site Dictionary — a search for gaps in the Dictionary, not an entity
 * detector. AEG creates nothing and changes nothing: the editor decides.
 *
 * Sources (published posts of public types, read from the database, no
 * request to the site):
 * - manual JSON-LD blocks stored in the post text (post_content): nodes of
 *   the entity types AEG shows (as AEG-TECH-022), name of the node, its
 *   type as a hint; SEO plugin blocks are skipped. One post is enough —
 *   the editor marked the entity by hand;
 * - post titles: a person with a patronymic (PersonNameParser, the name in
 *   the nominative) and runs of capitalized words (Cyrillic, Latin,
 *   abbreviations); a single word at the start of a title or clause is
 *   skipped (a sentence capital), titles written in Title Case are skipped.
 *   From two posts.
 *
 * Known names are left out: name and spellings of active entities and of
 * the Site Dictionary entries, with their case forms (WordForms). Case
 * forms of a candidate are joined only when confirmed: a spelling is joined
 * to a candidate when it is one of the forms WordForms builds from the
 * candidate name (WordForms builds forms from the nominative only; no
 * guessing). A deprecated entity with the same name does not hide the
 * candidate, it is shown next to it.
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

use AEG\Entity\Detectors\WordForms;
use AEG\Entity\PersonNameParser;
use AEG\Validator\Schema\JsonLdExtractor;

final class DictionaryCandidates
{
	/** Decision of 955: not for the Site Dictionary. */
	public const DECISION_NOT_DICTIONARY = 'not_for_dictionary';

	/** Least posts by source. */
	private const MIN_MARKUP = 1;
	private const MIN_TITLES = 2;

	/** Candidates kept in the report. */
	private const LIST_MAX = 100;

	/** Posts read per query. */
	private const CHUNK = 200;

	/** Longest run of capitalized words taken from a title. */
	private const MAX_RUN = 6;

	/** Context fragments per candidate, characters around the name. */
	private const CONTEXTS   = 3;
	private const CONTEXT_AROUND = 70;

	/** Entity types AEG shows from the Site Dictionary (as AEG-TECH-022). */
	private const ENTITY_TYPES = [
		'Person', 'Organization', 'Corporation', 'NGO', 'GovernmentOrganization',
		'EducationalOrganization', 'NewsMediaOrganization', 'SportsOrganization',
		'Place', 'Country', 'City', 'State', 'AdministrativeArea', 'Continent',
		'Thing', 'Vehicle', 'VisualArtwork', 'Book', 'CreativeWork',
		'DefinedTerm',
	];

	/** Site Dictionary tabs. */
	private const DICTIONARY_TYPES = [ 'Place', 'Organization', 'Person', 'Thing', 'DefinedTerm' ];

	/**
	 * Find the candidates.
	 *
	 * @param array<int, array<string, mixed>> $pool      Active entities (id, type, name, aliases).
	 * @param array<string, mixed>             $decisions Editor decisions.
	 *
	 * @return array{findings: array<string, array<string, mixed>>, stats: array<string, int>}
	 */
	public static function find(array $pool, array $decisions): array
	{
		$stats = [ 'total' => 0, 'shown' => 0, 'hidden' => 0, 'markup_posts' => 0, 'titles' => 0 ];

		if (! class_exists(WordForms::class)) {
			return [ 'findings' => [], 'stats' => $stats ];
		}

		$known      = self::knownKeys($pool);
		$deprecated = self::deprecatedKeys();

		// Spellings found: key => {name, posts: {source => [post => true]}, types, nominative}.
		$raw    = [];
		$titles = [];

		// Words the site writes in lower case in titles (common words, not names).
		$lower = [];
		foreach (self::titles() as $postId => $title) {
			$titles[$postId] = $title;
			$stats['titles']++;
			if (preg_match_all('/(?<![\p{L}\p{N}])\p{Ll}[\p{L}\-]*/u', html_entity_decode(wp_strip_all_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $words)) {
				foreach ($words[0] as $word) {
					$lower[str_replace('ё', 'е', $word)] = true;
				}
			}
		}

		// Names of the titles; a run at the start of a title may lose its
		// first word ("Генерал-майор Вадим Денисенко") when the rest occurs
		// on its own in another title.
		$found = [];
		$alone = [];
		foreach ($titles as $postId => $title) {
			foreach (self::titleNames($title, $known, $lower) as $name) {
				$found[] = [ $postId, $name ];
				if (null === $name['alt']) {
					$alone[self::key($name['name'])] = true;
				}
			}
		}
		foreach ($found as [ $postId, $name ]) {
			$spelling = null !== $name['alt'] && isset($alone[self::key($name['alt'])]) ? $name['alt'] : $name['name'];
			self::add($raw, $spelling, 'title', $postId, $name['type'], $name['nominative']);
		}
		unset($found, $alone, $lower);

		foreach (self::markupNodes() as $postId => $nodes) {
			$stats['markup_posts']++;
			foreach ($nodes as $node) {
				self::add($raw, $node['name'], 'markup', $postId, $node['type'], true);
			}
		}

		// Known names are not candidates.
		foreach (array_keys($raw) as $key) {
			if (isset($known[$key])) {
				unset($raw[$key]);
			}
		}

		$candidates = self::group($raw);

		$out = [];
		foreach ($candidates as $candidate) {
			$markupPosts = count($candidate['posts']['markup'] ?? []);
			$titlePosts  = count($candidate['posts']['title'] ?? []);
			if ($markupPosts < self::MIN_MARKUP && $titlePosts < self::MIN_TITLES) {
				continue;
			}

			$allPosts = [];
			foreach ($candidate['posts'] as $posts) {
				$allPosts += $posts;
			}
			$count = count($allPosts);
			$key   = '955:' . substr(md5($candidate['key']), 0, 12);

			$review   = null;
			$decision = $decisions[$key] ?? null;
			if (is_array($decision) && self::DECISION_NOT_DICTIONARY === ($decision['decision'] ?? '')) {
				$base = max(1, (int) ($decision['posts'] ?? 0));
				if ($count < 2 * $base) {
					$stats['hidden']++;
					continue;
				}
				$review = [ 'posts' => $base, 'at' => (string) ($decision['at'] ?? ''), 'user' => (int) ($decision['user'] ?? 0) ];
			}

			$deprecatedIds = [];
			foreach ($candidate['keys'] as $spellingKey) {
				foreach ($deprecated[$spellingKey] ?? [] as $id => $name) {
					$deprecatedIds[$id] = [ 'entity_id' => $id, 'name' => $name ];
				}
			}

			$sources = [];
			if ($markupPosts > 0) {
				$sources[] = 'markup';
			}
			if ($titlePosts > 0) {
				$sources[] = 'title';
			}

			$out[$key] = [
				'rule'       => 'AEG-KNOW-955',
				'entity_id'  => 0,
				'name'       => $candidate['name'],
				'type'       => implode(' / ', array_keys($candidate['types'])),
				'posts'      => $count,
				'variants'   => array_slice($candidate['variants'], 0, 10),
				'sources'    => $sources,
				'post_ids'   => array_slice(array_keys($allPosts), 0, 20),
				'markup_ids' => array_slice(array_keys($candidate['posts']['markup'] ?? []), 0, 20),
				'spellings'  => array_merge([ $candidate['name'] ], $candidate['variants']),
				'deprecated' => array_values($deprecatedIds),
				'review'     => $review,
			];
		}

		uasort($out, static fn (array $a, array $b): int => [ -$a['posts'], mb_strtolower($a['name'], 'UTF-8') ] <=> [ -$b['posts'], mb_strtolower($b['name'], 'UTF-8') ]);

		$stats['total'] = count($out);
		$out            = array_slice($out, 0, self::LIST_MAX, true);
		$stats['shown'] = count($out);

		foreach ($out as &$finding) {
			$finding['contexts'] = self::contexts($finding, $titles);
			unset($finding['spellings'], $finding['markup_ids']);
		}
		unset($finding);

		return [ 'findings' => $out, 'stats' => $stats ];
	}

	/**
	 * Comparison key of a name: the audit normalization (lower case, ё/е,
	 * quotes, hyphen inside a word joined), words in alphabetical order.
	 *
	 * @param string $name Name.
	 *
	 * @return string
	 */
	public static function key(string $name): string
	{
		$name  = html_entity_decode(wp_strip_all_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$words = KnowledgeGraphAudit::tokens(KnowledgeGraphAudit::normalize($name));
		sort($words);
		return implode(' ', $words);
	}

	/**
	 * Record one spelling found in a post.
	 *
	 * @param array<string, array<string, mixed>> $raw        Spellings.
	 * @param string                              $name       Spelling.
	 * @param string                              $source     markup | title.
	 * @param int                                 $postId     Post ID.
	 * @param string                              $type       Type hint ('' unknown).
	 * @param bool                                $nominative Name surely in the nominative.
	 *
	 * @return void
	 */
	private static function add(array &$raw, string $name, string $source, int $postId, string $type, bool $nominative): void
	{
		$name = trim((string) preg_replace('/\s+/u', ' ', $name));
		$key  = self::key($name);
		if ('' === $key || mb_strlen(str_replace(' ', '', $key), 'UTF-8') < 2) {
			return;
		}
		if (! isset($raw[$key])) {
			$raw[$key] = [ 'key' => $key, 'name' => $name, 'posts' => [], 'types' => [], 'nominative' => false ];
		} elseif ('markup' === $source && 'markup' !== self::firstSource($raw[$key])) {
			// The spelling of the manual markup is shown first.
			$raw[$key]['name'] = $name;
		}
		$raw[$key]['posts'][$source][$postId] = true;
		if ('' !== $type) {
			$raw[$key]['types'][$type] = true;
		}
		$raw[$key]['nominative'] = $raw[$key]['nominative'] || $nominative;
	}

	/**
	 * @param array<string, mixed> $entry Spelling.
	 *
	 * @return string
	 */
	private static function firstSource(array $entry): string
	{
		return isset($entry['posts']['markup']) ? 'markup' : 'title';
	}

	/**
	 * Join spellings into candidates: a spelling joins a candidate when it is
	 * one of the case forms WordForms builds from the candidate name.
	 * Candidates in the nominative (manual markup, a person from a title)
	 * come first, then by posts.
	 *
	 * @param array<string, array<string, mixed>> $raw Spellings.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function group(array $raw): array
	{
		$order = array_values($raw);
		usort($order, static function (array $a, array $b): int {
			$postsA = 0;
			foreach ($a['posts'] as $posts) {
				$postsA += count($posts);
			}
			$postsB = 0;
			foreach ($b['posts'] as $posts) {
				$postsB += count($posts);
			}
			return [ $a['nominative'] ? 0 : 1, -$postsA, $a['key'] ] <=> [ $b['nominative'] ? 0 : 1, -$postsB, $b['key'] ];
		});

		$taken      = [];
		$candidates = [];
		foreach ($order as $head) {
			if (isset($taken[$head['key']])) {
				continue;
			}
			$taken[$head['key']] = true;

			$candidate = [
				'key'      => $head['key'],
				'name'     => $head['name'],
				'variants' => [],
				'keys'     => [ $head['key'] ],
				'posts'    => $head['posts'],
				'types'    => $head['types'],
			];

			foreach (self::formKeys($head['name'], array_keys($head['types'])) as $formKey) {
				if ($formKey === $head['key'] || isset($taken[$formKey]) || ! isset($raw[$formKey])) {
					continue;
				}
				$taken[$formKey]       = true;
				$form                  = $raw[$formKey];
				$candidate['variants'][] = $form['name'];
				$candidate['keys'][]     = $formKey;
				foreach ($form['posts'] as $source => $posts) {
					$candidate['posts'][$source] = ($candidate['posts'][$source] ?? []) + $posts;
				}
				$candidate['types'] += $form['types'];
			}

			$candidates[] = $candidate;
		}

		return $candidates;
	}

	/**
	 * Keys of the case forms of a name, by the type hints (unknown type: the
	 * forms of a person and of a name).
	 *
	 * @param string   $name  Name.
	 * @param string[] $types Type hints.
	 *
	 * @return string[]
	 */
	private static function formKeys(string $name, array $types): array
	{
		$kinds = [];
		foreach ($types as $type) {
			$kinds[self::kind($type)] = true;
		}
		if ($kinds === []) {
			$kinds = [ WordForms::PERSON => true, WordForms::NAME => true ];
		}
		$keys = [];
		foreach (array_keys($kinds) as $kind) {
			foreach (WordForms::forms($name, (string) $kind) as $form) {
				$keys[self::key($form)] = true;
			}
		}
		return array_keys($keys);
	}

	/**
	 * WordForms kind of a schema type.
	 *
	 * @param string $type Schema.org type.
	 *
	 * @return string
	 */
	private static function kind(string $type): string
	{
		if ('Person' === $type) {
			return WordForms::PERSON;
		}
		if ('DefinedTerm' === $type) {
			return WordForms::TERM;
		}
		return WordForms::NAME;
	}

	/**
	 * Keys of the names AEG knows: names and spellings of active entities
	 * and of the active Site Dictionary entries, with their case forms.
	 *
	 * @param array<int, array<string, mixed>> $pool Active entities.
	 *
	 * @return array<string, true>
	 */
	private static function knownKeys(array $pool): array
	{
		$names = []; // spelling => kind
		foreach ($pool as $entity) {
			$kind = self::kind((string) ($entity['type'] ?? ''));
			foreach (array_merge([ (string) ($entity['name'] ?? '') ], (array) ($entity['aliases'] ?? [])) as $name) {
				$names[(string) $name][$kind] = true;
			}
		}

		if (class_exists('\AEG\Repository\DictionaryRepository')) {
			$repository = new \AEG\Repository\DictionaryRepository();
			foreach (self::DICTIONARY_TYPES as $type) {
				$kind = self::kind($type);
				foreach ($repository->findAllByType($type) as $entry) {
					foreach (self::entrySpellings((array) $entry) as $name) {
						$names[$name][$kind] = true;
					}
				}
			}
		}

		return self::keysWithForms($names);
	}

	/**
	 * Keys of deprecated entities (name, spellings, case forms) => [id => name].
	 *
	 * @return array<string, array<int, string>>
	 */
	private static function deprecatedKeys(): array
	{
		global $wpdb;

		$rows = $wpdb->get_results(
			"SELECT id, entity_type, name, metadata FROM {$wpdb->prefix}aeg_entities WHERE status = 'deprecated' LIMIT 2000",
			ARRAY_A
		);
		$out = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			$meta  = json_decode((string) ($row['metadata'] ?? ''), true);
			$names = [ (string) $row['name'] => true ];
			foreach (is_array($meta) ? (array) ($meta['aliases'] ?? []) : [] as $alias) {
				if (is_string($alias) && '' !== trim($alias)) {
					$names[$alias] = true;
				}
			}
			$kind = self::kind((string) $row['entity_type']);
			foreach (array_keys($names) as $name) {
				$name = (string) $name;
				foreach (array_merge([ $name ], WordForms::forms($name, $kind)) as $spelling) {
					$key = self::key($spelling);
					if ('' !== $key) {
						$out[$key][(int) $row['id']] = (string) $row['name'];
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Keys of spellings and their case forms.
	 *
	 * @param array<string, array<string, true>> $names Spelling => kinds.
	 *
	 * @return array<string, true>
	 */
	private static function keysWithForms(array $names): array
	{
		$keys = [];
		foreach ($names as $name => $kinds) {
			$name = trim((string) $name);
			if ('' === $name) {
				continue;
			}
			$keys[self::key($name)] = true;
			foreach (array_keys($kinds) as $kind) {
				foreach (WordForms::forms($name, (string) $kind) as $form) {
					$keys[self::key($form)] = true;
				}
			}
		}
		unset($keys['']);
		return $keys;
	}

	/**
	 * Canonical name and spellings of a Site Dictionary entry.
	 *
	 * @param array<string, mixed> $entry Entry.
	 *
	 * @return string[]
	 */
	private static function entrySpellings(array $entry): array
	{
		$list     = [ (string) ($entry['canonical'] ?? '') ];
		$variants = $entry['variants'] ?? [];
		if (is_string($variants)) {
			$decoded  = json_decode($variants, true);
			$variants = is_array($decoded) ? $decoded : [ $variants ];
		}
		foreach ((array) $variants as $variant) {
			if (is_scalar($variant)) {
				$list[] = (string) $variant;
			}
		}
		return array_values(array_filter(array_map('trim', $list), static fn (string $s): bool => '' !== $s));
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
	 * Titles of published posts, by ID.
	 *
	 * @return \Generator<int, string>
	 */
	private static function titles(): \Generator
	{
		global $wpdb;

		$types        = self::postTypes();
		$placeholders = implode(',', array_fill(0, count($types), '%s'));
		$lastId       = 0;
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_title FROM {$wpdb->posts}
					 WHERE post_status = 'publish' AND post_type IN ({$placeholders}) AND ID > %d
					 ORDER BY ID ASC LIMIT %d",
					...array_merge($types, [ $lastId, self::CHUNK * 5 ])
				),
				ARRAY_A
			);
			$rows = is_array($rows) ? $rows : [];
			foreach ($rows as $row) {
				$lastId = (int) $row['ID'];
				yield $lastId => (string) $row['post_title'];
			}
		} while (count($rows) === self::CHUNK * 5);
	}

	/**
	 * Entity nodes of the manual JSON-LD blocks in the text of published
	 * posts, by post ID: [{name, type}].
	 *
	 * @return \Generator<int, array<int, array{name: string, type: string}>>
	 */
	private static function markupNodes(): \Generator
	{
		global $wpdb;

		$types        = self::postTypes();
		$placeholders = implode(',', array_fill(0, count($types), '%s'));
		$lastId       = 0;
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content FROM {$wpdb->posts}
					 WHERE post_status = 'publish' AND post_type IN ({$placeholders}) AND ID > %d
					   AND post_content LIKE %s
					 ORDER BY ID ASC LIMIT %d",
					...array_merge($types, [ $lastId, '%' . $wpdb->esc_like('application/ld+json') . '%', self::CHUNK ])
				),
				ARRAY_A
			);
			$rows = is_array($rows) ? $rows : [];
			foreach ($rows as $row) {
				$lastId = (int) $row['ID'];
				$nodes  = self::entityNodes((string) $row['post_content']);
				if ($nodes !== []) {
					yield $lastId => $nodes;
				}
			}
		} while (count($rows) === self::CHUNK);
	}

	/**
	 * Entity nodes (name, first entity type) of the JSON-LD blocks of a text;
	 * SEO plugin blocks skipped; nested nodes (author, about…) included.
	 *
	 * @param string $content Post text.
	 *
	 * @return array<int, array{name: string, type: string}>
	 */
	public static function entityNodes(string $content): array
	{
		if (! preg_match_all('#<script([^>]*)type=["\']application/ld\+json["\']([^>]*)>(.*?)</script>#is', $content, $matches, PREG_SET_ORDER)) {
			return [];
		}
		$out = [];
		foreach ($matches as $match) {
			$attributes = $match[1] . ' ' . $match[2];
			$raw        = html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
			if (1 === preg_match('#yoast-schema-graph|rank-math-schema|aioseo-schema#i', $attributes)
				|| str_contains($raw, '/#/schema/')
				|| str_contains($raw, '#richSnippet')
			) {
				continue;
			}
			$decoded = json_decode($raw, true);
			if (is_array($decoded)) {
				self::walk($decoded, $out, 0);
			}
		}
		return $out;
	}

	/**
	 * Collect entity nodes of a decoded JSON-LD value.
	 *
	 * @param array<mixed>                                  $value Value.
	 * @param array<int, array{name: string, type: string}> $out   Nodes.
	 * @param int                                           $depth Depth.
	 *
	 * @return void
	 */
	private static function walk(array $value, array &$out, int $depth): void
	{
		if ($depth > 8) {
			return;
		}
		if (! array_is_list($value)) {
			$types = array_values(array_intersect(JsonLdExtractor::typesOf($value), self::ENTITY_TYPES));
			$name  = $value['name'] ?? null;
			if ($types !== [] && is_string($name) && '' !== trim(wp_strip_all_tags($name))) {
				$out[] = [ 'name' => trim(wp_strip_all_tags(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 'type' => self::baseType($types[0]) ];
			}
		}
		foreach ($value as $item) {
			if (is_array($item)) {
				self::walk($item, $out, $depth + 1);
			}
		}
	}

	/**
	 * Site Dictionary tab of a schema type.
	 *
	 * @param string $type Schema.org type.
	 *
	 * @return string
	 */
	private static function baseType(string $type): string
	{
		if (in_array($type, [ 'Organization', 'Corporation', 'NGO', 'GovernmentOrganization', 'EducationalOrganization', 'NewsMediaOrganization', 'SportsOrganization' ], true)) {
			return 'Organization';
		}
		if (in_array($type, [ 'Place', 'Country', 'City', 'State', 'AdministrativeArea', 'Continent' ], true)) {
			return 'Place';
		}
		if (in_array($type, [ 'Person', 'DefinedTerm' ], true)) {
			return $type;
		}
		return 'Thing';
	}

	/**
	 * Names in a post title: a person with a patronymic (nominative, type
	 * Person), then runs of capitalized words. Not taken: a single word at
	 * the start of a title or clause, Roman numbers, a single adjective
	 * (part of a longer name: «Военной академии»), words the site writes in
	 * lower case in other titles (common words), Title Case titles. A run at
	 * the start keeps in "alt" the run without its first word.
	 *
	 * @param string              $title Title.
	 * @param array<string, true> $known Known keys.
	 * @param array<string, true> $lower Words written in lower case in titles (ё = е).
	 *
	 * @return array<int, array{name: string, type: string, nominative: bool, alt: string|null}>
	 */
	public static function titleNames(string $title, array $known, array $lower = []): array
	{
		$title = html_entity_decode(wp_strip_all_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$title = trim((string) preg_replace('/\s+/u', ' ', $title));
		if ('' === $title) {
			return [];
		}

		$out    = [];
		$person = class_exists(PersonNameParser::class) ? PersonNameParser::parse($title) : null;
		if (is_array($person) && '' !== ($person['canonical'] ?? '')) {
			$out[] = [ 'name' => (string) $person['canonical'], 'type' => 'Person', 'nominative' => true, 'alt' => null ];
			// The words of the person are not taken again as a run.
			foreach (explode(' ', (string) $person['canonical']) as $word) {
				$title = (string) preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u', ' . ', $title);
			}
		}

		if (! preg_match_all('/[\p{L}\p{N}]+(?:[\-\x{2010}\x{2011}\'’][\p{L}\p{N}]+)*/u', $title, $matches, PREG_OFFSET_CAPTURE)) {
			return $out;
		}
		$words = $matches[0];

		// Title Case (most words capitalized): runs say nothing there.
		$capitals = 0;
		foreach ($words as [ $word ]) {
			if (self::isCapitalized($word)) {
				$capitals++;
			}
		}
		if (count($words) >= 5 && $capitals / count($words) >= 0.7) {
			return $out;
		}

		$run      = [];
		$runStart = false;
		$previous = 0; // byte offset after the previous word
		$isLower  = static fn (string $word): bool => isset($lower[str_replace('ё', 'е', mb_strtolower($word, 'UTF-8'))]);
		$flush    = static function () use (&$run, &$runStart, &$out, $known, $isLower): void {
			$words = $run;
			$start = $runStart;
			$run   = [];

			// The first word of a title or clause is capitalized by position: a
			// word the site writes in lower case elsewhere ("С Днем", "Указ
			// …") or a compound with a lower-case tail ("Генерал-майор …") is
			// not part of the name.
			if ($start && count($words) >= 2
				&& ($isLower($words[0]) || 1 === preg_match('/^\p{Lu}[\p{L}]*-\p{Ll}/u', $words[0]))
			) {
				array_shift($words);
				$start = false;
			}

			// A Roman number before a name is a number of an event, not a part
			// of the name: "VII Республиканский смотр", "Итоги II
			// Республиканского…" (after a name it stays: "Artemis II", "Папа Лев
			// XIV"). After the first word is dropped, so it is checked too.
			while (count($words) >= 2 && 1 === preg_match('/^[IVXLCDM]+$/', $words[0])) {
				array_shift($words);
				$start = false;
			}

			$n = count($words);
			if (0 === $n || $n > self::MAX_RUN) {
				return;
			}
			if (1 === $n) {
				$word = $words[0];
				$abbr = self::isAbbreviation($word);
				if (($start && ! $abbr)                                       // a sentence capital
					|| (mb_strlen($word, 'UTF-8') < 3 && ! $abbr)
					|| 1 === preg_match('/^[IVXLCDM]+$/', $word)                 // a Roman number: III, VIII
					|| (! $abbr && $isLower($word))                              // a common word: Днем, Октября
					|| (! $abbr && self::isAdjective($word))                     // part of a name: Военной, Минского
				) {
					return;
				}
			} else {
				$all = true;
				foreach ($words as $word) {
					$all = $all && ! self::isAbbreviation($word) && $isLower($word);
				}
				if ($all) {
					return; // common words only: "Днем Государственного"
				}
				if ($start && isset($known[self::key(implode(' ', array_slice($words, 1)))])) {
					return; // a word before a known name: "Генерал Чаус Петр Григорьевич"
				}
			}
			$out[] = [
				'name'       => implode(' ', $words),
				'type'       => '',
				'nominative' => false,
				'alt'        => $start && $n >= 2 ? implode(' ', array_slice($words, 1)) : null,
			];
		};

		foreach ($words as [ $word, $offset ]) {
			$between = substr($title, $previous, $offset - $previous);
			$start   = 0 === $previous || 1 === preg_match('/[.!?:;«»"„“”()\[\]—–]|\s[\-‐]\s/u', $between);
			$broken  = $start || 1 === preg_match('/[,\/|]/u', $between);
			if ($broken) {
				$flush();
			}
			if (self::isCapitalized($word) && ! ctype_digit($word)) {
				if ($run === []) {
					$runStart = $start;
				}
				$run[] = $word;
			} else {
				$flush();
			}
			$previous = $offset + strlen($word);
		}
		$flush();

		return $out;
	}

	/**
	 * A Russian adjective by its ending (Военной, Минского, Республиканская),
	 * five letters or more.
	 *
	 * @param string $word Word.
	 *
	 * @return bool
	 */
	private static function isAdjective(string $word): bool
	{
		$lower = mb_strtolower($word, 'UTF-8');
		return mb_strlen($lower, 'UTF-8') >= 5
			&& 1 === preg_match('/^[\p{Cyrillic}\-]+$/u', $lower)
			&& 1 === preg_match('/(?:ый|ий|ой|ая|яя|ое|ее|ые|ие|ого|его|ому|ему|ых|их|ую|юю|ым|им)$/u', $lower);
	}

	/**
	 * Starts with a capital letter.
	 *
	 * @param string $word Word.
	 *
	 * @return bool
	 */
	private static function isCapitalized(string $word): bool
	{
		return 1 === preg_match('/^\p{Lu}/u', $word);
	}

	/**
	 * Capitals only, two letters or more (ООН, NASA, ВС).
	 *
	 * @param string $word Word.
	 *
	 * @return bool
	 */
	private static function isAbbreviation(string $word): bool
	{
		return 1 === preg_match('/^\p{Lu}[\p{Lu}\p{N}\-]+$/u', $word);
	}

	/**
	 * 2–3 fragments from different posts: the title when a spelling is in it,
	 * else a piece of the text around the name, else the title marked "only in
	 * the markup".
	 *
	 * @param array<string, mixed> $finding Candidate.
	 * @param array<int, string>   $titles  Titles by post ID.
	 *
	 * @return array<int, array{post_id: int, title: string, text: string, where: string}>
	 */
	private static function contexts(array $finding, array $titles): array
	{
		$spellings = array_values(array_filter(array_map('strval', (array) $finding['spellings'])));
		$markup    = array_flip(array_map('intval', (array) $finding['markup_ids']));
		$out       = [];
		foreach ((array) $finding['post_ids'] as $postId) {
			if (count($out) >= self::CONTEXTS) {
				break;
			}
			$postId = (int) $postId;
			$title  = html_entity_decode(wp_strip_all_tags((string) ($titles[$postId] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');

			if (null !== self::position($title, $spellings)) {
				$out[] = [ 'post_id' => $postId, 'title' => $title, 'text' => $title, 'where' => 'title' ];
				continue;
			}

			$content = (string) get_post_field('post_content', $postId, 'raw');
			$content = (string) preg_replace('#<script[^>]*>.*?</script>#is', ' ', $content);
			$text    = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			$found   = self::position($text, $spellings);
			if (null !== $found) {
				[ $at, $length ] = $found;
				$from  = max(0, $at - self::CONTEXT_AROUND);
				$piece = mb_substr($text, $from, $length + 2 * self::CONTEXT_AROUND, 'UTF-8');
				$out[] = [
					'post_id' => $postId,
					'title'   => $title,
					'text'    => ($from > 0 ? '…' : '') . $piece . ($from + $length + 2 * self::CONTEXT_AROUND < mb_strlen($text, 'UTF-8') ? '…' : ''),
					'where'   => 'text',
				];
			} else {
				$out[] = [ 'post_id' => $postId, 'title' => $title, 'text' => '', 'where' => isset($markup[$postId]) ? 'markup' : 'title' ];
			}
		}
		return $out;
	}

	/**
	 * First position of a spelling in a text (case-insensitive, ё = е), as
	 * [character offset, length], or null.
	 *
	 * @param string   $text      Text.
	 * @param string[] $spellings Spellings.
	 *
	 * @return array{0: int, 1: int}|null
	 */
	private static function position(string $text, array $spellings): ?array
	{
		$haystack = str_replace('ё', 'е', mb_strtolower($text, 'UTF-8'));
		$best     = null;
		foreach ($spellings as $spelling) {
			$needle = str_replace('ё', 'е', mb_strtolower(trim($spelling), 'UTF-8'));
			if ('' === $needle) {
				continue;
			}
			$at = mb_strpos($haystack, $needle, 0, 'UTF-8');
			if (false !== $at && (null === $best || $at < $best[0])) {
				$best = [ (int) $at, mb_strlen($needle, 'UTF-8') ];
			}
		}
		return $best;
	}
}
