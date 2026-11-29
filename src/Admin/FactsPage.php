<?php
/**
 * «AEG → Факты» (alpha29-dev, AEO/GEO stage 4 step 1): the fact registry of
 * the site (AEG\Facts\FactRegistry) — summary, filters by entity and status,
 * the list of facts with their post, section, status, sources and entity
 * candidates. A tool for the editor: nothing on the site is changed, no
 * markup is made, no truth is checked, the Score is not touched.
 *
 * The collection runs by a button, step by step: while a run is in progress
 * the page sends the next step by itself (a form submitted after load); the
 * run can be stopped, and a closed tab continues from the same post.
 *
 * @package AEG\Admin
 * @since   1.0.0-alpha29
 */

declare(strict_types=1);

namespace AEG\Admin;

use AEG\Facts\FactRegistry;

final class FactsPage
{
	/** Admin page slug. */
	public const PAGE_SLUG = 'aeg-facts';

	/** Nonce field and action. */
	private const NONCE_FIELD  = 'aeg_facts_nonce';
	private const NONCE_ACTION = 'aeg_facts_action';

	/** Facts per page. */
	private const PER_PAGE = 50;

	/** Entities offered in the filter. */
	private const FILTER_ENTITIES = 200;

	/**
	 * Render the page (and handle its forms).
	 *
	 * @return void
	 */
	public static function render(): void
	{
		if (! current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have permission to access this page.', 'aeg-for-wordpress'));
		}

		$step = self::handlePost();
		$run  = FactRegistry::run();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__('Facts', 'aeg-for-wordpress') . '</h1>';
		settings_errors('aeg_facts');
		echo '<p>' . esc_html__('The fact registry of the site: statements the editors marked in the text — paragraphs and list items of the sections data-ai-block="facts" and elements with data-fact. The status is the one the editor set (confirmed, estimated, disputed), AEG does not set it and does not check the truth. Sources are links and data-source inside the fact, they are not checked. Entities are candidates: entities AEG found in the post and met in the fact text. AEG changes nothing on the site, makes no markup and does not change the Score.', 'aeg-for-wordpress') . '</p>';
		echo '<p class="description">' . esc_html__('«Inherited from the block»: the fact has no mark of its own, the status or the data-source is taken from the list or block around it (the nearest mark wins; the status and the source are inherited independently).', 'aeg-for-wordpress') . '</p>';

		self::renderControls($run, $step);

		$report = FactRegistry::report();
		if (null === $report) {
			if (null === $run) {
				echo '<p>' . esc_html__('The facts have not been collected yet.', 'aeg-for-wordpress') . '</p>';
			}
			echo '</div>';
			return;
		}

		self::renderSummary($report);
		self::renderList($report);
		self::renderErrors($report);
		echo '</div>';
	}

	/**
	 * Start, continue or stop a run.
	 *
	 * @return array{status: string, scanned: int, total: int}|null Result of a step.
	 */
	private static function handlePost(): ?array
	{
		if (! isset($_POST[self::NONCE_FIELD])
			|| ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
		) {
			return null;
		}
		if (isset($_POST['aeg_facts_cancel'])) {
			FactRegistry::cancel();
			add_settings_error('aeg_facts', 'cancel', __('The collection was stopped. The last finished snapshot is kept.', 'aeg-for-wordpress'), 'warning');
			return null;
		}
		if (isset($_POST['aeg_facts_start'])) {
			FactRegistry::start();
		}
		if (isset($_POST['aeg_facts_start']) || isset($_POST['aeg_facts_step'])) {
			$step = FactRegistry::step();
			if ('done' === $step['status']) {
				add_settings_error('aeg_facts', 'done', __('The facts are collected.', 'aeg-for-wordpress'), 'success');
			}
			return $step;
		}
		return null;
	}

	/**
	 * Run state and buttons; while a run is in progress the next step is sent
	 * by itself.
	 *
	 * @param array<string, mixed>|null                     $run  Run in progress.
	 * @param array{status: string, scanned: int, total: int}|null $step Last step.
	 *
	 * @return void
	 */
	private static function renderControls(?array $run, ?array $step): void
	{
		$report = FactRegistry::report();
		echo '<div class="card" style="max-width: 900px; padding: 8px 16px;">';
		if (null !== $report) {
			echo '<p>' . esc_html(sprintf(
				/* translators: 1: date, 2: posts processed. */
				__('Snapshot: %1$s (UTC); posts processed: %2$d.', 'aeg-for-wordpress'),
				(string) ($report['finished'] ?? ''),
				(int) ($report['scanned'] ?? 0)
			)) . '</p>';
		}

		if (null !== $run) {
			echo '<p><strong>' . esc_html(sprintf(
				/* translators: 1: posts processed, 2: posts in all. */
				__('Collecting: %1$d of %2$d posts. The next portion starts by itself; you can close the page and continue later.', 'aeg-for-wordpress'),
				(int) ($run['scanned'] ?? 0),
				(int) ($run['total'] ?? 0)
			)) . '</strong></p>';
			echo '<form method="post" id="aeg-facts-step" style="display: inline;">';
			wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
			submit_button(__('Continue', 'aeg-for-wordpress'), 'primary', 'aeg_facts_step', false);
			echo '</form> <form method="post" style="display: inline;">';
			wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
			submit_button(__('Stop', 'aeg-for-wordpress'), 'secondary', 'aeg_facts_cancel', false);
			echo '</form>';
			// Next portion by itself (not after a "busy" answer: then the user continues by hand).
			if (null === $step || 'running' === $step['status']) {
				echo '<script>setTimeout(function(){var f=document.getElementById("aeg-facts-step");if(f){var b=f.querySelector("[name=aeg_facts_step]");if(b){b.click();}}},400);</script>';
			}
		} else {
			echo '<form method="post">';
			wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
			submit_button(__('Collect the facts', 'aeg-for-wordpress'), 'primary', 'aeg_facts_start', false);
			echo ' <span class="description">' . esc_html__('Reads the text of published posts from the database in portions, without opening the pages.', 'aeg-for-wordpress') . '</span>';
			echo '</form>';
		}
		echo '</div>';
	}

	/**
	 * Summary of the snapshot.
	 *
	 * @param array<string, mixed> $report Snapshot.
	 *
	 * @return void
	 */
	private static function renderSummary(array $report): void
	{
		$c      = (array) ($report['counters'] ?? []);
		$status = (array) ($c['status'] ?? []);
		$rows   = [
			__('Posts processed', 'aeg-for-wordpress')                      => (int) ($report['scanned'] ?? 0),
			__('Posts with a section facts', 'aeg-for-wordpress')           => (int) ($c['posts_with_sections'] ?? 0),
			__('Posts with facts', 'aeg-for-wordpress')                     => (int) ($c['posts_with_facts'] ?? 0),
			__('Facts (units)', 'aeg-for-wordpress')                        => (int) ($c['units'] ?? 0),
			__('Status confirmed', 'aeg-for-wordpress')                     => (int) ($status['confirmed'] ?? 0),
			__('Status estimated', 'aeg-for-wordpress')                     => (int) ($status['estimated'] ?? 0),
			__('Status disputed', 'aeg-for-wordpress')                      => (int) ($status['disputed'] ?? 0),
			__('Without status', 'aeg-for-wordpress')                       => (int) ($status['none'] ?? 0),
			__('Status not from the vocabulary', 'aeg-for-wordpress')       => (int) ($status['other'] ?? 0),
			__('With a source (link or data-source)', 'aeg-for-wordpress')  => (int) ($c['with_source'] ?? 0),
			__('With entity candidates', 'aeg-for-wordpress')               => (int) ($c['with_candidates'] ?? 0),
			__('Unique entities in facts', 'aeg-for-wordpress')             => count((array) ($report['entities'] ?? [])),
			__('Posts that could not be read', 'aeg-for-wordpress')         => (int) ($c['errors'] ?? 0),
		];
		echo '<h2>' . esc_html__('Summary', 'aeg-for-wordpress') . '</h2>';
		echo '<table class="widefat striped" style="max-width: 600px;"><tbody>';
		foreach ($rows as $label => $value) {
			echo '<tr><td>' . esc_html((string) $label) . '</td><td>' . esc_html((string) $value) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Filters and the list of facts.
	 *
	 * @param array<string, mixed> $report Snapshot.
	 *
	 * @return void
	 */
	private static function renderList(array $report): void
	{
		$entityFilter = isset($_GET['entity']) ? absint(wp_unslash($_GET['entity'])) : 0;
		$statusFilter = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
		$page         = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
		$statuses     = [
			''          => __('All statuses', 'aeg-for-wordpress'),
			'confirmed' => 'confirmed',
			'estimated' => 'estimated',
			'disputed'  => 'disputed',
			'none'      => __('without status', 'aeg-for-wordpress'),
			'other'     => __('not from the vocabulary', 'aeg-for-wordpress'),
		];
		if (! isset($statuses[$statusFilter])) {
			$statusFilter = '';
		}

		echo '<h2>' . esc_html__('Facts', 'aeg-for-wordpress') . '</h2>';
		echo '<form method="get" style="margin-bottom: 8px;"><input type="hidden" name="page" value="' . esc_attr(self::PAGE_SLUG) . '" />';
		echo '<select name="entity"><option value="0">' . esc_html__('All entities', 'aeg-for-wordpress') . '</option>';
		foreach (array_slice((array) ($report['entities'] ?? []), 0, self::FILTER_ENTITIES, true) as $id => $entity) {
			echo '<option value="' . esc_attr((string) (int) $id) . '"' . selected($entityFilter, (int) $id, false) . '>'
				. esc_html(sprintf('%s (%d)', (string) ($entity['name'] ?? ''), (int) ($entity['facts'] ?? 0))) . '</option>';
		}
		echo '</select> <select name="status">';
		foreach ($statuses as $value => $label) {
			echo '<option value="' . esc_attr($value) . '"' . selected($statusFilter, $value, false) . '>' . esc_html($label) . '</option>';
		}
		echo '</select> ';
		submit_button(__('Filter', 'aeg-for-wordpress'), 'secondary', '', false);
		echo '</form>';

		$rows = [];
		foreach (FactRegistry::facts() as $fact) {
			if ('' !== $statusFilter && $statusFilter !== ($fact['status'] ?? '')) {
				continue;
			}
			if ($entityFilter > 0) {
				$ids = array_map(static fn ($c): int => (int) ($c['id'] ?? 0), (array) ($fact['candidates'] ?? []));
				if (! in_array($entityFilter, $ids, true)) {
					continue;
				}
			}
			$rows[] = $fact;
		}

		$total = count($rows);
		$pages = max(1, (int) ceil($total / self::PER_PAGE));
		$page  = min($page, $pages);
		echo '<p>' . esc_html(sprintf(
			/* translators: 1: facts found, 2: page, 3: pages. */
			__('Facts: %1$d; page %2$d of %3$d.', 'aeg-for-wordpress'),
			$total,
			$page,
			$pages
		)) . '</p>';
		if ($total === 0) {
			return;
		}

		echo '<table class="widefat striped" style="max-width: 1400px;"><thead><tr><th style="width: 40%;">' . esc_html__('Fact', 'aeg-for-wordpress')
			. '</th><th>' . esc_html__('Post', 'aeg-for-wordpress') . '</th><th>' . esc_html__('Section', 'aeg-for-wordpress')
			. '</th><th>' . esc_html__('Status', 'aeg-for-wordpress') . '</th><th>' . esc_html__('Sources', 'aeg-for-wordpress')
			. '</th><th>' . esc_html__('Entities (candidates)', 'aeg-for-wordpress') . '</th></tr></thead><tbody>';
		$titles = [];
		foreach (array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE) as $fact) {
			$postId = (int) ($fact['post_id'] ?? 0);
			if (! isset($titles[$postId])) {
				$titles[$postId] = [ get_the_title($postId), (string) get_the_date('Y-m-d', $postId) ];
			}
			[ $title, $date ] = $titles[$postId];

			$text = esc_html((string) ($fact['text'] ?? ''));
			if (null !== ($fact['context'] ?? null)) {
				$text .= '<br><span class="description">' . esc_html(sprintf(
					/* translators: %s: text of the paragraph. */
					__('in the paragraph: %s', 'aeg-for-wordpress'),
					(string) $fact['context']
				)) . '</span>';
			}

			$sources = [];
			foreach ((array) ($fact['sources'] ?? []) as $source) {
				$kind  = (string) ($source['kind'] ?? '');
				$value = (string) ($source['value'] ?? '');
				$label = 'url' === $kind ? 'URL' : ('uri' === $kind ? 'URI' : __('id', 'aeg-for-wordpress'));
				$sources[] = '<span class="description">' . esc_html($label) . ':</span> '
					. ('url' === $kind && 1 === preg_match('#^https?://#i', $value)
						? '<a href="' . esc_url($value) . '" target="_blank" rel="noopener noreferrer">' . esc_html($value) . '</a>'
						: '<code>' . esc_html($value) . '</code>')
					. (! empty($source['inherited']) ? ' <span class="description">(' . esc_html__('inherited from the block', 'aeg-for-wordpress') . ')</span>' : '');
			}

			$candidates = [];
			foreach ((array) ($fact['candidates'] ?? []) as $candidate) {
				$name = (string) ($candidate['name'] ?? '');
				$form = (string) ($candidate['form'] ?? '');
				$candidates[] = '<a href="' . esc_url(add_query_arg([ 'page' => self::PAGE_SLUG, 'entity' => (int) ($candidate['id'] ?? 0) ], admin_url('admin.php'))) . '">' . esc_html($name) . '</a>'
					. ('' !== $form && mb_strtolower($form, 'UTF-8') !== mb_strtolower($name, 'UTF-8') ? ' <span class="description">(' . esc_html($form) . ')</span>' : '');
			}

			$section = (int) ($fact['section'] ?? 0);
			echo '<tr><td>' . $text . '</td><td><a href="' . esc_url((string) get_edit_post_link($postId, 'raw')) . '">' . esc_html('' !== $title ? $title : '#' . $postId) . '</a><br><span class="description">' . esc_html($date) . '</span></td><td>'
				. esc_html($section > 0 ? (string) $section : __('outside', 'aeg-for-wordpress')) . '</td><td>' . esc_html(self::statusLabel((string) ($fact['status'] ?? '')))
				. (! empty($fact['inherited']) ? '<br><span class="description">' . esc_html__('inherited from the block', 'aeg-for-wordpress') . '</span>' : '') . '</td><td>'
				. ($sources === [] ? '—' : implode('<br>', $sources)) . '</td><td>' . ($candidates === [] ? '—' : implode('<br>', $candidates)) . '</td></tr>';
		}
		echo '</tbody></table>';

		if ($pages > 1) {
			echo '<p>';
			for ($i = 1; $i <= $pages; $i++) {
				$url = add_query_arg([ 'page' => self::PAGE_SLUG, 'entity' => $entityFilter ?: null, 'status' => '' !== $statusFilter ? $statusFilter : null, 'paged' => $i ], admin_url('admin.php'));
				echo $i === $page ? '<strong>' . esc_html((string) $i) . '</strong> ' : '<a href="' . esc_url($url) . '">' . esc_html((string) $i) . '</a> ';
			}
			echo '</p>';
		}
	}

	/**
	 * Posts that could not be read.
	 *
	 * @param array<string, mixed> $report Snapshot.
	 *
	 * @return void
	 */
	private static function renderErrors(array $report): void
	{
		$errors = (array) ($report['errors'] ?? []);
		if ($errors === []) {
			return;
		}
		echo '<h2>' . esc_html__('Posts that could not be read', 'aeg-for-wordpress') . ' — ' . esc_html((string) (int) ($report['counters']['errors'] ?? count($errors))) . '</h2><ul>';
		foreach ($errors as $error) {
			$postId = (int) ($error['post_id'] ?? 0);
			$reason = (string) ($error['reason'] ?? '');
			if ('php-dom-missing' === $reason) {
				$reason = __('the PHP DOM extension is not installed on the server', 'aeg-for-wordpress');
			} elseif ('html-not-parsed' === $reason) {
				$reason = __('the text could not be parsed as HTML', 'aeg-for-wordpress');
			}
			echo '<li><a href="' . esc_url((string) get_edit_post_link($postId, 'raw')) . '">' . esc_html(get_the_title($postId) ?: '#' . $postId) . '</a> — ' . esc_html($reason) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * @param string $status Status.
	 *
	 * @return string
	 */
	private static function statusLabel(string $status): string
	{
		switch ($status) {
			case 'confirmed':
			case 'estimated':
			case 'disputed':
				return $status;
			case 'other':
				return __('not from the vocabulary', 'aeg-for-wordpress');
			default:
				return __('without status', 'aeg-for-wordpress');
		}
	}
}
