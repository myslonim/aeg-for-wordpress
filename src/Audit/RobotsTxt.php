<?php
/**
 * robots.txt parser and evaluator for AEG-AI-400 (alpha29-dev, AEO/GEO stage
 * 3 step 1; AEG-RULES v1.14, domain AI). Read only: nothing is written.
 *
 * Rules (Robots Exclusion Protocol, RFC 9309, as Google and others apply it):
 * - a group is one or more User-agent lines followed by its rules; a
 *   User-agent line after a rule starts a new group; lines of other kinds
 *   (Sitemap, Host, Clean-param, Crawl-delay) do not end a group;
 * - a bot uses every group that names its token (case-insensitive) — such
 *   groups are joined — and only them; without such a group it uses the
 *   groups of "*"; without those, everything is allowed;
 * - of the rules matching a path the longest one wins; on equal length
 *   Allow wins; "*" in a path matches any characters, "$" ends the path;
 *   an empty Disallow allows everything.
 *
 * Status of a bot: "blocked" — the root "/" is disallowed (the whole site is
 * closed, single Allow exceptions do not change that); "partial" — the root
 * is allowed and some paths are disallowed; "allowed" — nothing is
 * disallowed. Every status comes with its evidence: the group used and
 * its rules with line numbers.
 *
 * No WordPress function is used: the class can be tested on its own.
 *
 * @package AEG\Audit
 * @since   1.0.0-alpha29
 */

declare(strict_types=1);

namespace AEG\Audit;

final class RobotsTxt
{
	/** Status: nothing is disallowed. */
	public const ALLOWED = 'allowed';

	/** Status: some paths are disallowed, the root is allowed. */
	public const PARTIAL = 'partial';

	/** Status: the root is disallowed — the whole site is closed. */
	public const BLOCKED = 'blocked';

	/** Longest text parsed (bytes); Google reads 500 KiB. */
	public const MAX_BYTES = 512000;

	/**
	 * Groups of a robots.txt.
	 *
	 * @param string $text robots.txt.
	 *
	 * @return array<int, array{agents: string[], lines: int[], rules: array<int, array{type: string, path: string, line: int}>}>
	 */
	public static function parse(string $text): array
	{
		$text   = substr($text, 0, self::MAX_BYTES);
		$text   = (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);
		$lines  = preg_split('/\r\n|\r|\n/', $text) ?: [];
		$groups = [];
		$group  = null;
		$rules  = false; // the current group already has a rule

		foreach ($lines as $index => $line) {
			$number = $index + 1;
			$hash   = strpos($line, '#');
			if (false !== $hash) {
				$line = substr($line, 0, $hash);
			}
			$line = trim($line);
			if ('' === $line || false === strpos($line, ':')) {
				continue;
			}
			[ $key, $value ] = array_map('trim', explode(':', $line, 2));
			$key = strtolower($key);

			if ('user-agent' === $key) {
				if (null === $group || $rules) {
					if (null !== $group) {
						$groups[] = $group;
					}
					$group = [ 'agents' => [], 'lines' => [], 'rules' => [] ];
					$rules = false;
				}
				$agent = strtolower(trim((string) preg_replace('#/.*$#', '', $value)));
				if ('' !== $agent) {
					$group['agents'][] = $agent;
					$group['lines'][]  = $number;
				}
				continue;
			}

			if ('allow' === $key || 'disallow' === $key) {
				if (null === $group) {
					continue; // a rule before any User-agent belongs to no group
				}
				$rules = true;
				$group['rules'][] = [ 'type' => $key, 'path' => $value, 'line' => $number ];
			}
		}
		if (null !== $group) {
			$groups[] = $group;
		}

		return $groups;
	}

	/**
	 * Groups a bot uses: its own (joined), else "*", else none.
	 *
	 * @param array<int, array<string, mixed>> $groups Groups.
	 * @param string                           $token  Bot token.
	 *
	 * @return array{by: string, lines: int[], rules: array<int, array{type: string, path: string, line: int}>}
	 */
	public static function groupFor(array $groups, string $token): array
	{
		$token = strtolower(trim($token));
		foreach ([ $token, '*' ] as $wanted) {
			$lines = [];
			$rules = [];
			foreach ($groups as $group) {
				$at = array_search($wanted, $group['agents'], true);
				if (false !== $at) {
					$lines[] = (int) $group['lines'][$at];
					$rules   = array_merge($rules, $group['rules']);
				}
			}
			if ($lines !== []) {
				usort($rules, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);
				return [ 'by' => '*' === $wanted ? 'all' : 'own', 'lines' => $lines, 'rules' => $rules ];
			}
		}
		return [ 'by' => 'none', 'lines' => [], 'rules' => [] ];
	}

	/**
	 * The rule deciding a path (longest match, Allow on a tie), or null when
	 * no rule matches (allowed).
	 *
	 * @param array<int, array{type: string, path: string, line: int}> $rules Rules.
	 * @param string                                                  $path  Path.
	 *
	 * @return array{type: string, path: string, line: int}|null
	 */
	public static function decisive(array $rules, string $path): ?array
	{
		$best = null;
		foreach ($rules as $rule) {
			if ('' === $rule['path'] || ! self::matches($rule['path'], $path)) {
				continue;
			}
			$length = strlen($rule['path']);
			if (null === $best
				|| $length > strlen($best['path'])
				|| ($length === strlen($best['path']) && 'allow' === $rule['type'] && 'allow' !== $best['type'])
			) {
				$best = $rule;
			}
		}
		return $best;
	}

	/**
	 * Whether a path is allowed by the rules.
	 *
	 * @param array<int, array{type: string, path: string, line: int}> $rules Rules.
	 * @param string                                                  $path  Path.
	 *
	 * @return bool
	 */
	public static function allows(array $rules, string $path): bool
	{
		$rule = self::decisive($rules, $path);
		return null === $rule || 'allow' === $rule['type'];
	}

	/**
	 * Status of a bot with its evidence.
	 *
	 * @param array<int, array<string, mixed>> $groups Groups.
	 * @param string                           $token  Bot token.
	 *
	 * @return array{status: string, by: string, lines: int[], decisive: array{type: string, path: string, line: int}|null, rules: array<int, array{type: string, path: string, line: int}>, disallows: int}
	 */
	public static function statusFor(array $groups, string $token): array
	{
		$group     = self::groupFor($groups, $token);
		$disallows = 0;
		foreach ($group['rules'] as $rule) {
			if ('disallow' === $rule['type'] && '' !== $rule['path']) {
				$disallows++;
			}
		}
		$decisive = self::decisive($group['rules'], '/');
		if (null !== $decisive && 'disallow' === $decisive['type']) {
			$status = self::BLOCKED;
		} elseif ($disallows > 0) {
			$status = self::PARTIAL;
		} else {
			$status = self::ALLOWED;
		}
		return [
			'status'    => $status,
			'by'        => $group['by'],
			'lines'     => $group['lines'],
			'decisive'  => $decisive,
			'rules'     => $group['rules'],
			'disallows' => $disallows,
		];
	}

	/**
	 * Whether a rule path matches a URL path ("*" any characters, "$" end).
	 *
	 * @param string $pattern Rule path.
	 * @param string $path    URL path.
	 *
	 * @return bool
	 */
	public static function matches(string $pattern, string $path): bool
	{
		$anchored = '$' === substr($pattern, -1);
		if ($anchored) {
			$pattern = substr($pattern, 0, -1);
		}
		$regex = '';
		foreach (explode('*', $pattern) as $i => $part) {
			$regex .= ($i > 0 ? '.*' : '') . preg_quote($part, '#');
		}
		return 1 === preg_match('#^' . $regex . ($anchored ? '$' : '') . '#s', $path);
	}
}
