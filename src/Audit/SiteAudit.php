<?php
/**
 * Site audit (alpha29-dev, AEO/GEO stage 3; AEG-RULES v1.14, domain AI,
 * «Критерии этапа 3»): site-level checks for AI systems, run from the screen
 * «AEG → Аудит сайта» by a button. Step 1: AEG-AI-400 — access of AI bots
 * in robots.txt. Step 2: AEG-AGENT-502 — llms.txt structure (the file in the
 * site root, else the address /llms.txt of the site itself). Step 3: manual
 * markup summary — SCHEMA-012, TECH-021, TECH-022 from the last bulk run of
 * the Validator, without opening pages.
 *
 * Read only: robots.txt, the site and its posts are never changed, the
 * Score of posts is not touched. The report is stored apart from the post
 * reports (OPTION_REPORT); a short lock keeps two runs from overlapping.
 *
 * robots.txt is read without a request to the site: the physical file in
 * the site root (it is what the web server gives to bots), else the virtual
 * one WordPress builds (the same text as do_robots(), with the `robots_txt`
 * filter of WordPress and SEO plugins).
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

final class SiteAudit
{
	/** Option: last report (not autoloaded). */
	public const OPTION_REPORT = 'aeg_site_audit';

	/** Transient: run lock. */
	private const LOCK = 'aeg_site_audit_lock';

	/** Lock lifetime, seconds. */
	private const LOCK_TTL = 60;

	/**
	 * Run the audit and store the report; null when a run is in progress.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function run(): ?array
	{
		if (false !== get_transient(self::LOCK)) {
			return null;
		}
		set_transient(self::LOCK, time(), self::LOCK_TTL);

		try {
			$previous = self::report();
			$report   = [
				'version'      => 1,
				'finished_gmt' => gmdate('Y-m-d H:i:s'),
				'previous_at'  => is_array($previous) ? ($previous['finished_gmt'] ?? null) : null,
				'robots'       => self::robots(),
				'llms'         => self::llms(),
				'markup'       => self::markup(),
			];
			update_option(self::OPTION_REPORT, $report, false);
		} finally {
			delete_transient(self::LOCK);
		}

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
	 * AEG-AI-400: robots.txt and the status of every AI bot.
	 *
	 * @return array<string, mixed>
	 */
	private static function robots(): array
	{
		[ $source, $text ] = self::readRobots();
		if (null === $text) {
			return [ 'rule' => 'AEG-AI-400', 'result' => 'NOT_APPLICABLE', 'source' => $source, 'bots' => [] ];
		}

		$groups = RobotsTxt::parse($text);
		$bots   = [];
		$fail   = false;
		foreach (AiBots::all() as $token => $bot) {
			$status = RobotsTxt::statusFor($groups, $token);
			$bots[$token] = $bot + $status;
			if (AiBots::SEARCH === $bot['purpose'] && RobotsTxt::BLOCKED === $status['status']) {
				$fail = true;
			}
		}

		return [
			'rule'         => 'AEG-AI-400',
			'result'       => $fail ? 'FAIL' : 'PASS',
			'source'       => $source,
			'bytes'        => strlen($text),
			'truncated'    => strlen($text) > RobotsTxt::MAX_BYTES,
			'groups'       => count($groups),
			'lines'        => array_slice(preg_split('/\r\n|\r|\n/', substr($text, 0, RobotsTxt::MAX_BYTES)) ?: [], 0, 2000),
			'list_version' => AiBots::LIST_VERSION,
			'bots'         => $bots,
		];
	}

	/** Rules of the manual markup summary (stage 3 step 3). */
	public const MARKUP_RULES = [ 'AEG-SCHEMA-012', 'AEG-TECH-021', 'AEG-TECH-022' ];

	/** Posts listed per rule in the summary. */
	private const MARKUP_LIST_MAX = 100;

	/**
	 * Manual markup summary (stage 3 step 3): the results of the last bulk
	 * run of the Validator for SCHEMA-012, TECH-021, TECH-022 — pages per
	 * rule and the list of pages. Only what the bulk run stored (rule IDs per
	 * post): no page is opened, no rule is run again, the bulk run is never
	 * started from here, nothing is concluded beyond the three rules.
	 *
	 * @return array<string, mixed>
	 */
	private static function markup(): array
	{
		$bulk = class_exists('\AEG\Validator\BulkValidator') ? \AEG\Validator\BulkValidator::lastReport() : null;
		if (! is_array($bulk) || ! is_array($bulk['posts'] ?? null)) {
			return [ 'status' => 'no_data' ];
		}

		$generated = (string) ($bulk['generated_at'] ?? '');
		$rules     = [];
		foreach (self::MARKUP_RULES as $rule) {
			$rules[$rule] = [ 'pages' => 0, 'posts' => [] ];
		}
		$clean = 0;
		foreach ($bulk['posts'] as $row) {
			if (! is_array($row)) {
				continue;
			}
			$fired = array_merge((array) ($row['error_rules'] ?? []), (array) ($row['warning_rules'] ?? []), (array) ($row['notice_rules'] ?? []));
			$any   = false;
			foreach (self::MARKUP_RULES as $rule) {
				if (in_array($rule, $fired, true)) {
					$any = true;
					$rules[$rule]['pages']++;
					if (count($rules[$rule]['posts']) < self::MARKUP_LIST_MAX) {
						$rules[$rule]['posts'][] = (int) ($row['post_id'] ?? 0);
					}
				}
			}
			if (! $any) {
				$clean++;
			}
		}

		// Posts changed after the bulk run: the summary may be out of date for them.
		$changed = 0;
		$time    = '' !== $generated ? strtotime($generated) : false;
		if (false !== $time) {
			global $wpdb;
			$changed = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND post_modified_gmt > %s",
					gmdate('Y-m-d H:i:s', $time)
				)
			);
		}

		return [
			'status'    => 'ok',
			'generated' => '' !== $generated && false !== $time ? gmdate('Y-m-d H:i:s', $time) : $generated,
			'scanned'   => (int) ($bulk['posts_scanned'] ?? count($bulk['posts'])),
			'clean'     => $clean,
			'changed'   => $changed,
			'rules'     => $rules,
		];
	}

	/**
	 * AEG-AGENT-502: llms.txt structure. NOT_APPLICABLE — there is no file;
	 * ERROR — there is a file (or the address answers) but it could not be
	 * read: not hidden as "no file".
	 *
	 * @return array<string, mixed>
	 */
	private static function llms(): array
	{
		$out  = [ 'rule' => 'AEG-AGENT-502' ];
		$file = rtrim(ABSPATH, '/\\') . '/llms.txt';
		$text = null;

		if (file_exists($file)) {
			$out['source'] = 'file';
			$read          = is_readable($file) ? file_get_contents($file, false, null, 0, LlmsTxt::MAX_BYTES) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in the site root (ABSPATH), read-only and limited to MAX_BYTES; not a remote URL.
			if (false === $read) {
				return $out + [ 'result' => 'ERROR', 'error' => 'file_unreadable' ];
			}
			$text = $read;
		} else {
			// The address of the site itself: a plugin (Yoast SEO) may serve the file without a file on disk.
			$url             = home_url('/llms.txt');
			$out['source']   = 'url';
			$out['url']      = $url;
			$response        = wp_remote_get($url, [ 'timeout' => 10, 'redirection' => 3 ]);
			if (is_wp_error($response)) {
				return $out + [ 'result' => 'ERROR', 'error' => 'request: ' . $response->get_error_message() ];
			}
			$code = (int) wp_remote_retrieve_response_code($response);
			$out['http'] = $code;
			if (404 === $code || 410 === $code) {
				return $out + [ 'result' => 'NOT_APPLICABLE' ];
			}
			if (200 !== $code) {
				return $out + [ 'result' => 'ERROR', 'error' => 'http ' . $code ];
			}
			$body = (string) wp_remote_retrieve_body($response);
			$type = strtolower((string) wp_remote_retrieve_header($response, 'content-type'));
			if (str_contains($type, 'text/html') || 1 === preg_match('/^\s*<(?:!doctype|html)/i', $body)) {
				// The address answers with a web page (for example the home page): there is no llms.txt.
				return $out + [ 'result' => 'NOT_APPLICABLE', 'html' => true ];
			}
			$text = $body;
		}

		$check = LlmsTxt::analyze((string) $text);
		return $out + [
			'result' => $check['pass'] ? 'PASS' : 'FAIL',
			'bytes'  => strlen((string) $text),
		] + $check;
	}

	/**
	 * robots.txt text and where it comes from: file | virtual | none.
	 *
	 * @return array{0: string, 1: string|null}
	 */
	private static function readRobots(): array
	{
		$file = rtrim(ABSPATH, '/\\') . '/robots.txt';
		if (is_file($file) && is_readable($file)) {
			$text = file_get_contents($file, false, null, 0, RobotsTxt::MAX_BYTES + 1); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in the site root (ABSPATH), read-only and limited to MAX_BYTES; not a remote URL.
			return [ 'file', false === $text ? '' : $text ];
		}

		// The virtual robots.txt, as do_robots() builds it since WordPress 5.3
		// (the same text for any "Discourage search engines" setting; that
		// setting works through the robots meta tag), without sending headers.
		$public  = (string) get_option('blog_public');
		$path    = (string) wp_parse_url(site_url(), PHP_URL_PATH);
		$output  = "User-agent: *\n";
		$output .= 'Disallow: ' . $path . "/wp-admin/\n";
		$output .= 'Allow: ' . $path . "/wp-admin/admin-ajax.php\n";
		$text    = apply_filters('robots_txt', $output, $public);

		return [ 'virtual', is_string($text) ? $text : $output ];
	}
}
