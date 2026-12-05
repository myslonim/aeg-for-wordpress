<?php
/**
 * «AEG → Аудит сайта» (alpha29-dev, AEO/GEO stage 3): site-level checks for
 * AI systems (AEG\Audit\SiteAudit). Step 1: AEG-AI-400 — access of AI bots
 * in robots.txt, with the group and the lines of the file every status is
 * based on. A diagnosis for the owner: AEG changes nothing. Not a Score.
 *
 * @package AEG\Admin
 * @since   1.0.0-alpha29
 */

declare(strict_types=1);

namespace AEG\Admin;

use AEG\Audit\AiBots;
use AEG\Audit\RobotsTxt;
use AEG\Audit\SiteAudit;

final class SiteAuditPage
{
	/** Admin page slug. */
	public const PAGE_SLUG = 'aeg-site-audit';

	/** Nonce field and action. */
	private const NONCE_FIELD  = 'aeg_site_audit_nonce';
	private const NONCE_ACTION = 'aeg_site_audit_action';

	/** Rules shown per bot. */
	private const RULES_SHOWN = 6;

	/**
	 * Render the page (and handle the run button).
	 *
	 * @return void
	 */
	public static function render(): void
	{
		if (! current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have permission to access this page.', 'aeg-ai-entity-graph'));
		}

		self::handlePost();
		$report = SiteAudit::report();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__('Site audit', 'aeg-ai-entity-graph') . '</h1>';
		settings_errors('aeg_site_audit');
		echo '<p>' . esc_html__('Checks of the whole site for AI systems. It is not a Score and does not change the Score of posts. AEG changes nothing here — not robots.txt, not the site settings, not the posts: every finding shows what it is based on, and the owner decides.', 'aeg-ai-entity-graph') . '</p>';

		echo '<div class="card" style="max-width: 900px; padding: 8px 16px;">';
		if (null === $report) {
			echo '<p>' . esc_html__('The audit has not been run yet.', 'aeg-ai-entity-graph') . '</p>';
		} else {
			echo '<p>' . esc_html(sprintf(
				/* translators: 1: date, 2: previous date. */
				__('Last run: %1$s (UTC); previous: %2$s.', 'aeg-ai-entity-graph'),
				(string) ($report['finished_gmt'] ?? ''),
				(string) ($report['previous_at'] ?? '—')
			)) . '</p>';
		}
		echo '<form method="post">';
		wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
		submit_button(__('Run the audit', 'aeg-ai-entity-graph'), 'primary', 'aeg_site_audit_run', false);
		echo ' <span class="description">' . esc_html__('Reads robots.txt and llms.txt of the site; only when there is no llms.txt file in the site root, its address on the site is opened.', 'aeg-ai-entity-graph') . '</span>';
		echo '</form></div>';

		if (null !== $report) {
			self::renderRobots((array) ($report['robots'] ?? []));
			self::renderLlms(is_array($report['llms'] ?? null) ? $report['llms'] : null);
			self::renderMarkup(is_array($report['markup'] ?? null) ? $report['markup'] : null);
		}

		echo '</div>';
	}

	/**
	 * Run the audit.
	 *
	 * @return void
	 */
	private static function handlePost(): void
	{
		if (! isset($_POST[self::NONCE_FIELD], $_POST['aeg_site_audit_run'])
			|| ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
		) {
			return;
		}
		$report = SiteAudit::run();
		if (null === $report) {
			add_settings_error('aeg_site_audit', 'busy', __('The audit is already running. Wait a minute and open the page again.', 'aeg-ai-entity-graph'), 'warning');
			return;
		}
		add_settings_error('aeg_site_audit', 'done', __('Audit finished.', 'aeg-ai-entity-graph'), 'success');
	}

	/**
	 * AEG-AI-400: bots by purpose.
	 *
	 * @param array<string, mixed> $robots Result.
	 *
	 * @return void
	 */
	private static function renderRobots(array $robots): void
	{
		$result = (string) ($robots['result'] ?? '');
		echo '<h2>' . esc_html__('AEG-AI-400 — access of AI bots in robots.txt', 'aeg-ai-entity-graph') . ' — ' . esc_html(self::resultLabel($result)) . '</h2>';
		echo '<p class="description">' . esc_html__('What robots.txt allows to AI bots. A bot with its own User-agent group reads only that group; a bot without one follows the group «*». Allowed in robots.txt does not mean the bot visits the site. A finding only when a bot of AI search is closed for the whole site (the site is not quoted in AI search answers); closed training bots are the owner’s choice and are shown as information. AEG does not change robots.txt.', 'aeg-ai-entity-graph') . '</p>';

		if ('NOT_APPLICABLE' === $result) {
			echo '<p>' . esc_html__('robots.txt could not be read.', 'aeg-ai-entity-graph') . '</p>';
			return;
		}

		$source = 'file' === ($robots['source'] ?? '') ? __('the robots.txt file in the site root', 'aeg-ai-entity-graph') : __('the virtual robots.txt of WordPress (there is no file in the site root)', 'aeg-ai-entity-graph');
		echo '<p>' . esc_html(sprintf(
			/* translators: 1: source, 2: size, 3: groups, 4: list version. */
			__('Source: %1$s; size: %2$d bytes; User-agent groups: %3$d; list of bots: %4$s.', 'aeg-ai-entity-graph'),
			$source,
			(int) ($robots['bytes'] ?? 0),
			(int) ($robots['groups'] ?? 0),
			(string) ($robots['list_version'] ?? '')
		)) . '</p>';
		if (! empty($robots['truncated'])) {
			echo '<p><strong>' . esc_html__('The file is longer than 500 KB: only the beginning was read, as search engines do.', 'aeg-ai-entity-graph') . '</strong></p>';
		}

		$lines = array_map('strval', (array) ($robots['lines'] ?? []));
		$bots  = (array) ($robots['bots'] ?? []);
		foreach ([ AiBots::SEARCH, AiBots::TRAINING, AiBots::CONTROL ] as $purpose) {
			$rows = array_filter($bots, static fn ($bot): bool => is_array($bot) && $purpose === ($bot['purpose'] ?? ''));
			if ($rows === []) {
				continue;
			}
			echo '<h3>' . esc_html(self::purposeLabel($purpose)) . '</h3>';
			echo '<table class="widefat striped" style="max-width: 1300px;"><thead><tr><th>' . esc_html__('Bot', 'aeg-ai-entity-graph')
				. '</th><th>' . esc_html__('Status', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Group', 'aeg-ai-entity-graph')
				. '</th><th>' . esc_html__('Based on (line of robots.txt)', 'aeg-ai-entity-graph') . '</th></tr></thead><tbody>';
			foreach ($rows as $token => $bot) {
				$status = (string) ($bot['status'] ?? '');
				$label  = self::statusLabel($status);
				if (RobotsTxt::BLOCKED === $status && AiBots::SEARCH === $purpose) {
					$label = '<strong style="color: #b32d2e;">' . esc_html($label) . '</strong>';
				} else {
					$label = esc_html($label);
				}
				echo '<tr><td><code>' . esc_html((string) $token) . '</code><br><span class="description">' . esc_html((string) ($bot['owner'] ?? '')) . '</span></td><td>'
					. $label . '</td><td>' . esc_html(self::groupLabel($bot, $lines)) . '</td><td>' . self::evidence($bot, $lines) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $label and evidence() are built from esc_html() parts.
			}
			echo '</tbody></table>';
		}
	}

	/**
	 * AEG-AGENT-502: llms.txt structure.
	 *
	 * @param array<string, mixed>|null $llms Result (null: report of an older run).
	 *
	 * @return void
	 */
	private static function renderLlms(?array $llms): void
	{
		$result = null !== $llms ? (string) ($llms['result'] ?? '') : '';
		$labels = [
			'PASS'           => __('the structure is right', 'aeg-ai-entity-graph'),
			'FAIL'           => __('the structure has a remark', 'aeg-ai-entity-graph'),
			'NOT_APPLICABLE' => __('not applicable: there is no llms.txt', 'aeg-ai-entity-graph'),
			'ERROR'          => __('could not be checked', 'aeg-ai-entity-graph'),
		];
		echo '<h2>' . esc_html__('AEG-AGENT-502 — llms.txt', 'aeg-ai-entity-graph') . ' — ' . esc_html($labels[$result] ?? '—') . '</h2>';
		echo '<p class="description">' . esc_html__('llms.txt is an optional file for AI systems: a Markdown list of the main pages of the site. Only the structure is checked: the first non-empty line is a level-1 heading «# …» and there are Markdown links «[text](address)»; the content is not judged. No file is not an error. A notice, it does not change the Score. AEG does not create or change llms.txt.', 'aeg-ai-entity-graph') . '</p>';

		if (null === $llms) {
			echo '<p>' . esc_html__('Run the audit again to check llms.txt.', 'aeg-ai-entity-graph') . '</p>';
			return;
		}

		$source = 'file' === ($llms['source'] ?? '')
			? __('the llms.txt file in the site root', 'aeg-ai-entity-graph')
			: sprintf(
				/* translators: %s: address. */
				__('the address %s (there is no file in the site root)', 'aeg-ai-entity-graph'),
				(string) ($llms['url'] ?? '/llms.txt')
			);
		$rows = [ [ __('Source', 'aeg-ai-entity-graph'), $source ] ];

		if ('ERROR' === $result) {
			$rows[] = [ __('Error', 'aeg-ai-entity-graph'), 'file_unreadable' === ($llms['error'] ?? '') ? __('the file exists but cannot be read', 'aeg-ai-entity-graph') : (string) ($llms['error'] ?? '') ];
		} elseif ('NOT_APPLICABLE' === $result) {
			$rows[] = [ __('Answer', 'aeg-ai-entity-graph'), ! empty($llms['html'])
				? __('the address answers with a web page, not with llms.txt', 'aeg-ai-entity-graph')
				/* translators: %d: HTTP status. */
				: sprintf(__('HTTP %d — no file', 'aeg-ai-entity-graph'), (int) ($llms['http'] ?? 0)) ];
		} else {
			$h1 = $llms['h1'] ?? null;
			$rows[] = [ __('Heading «#» in the first line', 'aeg-ai-entity-graph'), null !== $h1
				? '✓ ' . (string) $h1
				/* translators: %s: first line. */
				: '✗ ' . sprintf(__('the first line is: %s', 'aeg-ai-entity-graph'), '' !== (string) ($llms['first_line'] ?? '') ? (string) $llms['first_line'] : '—') ];
			$rows[] = [ __('Markdown links', 'aeg-ai-entity-graph'), ((int) ($llms['links'] ?? 0) > 0 ? '✓ ' : '✗ ') . (string) (int) ($llms['links'] ?? 0) ];
			$rows[] = [ __('Size', 'aeg-ai-entity-graph'), sprintf(
				/* translators: 1: bytes, 2: lines. */
				__('%1$d bytes, %2$d lines with text', 'aeg-ai-entity-graph'),
				(int) ($llms['bytes'] ?? 0),
				(int) ($llms['lines'] ?? 0)
			) ];
			$rows[] = [ __('Generator', 'aeg-ai-entity-graph'), null !== ($llms['generator'] ?? null)
				/* translators: %s: generator. */
				? sprintf(__('%s (as written in the file)', 'aeg-ai-entity-graph'), (string) $llms['generator'])
				: __('not stated in the file', 'aeg-ai-entity-graph') ];
		}

		echo '<table class="widefat striped" style="max-width: 900px;"><tbody>';
		foreach ($rows as [ $label, $value ]) {
			echo '<tr><th style="width: 260px;">' . esc_html((string) $label) . '</th><td>' . esc_html((string) $value) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Manual markup summary: SCHEMA-012, TECH-021, TECH-022 from the last bulk
	 * run of the Validator.
	 *
	 * @param array<string, mixed>|null $markup Summary (null: report of an older run).
	 *
	 * @return void
	 */
	private static function renderMarkup(?array $markup): void
	{
		echo '<h2>' . esc_html__('Manual markup on the site — summary of the bulk check', 'aeg-ai-entity-graph') . '</h2>';
		echo '<p class="description">' . esc_html__('Results of the last bulk check of the Validator for three rules: AEG-SCHEMA-012 (two article nodes on a page), AEG-TECH-021 (additional markup repeats the fields of the AEG article), AEG-TECH-022 (manual nodes: what AEG already gives, what AEG did not find). The numbers are pages; what exactly is on a page — in its report. Pages are not opened again here, and the bulk check is not started from here. Not a rule of its own: no conclusions beyond these three rules, the Score is not changed.', 'aeg-ai-entity-graph') . '</p>';

		if (null === $markup) {
			echo '<p>' . esc_html__('Run the audit again to see the summary.', 'aeg-ai-entity-graph') . '</p>';
			return;
		}
		$validator = admin_url('admin.php?page=' . ValidatorReportPage::PAGE_SLUG);
		if ('ok' !== ($markup['status'] ?? '')) {
			echo '<p><strong>' . esc_html__('No data: the bulk check of the Validator has not been run yet.', 'aeg-ai-entity-graph') . '</strong> <a href="' . esc_url($validator) . '">'
				. esc_html__('Open the Validator', 'aeg-ai-entity-graph') . '</a></p>';
			return;
		}

		$scanned = (int) ($markup['scanned'] ?? 0);
		echo '<p>' . esc_html(sprintf(
			/* translators: 1: date, 2: posts checked, 3: posts without these remarks. */
			__('Bulk check: %1$s (UTC); posts checked: %2$d; without remarks of these three rules: %3$d.', 'aeg-ai-entity-graph'),
			(string) ($markup['generated'] ?? ''),
			$scanned,
			(int) ($markup['clean'] ?? 0)
		)) . ' <a href="' . esc_url($validator) . '">' . esc_html__('Open the Validator', 'aeg-ai-entity-graph') . '</a></p>';
		if ((int) ($markup['changed'] ?? 0) > 0) {
			echo '<p><strong>' . esc_html(sprintf(
				/* translators: %d: number of posts. */
				__('Posts changed or published after the bulk check: %d — for them the summary may be out of date. Run the bulk check in the Validator again to update it.', 'aeg-ai-entity-graph'),
				(int) $markup['changed']
			)) . '</strong></p>';
		}

		$names = [
			'AEG-SCHEMA-012' => __('two article nodes on a page', 'aeg-ai-entity-graph'),
			'AEG-TECH-021'   => __('additional markup repeats the AEG article', 'aeg-ai-entity-graph'),
			'AEG-TECH-022'   => __('manual nodes: already given by AEG / not found by AEG', 'aeg-ai-entity-graph'),
		];
		echo '<table class="widefat striped" style="max-width: 1100px;"><thead><tr><th>' . esc_html__('Rule', 'aeg-ai-entity-graph')
			. '</th><th>' . esc_html__('Pages', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Pages (report of each)', 'aeg-ai-entity-graph')
			. '</th></tr></thead><tbody>';
		foreach ((array) ($markup['rules'] ?? []) as $rule => $data) {
			$pages = (int) ($data['pages'] ?? 0);
			$links = [];
			foreach ((array) ($data['posts'] ?? []) as $postId) {
				$postId = (int) $postId;
				$title  = get_the_title($postId);
				$links[] = '<a href="' . esc_url(ValidatorReportPage::reportUrl($postId)) . '">' . esc_html('' !== $title ? $title : '#' . $postId) . '</a>';
			}
			$more = $pages - count($links);
			// Collapsed by default (a native <details>): the table of rules stays short.
			$list = $links === [] ? '—' : '<details><summary style="cursor: pointer;">' . esc_html(sprintf(
				/* translators: %d: number of pages. */
				__('Show / hide the pages (%d)', 'aeg-ai-entity-graph'),
				$pages
			)) . '</summary><div style="margin-top: 6px;">' . implode('<br>', $links) . ($more > 0 ? '<br>' . esc_html(sprintf(
				/* translators: %d: number of pages. */
				__('and %d more — see the Validator', 'aeg-ai-entity-graph'),
				$more
			)) : '') . '</div></details>';
			echo '<tr><td><strong>' . esc_html((string) $rule) . '</strong><br><span class="description">' . esc_html($names[$rule] ?? '') . '</span></td><td>'
				. esc_html((string) $pages) . '</td><td>' . $list . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $list is built from esc_html() / esc_url() parts.
		}
		echo '</tbody></table>';
	}

	/**
	 * Evidence of a status: the decisive rule for "/" and the disallowed paths.
	 *
	 * @param array<string, mixed> $bot   Bot result.
	 * @param string[]             $lines Lines of robots.txt.
	 *
	 * @return string HTML.
	 */
	private static function evidence(array $bot, array $lines): string
	{
		$by = (string) ($bot['by'] ?? '');
		if ('none' === $by) {
			return esc_html__('No group for this bot and no group «*»: everything is allowed.', 'aeg-ai-entity-graph');
		}

		$out      = [];
		$decisive = is_array($bot['decisive'] ?? null) ? $bot['decisive'] : null;
		if (null !== $decisive) {
			$out[] = esc_html__('The root «/»:', 'aeg-ai-entity-graph') . ' ' . self::line((int) $decisive['line'], $lines);
		} else {
			$out[] = esc_html__('The root «/»: no rule matches, so it is allowed.', 'aeg-ai-entity-graph');
		}

		$disallows = [];
		foreach ((array) ($bot['rules'] ?? []) as $rule) {
			if ('disallow' === ($rule['type'] ?? '') && '' !== (string) ($rule['path'] ?? '') && (null === $decisive || (int) $rule['line'] !== (int) $decisive['line'])) {
				$disallows[] = self::line((int) $rule['line'], $lines);
			}
		}
		if ($disallows !== []) {
			$shown = array_slice($disallows, 0, self::RULES_SHOWN);
			$out[] = esc_html(sprintf(
				/* translators: %d: number of rules. */
				__('Disallowed paths: %d', 'aeg-ai-entity-graph'),
				(int) ($bot['disallows'] ?? count($disallows))
			)) . ' — ' . implode('; ', $shown) . (count($disallows) > count($shown) ? ' …' : '');
		}
		return implode('<br>', $out);
	}

	/**
	 * One line of robots.txt with its number.
	 *
	 * @param int      $number Line number.
	 * @param string[] $lines  Lines.
	 *
	 * @return string HTML.
	 */
	private static function line(int $number, array $lines): string
	{
		return '<code>' . esc_html((string) $number . ': ' . trim((string) ($lines[$number - 1] ?? ''))) . '</code>';
	}

	/**
	 * @param array<string, mixed> $bot   Bot result.
	 * @param string[]             $lines Lines.
	 *
	 * @return string
	 */
	private static function groupLabel(array $bot, array $lines): string
	{
		$numbers = implode(', ', array_map('intval', (array) ($bot['lines'] ?? [])));
		switch ((string) ($bot['by'] ?? '')) {
			case 'own':
				/* translators: %s: line numbers. */
				return sprintf(__('own (User-agent, line %s)', 'aeg-ai-entity-graph'), $numbers);
			case 'all':
				/* translators: %s: line numbers. */
				return sprintf(__('«*» — no own group (User-agent: *, line %s)', 'aeg-ai-entity-graph'), $numbers);
			default:
				return __('none', 'aeg-ai-entity-graph');
		}
	}

	/**
	 * @param string $status Status.
	 *
	 * @return string
	 */
	private static function statusLabel(string $status): string
	{
		switch ($status) {
			case RobotsTxt::BLOCKED:
				return __('closed: the whole site', 'aeg-ai-entity-graph');
			case RobotsTxt::PARTIAL:
				return __('allowed, some paths closed', 'aeg-ai-entity-graph');
			default:
				return __('allowed', 'aeg-ai-entity-graph');
		}
	}

	/**
	 * @param string $purpose Purpose.
	 *
	 * @return string
	 */
	private static function purposeLabel(string $purpose): string
	{
		switch ($purpose) {
			case AiBots::SEARCH:
				return __('AI search and answers — a closed bot is a finding', 'aeg-ai-entity-graph');
			case AiBots::TRAINING:
				return __('Model training — information, the owner’s choice', 'aeg-ai-entity-graph');
			default:
				return __('Training control tokens (not crawlers) — information', 'aeg-ai-entity-graph');
		}
	}

	/**
	 * @param string $result PASS | FAIL | NOT_APPLICABLE.
	 *
	 * @return string
	 */
	private static function resultLabel(string $result): string
	{
		switch ($result) {
			case 'FAIL':
				return __('an AI search bot is closed for the whole site', 'aeg-ai-entity-graph');
			case 'PASS':
				return __('AI search bots are not closed', 'aeg-ai-entity-graph');
			default:
				return __('not applicable', 'aeg-ai-entity-graph');
		}
	}
}
