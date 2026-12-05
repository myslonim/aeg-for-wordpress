<?php
/**
 * «AEG → Граф знаний» (alpha29-dev, AEO/GEO stage 2 step 1): the knowledge
 * graph audit of the site — indicators, summaries and the findings of
 * AEG-KNOW-950 / 951 / 952 (AEG\Audit\KnowledgeGraphAudit). A diagnosis for
 * the editor: nothing is merged, deleted or created; every finding links to
 * the entity. Not a Score.
 *
 * @package AEG\Admin
 * @since   1.0.0-alpha29
 */

declare(strict_types=1);

namespace AEG\Admin;

use AEG\Audit\KnowledgeGraphAudit;

final class KnowledgeGraphPage
{
	/** Admin page slug. */
	public const PAGE_SLUG = 'aeg-knowledge-graph';

	/** Nonce field and action. */
	private const NONCE_FIELD  = 'aeg_kg_nonce';
	private const NONCE_ACTION = 'aeg_kg_action';

	/**
	 * Render the page (and handle its forms).
	 *
	 * @return void
	 */
	public static function render(): void
	{
		if (! current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have permission to access this page.', 'aeg-ai-entity-graph'));
		}

		self::handlePost();

		$report = KnowledgeGraphAudit::report();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__('Knowledge graph', 'aeg-ai-entity-graph') . '</h1>';
		settings_errors('aeg_kg');
		echo '<p>' . esc_html__('A diagnosis of the knowledge graph of the whole site: the entities AEG found in the posts, how complete they are and how they are linked. It is not a Score and does not change the Score of posts. AEG merges, deletes and creates nothing here: every finding links to the entity, and the editor decides.', 'aeg-ai-entity-graph') . '</p>';

		self::renderState($report);

		if (null === $report) {
			echo '</div>';
			return;
		}

		self::renderIndicators($report);
		self::renderSummaries($report);
		self::renderRule($report, 'AEG-KNOW-950', __('AEG-KNOW-950 — entities without published posts (orphans)', 'aeg-ai-entity-graph'), __('The entity is not linked to any published post or page. If it no longer occurs in the texts, set it to deprecated on its card; if it should be found, add a spelling to the Site Dictionary and run «Find entities in all posts».', 'aeg-ai-entity-graph'));
		self::renderRule($report, 'AEG-KNOW-951', __('AEG-KNOW-951 — frequent entities without Wikidata', 'aeg-ai-entity-graph'), __('A statistic, not an error: entities in 3 or more posts without a wikidata.org link. Find the item on wikidata.org and add it to the links of the Site Dictionary entry; if there is no item (for example a local term of the editors), mark «Wikidata not expected».', 'aeg-ai-entity-graph'));
		self::renderRule($report, 'AEG-KNOW-952', __('AEG-KNOW-952 — frequent entities with incomplete data', 'aeg-ai-entity-graph'), __('Entities in 3 or more posts, by type: what is missing in the Site Dictionary entry. The description is shown in the markup where the entity is the main topic.', 'aeg-ai-entity-graph'));
		self::renderSameWikidata($report);
		self::renderSimilarNames($report);
		self::renderCandidates($report);
		self::renderResolved($report);
		self::renderDecisions();

		echo '</div>';
	}

	/**
	 * Run the audit or store a decision.
	 *
	 * @return void
	 */
	private static function handlePost(): void
	{
		if (! isset($_POST[self::NONCE_FIELD])
			|| ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
		) {
			return;
		}

		if (isset($_POST['aeg_kg_run'])) {
			$report = KnowledgeGraphAudit::run();
			add_settings_error(
				'aeg_kg',
				'done',
				sprintf(
					/* translators: 1: entities, 2: findings. */
					__('Audit finished: entities checked — %1$d, findings — %2$d.', 'aeg-ai-entity-graph'),
					(int) ($report['indicators']['active'] ?? 0),
					count((array) ($report['findings'] ?? []))
				),
				'success'
			);
			return;
		}

		$key = isset($_POST['aeg_kg_key']) ? sanitize_text_field(wp_unslash($_POST['aeg_kg_key'])) : '';
		if (isset($_POST['aeg_kg_decide']) && '' !== $key) {
			KnowledgeGraphAudit::decide($key, KnowledgeGraphAudit::DECISION_NO_WIKIDATA);
			add_settings_error('aeg_kg', 'decided', __('Marked «Wikidata not expected». The entity is left out of AEG-KNOW-951 from the next run.', 'aeg-ai-entity-graph'), 'success');
		} elseif (isset($_POST['aeg_kg_different']) && '' !== $key) {
			KnowledgeGraphAudit::decide($key, KnowledgeGraphAudit::DECISION_DIFFERENT);
			add_settings_error('aeg_kg', 'different', __('Marked «These are different entities». The pair is left out of AEG-KNOW-954 from the next run.', 'aeg-ai-entity-graph'), 'success');
		} elseif (isset($_POST['aeg_kg_not_dictionary']) && '' !== $key && class_exists('\AEG\Audit\DictionaryCandidates')) {
			// Name and posts from the stored report, not from the form.
			$report  = KnowledgeGraphAudit::report();
			$finding = is_array($report) && is_array($report['findings'][$key] ?? null) ? $report['findings'][$key] : null;
			if (null !== $finding && 'AEG-KNOW-955' === ($finding['rule'] ?? '')) {
				KnowledgeGraphAudit::decide($key, \AEG\Audit\DictionaryCandidates::DECISION_NOT_DICTIONARY, [
					'name'  => (string) ($finding['name'] ?? ''),
					'posts' => (int) ($finding['posts'] ?? 0),
				]);
				add_settings_error('aeg_kg', 'not_dictionary', __('Marked «Not for the Dictionary». The candidate is left out of AEG-KNOW-955 until its posts double.', 'aeg-ai-entity-graph'), 'success');
			}
		} elseif (isset($_POST['aeg_kg_undo']) && '' !== $key) {
			KnowledgeGraphAudit::decide($key, '');
			add_settings_error('aeg_kg', 'undone', __('Decision removed. It takes effect from the next run.', 'aeg-ai-entity-graph'), 'success');
		}
	}

	/**
	 * Report state and the run button.
	 *
	 * @param array<string, mixed>|null $report Report.
	 *
	 * @return void
	 */
	private static function renderState(?array $report): void
	{
		echo '<div class="card" style="max-width: 900px; padding: 8px 16px;">';
		if (null === $report) {
			echo '<p>' . esc_html__('The audit has not been run yet.', 'aeg-ai-entity-graph') . '</p>';
		} else {
			echo '<p>' . esc_html(sprintf(
				/* translators: 1: date, 2: entities, 3: posts, 4: findings. */
				__('Last run: %1$s (UTC) — entities checked: %2$d, published posts with entities: %3$d, findings: %4$d.', 'aeg-ai-entity-graph'),
				(string) ($report['finished_gmt'] ?? ''),
				(int) ($report['indicators']['active'] ?? 0),
				(int) ($report['checked_posts'] ?? 0),
				count((array) ($report['findings'] ?? []))
			)) . '</p>';
			if (KnowledgeGraphAudit::isStale($report)) {
				echo '<p><strong>' . esc_html__('Entities or the Site Dictionary changed after this run: the report may be out of date — run the audit again.', 'aeg-ai-entity-graph') . '</strong></p>';
			}
		}
		echo '<form method="post">';
		wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
		submit_button(__('Run the audit', 'aeg-ai-entity-graph'), 'primary', 'aeg_kg_run', false);
		echo ' <span class="description">' . esc_html__('Reads the AEG tables and the posts in the database, no request to the site.', 'aeg-ai-entity-graph') . '</span>';
		echo '</form></div>';
	}

	/**
	 * Indicators now and at the previous run; by type.
	 *
	 * @param array<string, mixed> $report Report.
	 *
	 * @return void
	 */
	private static function renderIndicators(array $report): void
	{
		$now  = (array) ($report['indicators'] ?? []);
		$prev = is_array($report['previous'] ?? null) ? $report['previous'] : null;
		$rows = [
			'active'           => __('Active entities (verified / detected)', 'aeg-ai-entity-graph'),
			'linked'           => __('Linked to published posts', 'aeg-ai-entity-graph'),
			'with_wikidata'    => __('With Wikidata', 'aeg-ai-entity-graph'),
			'without_wikidata' => __('Without Wikidata (except «Wikidata not expected»)', 'aeg-ai-entity-graph'),
			'with_description' => __('With a description', 'aeg-ai-entity-graph'),
			'duplicates'       => __('Possible duplicates (AEG-KNOW-953 + 954)', 'aeg-ai-entity-graph'),
			'candidates'       => __('Dictionary candidates (AEG-KNOW-955)', 'aeg-ai-entity-graph'),
		];

		echo '<h2>' . esc_html__('Indicators', 'aeg-ai-entity-graph') . '</h2>';
		echo '<table class="widefat striped" style="max-width: 900px;"><thead><tr><th>'
			. esc_html__('Indicator', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Now', 'aeg-ai-entity-graph') . '</th><th>'
			. esc_html(null !== $prev ? sprintf(
				/* translators: %s: date. */
				__('Previous run (%s)', 'aeg-ai-entity-graph'),
				(string) ($report['previous_at'] ?? '')
			) : __('Previous run', 'aeg-ai-entity-graph'))
			. '</th></tr></thead><tbody>';
		foreach ($rows as $key => $label) {
			$value = $now[$key] ?? null;
			$old   = null !== $prev ? ($prev[$key] ?? null) : null;
			echo '<tr><td>' . esc_html($label) . '</td><td>' . esc_html(null === $value ? '—' : (string) $value) . '</td><td>'
				. esc_html(null === $old ? '—' : (string) $old) . '</td></tr>';
		}
		echo '</tbody></table>';

		$byType = (array) ($report['by_type'] ?? []);
		if ($byType !== []) {
			echo '<h3>' . esc_html__('Wikidata by type', 'aeg-ai-entity-graph') . '</h3>';
			echo '<table class="widefat striped" style="max-width: 600px;"><thead><tr><th>' . esc_html__('Type', 'aeg-ai-entity-graph')
				. '</th><th>' . esc_html__('Active entities', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('With Wikidata', 'aeg-ai-entity-graph')
				. '</th><th>' . esc_html__('Share', 'aeg-ai-entity-graph') . '</th></tr></thead><tbody>';
			ksort($byType);
			foreach ($byType as $type => $row) {
				$active = (int) ($row['active'] ?? 0);
				$with   = (int) ($row['with_wikidata'] ?? 0);
				echo '<tr><td>' . esc_html((string) $type) . '</td><td>' . esc_html((string) $active) . '</td><td>' . esc_html((string) $with)
					. '</td><td>' . esc_html($active > 0 ? round(100 * $with / $active) . '%' : '—') . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}

	/**
	 * Most frequent and central entities.
	 *
	 * @param array<string, mixed> $report Report.
	 *
	 * @return void
	 */
	private static function renderSummaries(array $report): void
	{
		$top     = (array) ($report['top_entities'] ?? []);
		$central = (array) ($report['central'] ?? []);
		if ($top === [] && $central === []) {
			return;
		}
		echo '<h2>' . esc_html__('Summaries', 'aeg-ai-entity-graph') . '</h2>';
		echo '<div style="display: flex; gap: 24px; flex-wrap: wrap;">';
		if ($top !== []) {
			echo '<div><h3>' . esc_html__('Most frequent entities (posts)', 'aeg-ai-entity-graph') . '</h3><ol>';
			foreach ($top as $row) {
				echo '<li>' . self::entityLink((array) $row) . ' — ' . esc_html((string) (int) ($row['posts'] ?? 0)) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() / esc_url() parts: entityLink(), mergeLink() and the lists above.
			}
			echo '</ol></div>';
		}
		if ($central !== []) {
			echo '<div><h3>' . esc_html__('Central entities (other entities in the same posts)', 'aeg-ai-entity-graph') . '</h3><ol>';
			foreach ($central as $row) {
				echo '<li>' . self::entityLink((array) $row) . ' — ' . esc_html((string) (int) ($row['neighbours'] ?? 0)) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() / esc_url() parts: entityLink(), mergeLink() and the lists above.
			}
			echo '</ol></div>';
		}
		echo '</div>';
	}

	/**
	 * Findings of one rule.
	 *
	 * @param array<string, mixed> $report Report.
	 * @param string               $rule   Rule ID.
	 * @param string               $title  Section title.
	 * @param string               $help   What to do.
	 *
	 * @return void
	 */
	private static function renderRule(array $report, string $rule, string $title, string $help): void
	{
		$rows = [];
		foreach ((array) ($report['findings'] ?? []) as $key => $finding) {
			if (is_array($finding) && $rule === ($finding['rule'] ?? '')) {
				$rows[(string) $key] = $finding;
			}
		}

		echo '<h2>' . esc_html($title) . ' — ' . esc_html((string) count($rows)) . '</h2>';
		echo '<p class="description">' . esc_html($help) . '</p>';
		if ($rows === []) {
			echo '<p>' . esc_html__('No findings.', 'aeg-ai-entity-graph') . '</p>';
			return;
		}

		echo '<table class="widefat striped" style="max-width: 1100px;"><thead><tr><th>' . esc_html__('Entity', 'aeg-ai-entity-graph')
			. '</th><th>' . esc_html__('Type', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Posts', 'aeg-ai-entity-graph')
			. '</th><th>' . esc_html__('Details', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('State', 'aeg-ai-entity-graph')
			. '</th></tr></thead><tbody>';
		foreach ($rows as $key => $finding) {
			$details = '';
			if ('AEG-KNOW-952' === $rule) {
				$details = implode(', ', array_map([ self::class, 'missingLabel' ], (array) ($finding['missing'] ?? [])));
			} elseif ('AEG-KNOW-950' === $rule) {
				$details = sprintf(
					/* translators: %s: date. */
					__('created %s', 'aeg-ai-entity-graph'),
					(string) ($finding['created'] ?? '')
				);
			}
			echo '<tr><td>' . self::entityLink($finding) . '</td><td>' . esc_html((string) ($finding['type'] ?? '')) . '</td><td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() / esc_url() parts: entityLink(), mergeLink() and the lists above.
				. esc_html((string) (int) ($finding['posts'] ?? 0)) . '</td><td>' . esc_html($details);
			if ('AEG-KNOW-951' === $rule) {
				echo ' <form method="post" style="display: inline;">';
				wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
				echo '<input type="hidden" name="aeg_kg_key" value="' . esc_attr($key) . '" />';
				submit_button(__('Wikidata not expected', 'aeg-ai-entity-graph'), 'small', 'aeg_kg_decide', false);
				echo '</form>';
			}
			echo '</td><td>' . esc_html(self::stateLabel((string) ($finding['state'] ?? ''))) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * AEG-KNOW-953: groups of active entities with the same Wikidata item.
	 *
	 * @param array<string, mixed> $report Report.
	 *
	 * @return void
	 */
	private static function renderSameWikidata(array $report): void
	{
		$rows = self::findingsOf($report, 'AEG-KNOW-953');

		echo '<h2>' . esc_html__('AEG-KNOW-953 — duplicates with the same Wikidata item', 'aeg-ai-entity-graph') . ' — ' . esc_html((string) count($rows)) . '</h2>';
		echo '<p class="description">' . esc_html__('Active entities with a link to one and the same Wikidata item: strong candidates for merging. If they are the same, merge them; if not, fix the wrong Wikidata link in the Site Dictionary.', 'aeg-ai-entity-graph') . '</p>';
		if ($rows === []) {
			echo '<p>' . esc_html__('No findings.', 'aeg-ai-entity-graph') . '</p>';
			return;
		}

		echo '<table class="widefat striped" style="max-width: 1100px;"><thead><tr><th>Wikidata</th><th>' . esc_html__('Entities', 'aeg-ai-entity-graph')
			. '</th><th>' . esc_html__('Already merged / deprecated', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Action', 'aeg-ai-entity-graph')
			. '</th><th>' . esc_html__('State', 'aeg-ai-entity-graph') . '</th></tr></thead><tbody>';
		foreach ($rows as $finding) {
			$members = (array) ($finding['members'] ?? []);
			$names   = [];
			$types   = [];
			foreach ($members as $member) {
				$types[(string) ($member['type'] ?? '')] = true;
				$names[] = self::entityLink((array) $member) . ' <code>#' . esc_html((string) (int) ($member['entity_id'] ?? 0)) . '</code> ('
					. esc_html((string) ($member['type'] ?? '')) . ', ' . esc_html(sprintf(
						/* translators: %d: number of posts. */
						__('posts: %d', 'aeg-ai-entity-graph'),
						(int) ($member['posts'] ?? 0)
					)) . ')';
			}
			$archived = [];
			foreach ((array) ($finding['archived'] ?? []) as $old) {
				$archived[] = self::entityLink((array) $old) . ' <code>#' . esc_html((string) (int) ($old['entity_id'] ?? 0)) . '</code> — ' . esc_html(\AEG\Entity\EntityService::statusLabel((string) ($old['status'] ?? '')));
			}

			// Merge into the entity with most posts; entities of different types cannot be merged.
			$merge = '';
			if (count($types) > 1) {
				$merge = '<strong>' . esc_html__('Different types: they cannot be merged. Check the type in the Site Dictionary and the Wikidata link.', 'aeg-ai-entity-graph') . '</strong>';
			} elseif (count($members) >= 2) {
				$sorted = $members;
				usort($sorted, static fn (array $a, array $b): int => [ -(int) ($a['posts'] ?? 0), (int) ($a['entity_id'] ?? 0) ] <=> [ -(int) ($b['posts'] ?? 0), (int) ($b['entity_id'] ?? 0) ]);
				$merge = self::mergeLink((int) ($sorted[1]['entity_id'] ?? 0), (int) ($sorted[0]['entity_id'] ?? 0));
			}
			$q = (string) ($finding['q'] ?? '');
			echo '<tr><td><a href="' . esc_url('https://www.wikidata.org/wiki/' . $q) . '" target="_blank" rel="noopener">' . esc_html($q) . '</a></td><td>'
				. implode('<br>', $names) . '</td><td>' . ($archived === [] ? '—' : implode('<br>', $archived)) . '</td><td>' . $merge // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() / esc_url() parts: entityLink(), mergeLink() and the lists above.
				. '</td><td>' . esc_html(self::stateLabel((string) ($finding['state'] ?? ''))) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * AEG-KNOW-954: pairs with similar names, "check" first.
	 *
	 * @param array<string, mixed> $report Report.
	 *
	 * @return void
	 */
	private static function renderSimilarNames(array $report): void
	{
		$rows = self::findingsOf($report, 'AEG-KNOW-954');
		uasort($rows, static fn (array $a, array $b): int => [ 'check' === ($a['level'] ?? '') ? 0 : 1, -(int) ($a['posts'] ?? 0) ] <=> [ 'check' === ($b['level'] ?? '') ? 0 : 1, -(int) ($b['posts'] ?? 0) ]);

		echo '<h2>' . esc_html__('AEG-KNOW-954 — possible duplicates by name', 'aeg-ai-entity-graph') . ' — ' . esc_html((string) count($rows)) . '</h2>';
		echo '<p class="description">' . esc_html__('Pairs of entities with similar names (same words in another order, one name inside the other, or 1–2 letters apart). «Check» — the same type and one more match (a spelling of one is the name of the other, a common link, common posts); «For information» — the names only. Different Wikidata items are never shown as duplicates. Compare the two: if they are the same, merge them; if not, mark «These are different entities».', 'aeg-ai-entity-graph') . '</p>';
		if ($rows === []) {
			echo '<p>' . esc_html__('No findings.', 'aeg-ai-entity-graph') . '</p>';
			return;
		}

		echo '<table class="widefat striped" style="max-width: 1200px;"><thead><tr><th>' . esc_html__('Level', 'aeg-ai-entity-graph') . '</th><th>'
			. esc_html__('Entity', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Entity', 'aeg-ai-entity-graph') . '</th><th>'
			. esc_html__('Why', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Action', 'aeg-ai-entity-graph') . '</th><th>'
			. esc_html__('State', 'aeg-ai-entity-graph') . '</th></tr></thead><tbody>';
		foreach ($rows as $key => $finding) {
			$other = (array) ($finding['other'] ?? []);
			$why   = [ self::reasonLabel((string) ($finding['reason'] ?? '')) ];
			foreach ((array) ($finding['extra'] ?? []) as $extra) {
				$why[] = self::reasonLabel((string) $extra);
			}
			echo '<tr><td>' . esc_html('check' === ($finding['level'] ?? '') ? __('Check', 'aeg-ai-entity-graph') : __('For information', 'aeg-ai-entity-graph')) . '</td><td>'
				. self::entityLink($finding) . ' <code>#' . esc_html((string) (int) ($finding['entity_id'] ?? 0)) . '</code> (' . esc_html((string) ($finding['type'] ?? '')) . ', ' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() / esc_url() parts: entityLink(), mergeLink() and the lists above.
				. esc_html(sprintf(
					/* translators: %d: number of posts. */
					__('posts: %d', 'aeg-ai-entity-graph'),
					(int) ($finding['posts_self'] ?? $finding['posts'] ?? 0)
				)) . ')</td><td>'
				. self::entityLink($other) . ' <code>#' . esc_html((string) (int) ($other['entity_id'] ?? 0)) . '</code> (' . esc_html((string) ($other['type'] ?? '')) . ', ' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() / esc_url() parts: entityLink(), mergeLink() and the lists above.
				. esc_html(sprintf(
					/* translators: %d: number of posts. */
					__('posts: %d', 'aeg-ai-entity-graph'),
					(int) ($other['posts'] ?? 0)
				)) . ')</td><td>'
				. esc_html(implode('; ', $why)) . '</td><td>';
			if (($finding['type'] ?? '') === ($other['type'] ?? '')) {
				// Keep the entity with more posts (tie: the older one).
				$keepFirst = (int) ($finding['posts_self'] ?? $finding['posts'] ?? 0) >= (int) ($other['posts'] ?? 0);
				echo ($keepFirst
					? self::mergeLink((int) ($other['entity_id'] ?? 0), (int) ($finding['entity_id'] ?? 0)) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() / esc_url() parts: entityLink(), mergeLink() and the lists above.
					: self::mergeLink((int) ($finding['entity_id'] ?? 0), (int) ($other['entity_id'] ?? 0))) . ' ';
			}
			echo '<form method="post" style="display: inline;">';
			wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
			echo '<input type="hidden" name="aeg_kg_key" value="' . esc_attr((string) $key) . '" />';
			submit_button(__('These are different entities', 'aeg-ai-entity-graph'), 'small', 'aeg_kg_different', false);
			echo '</form></td><td>' . esc_html(self::stateLabel((string) ($finding['state'] ?? ''))) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * AEG-KNOW-955: candidates for the Site Dictionary (step 3a).
	 *
	 * @param array<string, mixed> $report Report.
	 *
	 * @return void
	 */
	private static function renderCandidates(array $report): void
	{
		$rows  = self::findingsOf($report, 'AEG-KNOW-955');
		$stats = is_array($report['candidates'] ?? null) ? $report['candidates'] : null;
		uasort($rows, static fn (array $a, array $b): int => [ -(int) ($a['posts'] ?? 0), mb_strtolower((string) ($a['name'] ?? ''), 'UTF-8') ] <=> [ -(int) ($b['posts'] ?? 0), mb_strtolower((string) ($b['name'] ?? ''), 'UTF-8') ]);

		echo '<h2>' . esc_html__('AEG-KNOW-955 — candidates for the Site Dictionary', 'aeg-ai-entity-graph') . ' — '
			. esc_html((string) (int) ($stats['total'] ?? count($rows))) . '</h2>';
		echo '<p class="description">' . esc_html__('Names that occur on the site but are not in the Site Dictionary: candidates, not entities. Sources: manual JSON-LD markup in the text of posts (from 1 post) and post titles (from 2 posts). The type is a guess. If it is an entity, add it to the Site Dictionary (or as a spelling of an existing entry) and run «Find entities in all posts»; if not, mark «Not for the Dictionary». AEG creates nothing.', 'aeg-ai-entity-graph') . '</p>';

		if (null === $stats) {
			echo '<p>' . esc_html__('Run the audit to find the candidates.', 'aeg-ai-entity-graph') . '</p>';
			return;
		}
		if (isset($stats['error'])) {
			echo '<p><strong>' . esc_html(sprintf(
				/* translators: %s: error message. */
				__('The candidates could not be found: %s. The rest of the audit is not affected.', 'aeg-ai-entity-graph'),
				(string) $stats['error']
			)) . '</strong></p>';
			return;
		}

		echo '<p>' . esc_html(sprintf(
			/* translators: 1: found, 2: shown, 3: hidden by decision, 4: posts with markup, 5: titles. */
			__('Found: %1$d, shown: %2$d, hidden by «Not for the Dictionary»: %3$d. Posts with manual JSON-LD in the text: %4$d; titles checked: %5$d.', 'aeg-ai-entity-graph'),
			(int) ($stats['total'] ?? 0),
			(int) ($stats['shown'] ?? 0),
			(int) ($stats['hidden'] ?? 0),
			(int) ($stats['markup_posts'] ?? 0),
			(int) ($stats['titles'] ?? 0)
		)) . '</p>';

		if ($rows === []) {
			echo '<p>' . esc_html__('No findings.', 'aeg-ai-entity-graph') . '</p>';
			return;
		}

		echo '<table class="widefat striped" style="max-width: 1300px;"><thead><tr><th>' . esc_html__('Candidate', 'aeg-ai-entity-graph')
			. '</th><th>' . esc_html__('Type (guess)', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Posts', 'aeg-ai-entity-graph')
			. '</th><th>' . esc_html__('Sources', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('Where it occurs', 'aeg-ai-entity-graph')
			. '</th><th>' . esc_html__('Action', 'aeg-ai-entity-graph') . '</th><th>' . esc_html__('State', 'aeg-ai-entity-graph')
			. '</th></tr></thead><tbody>';
		foreach ($rows as $key => $finding) {
			$name     = '<strong>' . esc_html((string) ($finding['name'] ?? '')) . '</strong>';
			$variants = array_map('strval', (array) ($finding['variants'] ?? []));
			if ($variants !== []) {
				$name .= '<br><span class="description">' . esc_html(sprintf(
					/* translators: %s: spellings. */
					__('forms: %s', 'aeg-ai-entity-graph'),
					implode('; ', $variants)
				)) . '</span>';
			}
			foreach ((array) ($finding['deprecated'] ?? []) as $old) {
				$name .= '<br><strong>' . esc_html__('A deprecated entity has this name — restore it instead of a new Dictionary entry:', 'aeg-ai-entity-graph')
					. '</strong> ' . self::entityLink((array) $old) . ' <code>#' . esc_html((string) (int) ($old['entity_id'] ?? 0)) . '</code>';
			}

			$sources = [];
			foreach ((array) ($finding['sources'] ?? []) as $source) {
				$sources[] = 'markup' === $source ? __('markup', 'aeg-ai-entity-graph') : __('title', 'aeg-ai-entity-graph');
			}

			$where = [];
			foreach ((array) ($finding['contexts'] ?? []) as $context) {
				$postId = (int) ($context['post_id'] ?? 0);
				$link   = '<a href="' . esc_url((string) get_edit_post_link($postId, 'raw')) . '">' . esc_html('' !== (string) ($context['title'] ?? '') ? (string) $context['title'] : '#' . $postId) . '</a>';
				$text   = (string) ($context['text'] ?? '');
				if ('text' === ($context['where'] ?? '')) {
					$where[] = $link . '<br><span class="description">' . esc_html($text) . '</span>';
				} elseif ('markup' === ($context['where'] ?? '') && '' === $text) {
					$where[] = $link . ' <span class="description">(' . esc_html__('only in the markup', 'aeg-ai-entity-graph') . ')</span>';
				} else {
					$where[] = $link;
				}
			}

			$type      = (string) ($finding['type'] ?? '');
			$dictType  = in_array($type, [ 'Place', 'Organization', 'Person', 'Thing', 'DefinedTerm' ], true) ? $type : 'Place';
			$state     = self::stateLabel((string) ($finding['state'] ?? ''));
			$review    = is_array($finding['review'] ?? null) ? $finding['review'] : null;
			if (null !== $review) {
				$state = sprintf(
					/* translators: 1: posts at the decision, 2: date. */
					__('review: new posts (was %1$d on %2$s, «Not for the Dictionary»)', 'aeg-ai-entity-graph'),
					(int) ($review['posts'] ?? 0),
					(string) ($review['at'] ?? '')
				);
			}

			echo '<tr><td>' . $name . '</td><td>' . esc_html('' !== $type ? $type : '—') . '</td><td>' . esc_html((string) (int) ($finding['posts'] ?? 0)) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() / esc_url() parts: entityLink(), mergeLink() and the lists above.
				. '</td><td>' . esc_html(implode(', ', $sources)) . '</td><td>' . implode('<br>', $where) . '</td><td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() / esc_url() parts: entityLink(), mergeLink() and the lists above.
				. '<a class="button button-small" href="' . esc_url(admin_url('admin.php?page=aeg-dictionary&type=' . $dictType)) . '">' . esc_html__('Open the Dictionary', 'aeg-ai-entity-graph') . '</a> '
				. '<form method="post" style="display: inline;">';
			wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
			echo '<input type="hidden" name="aeg_kg_key" value="' . esc_attr((string) $key) . '" />';
			submit_button(__('Not for the Dictionary', 'aeg-ai-entity-graph'), 'small', 'aeg_kg_not_dictionary', false);
			echo '</form></td><td>' . esc_html($state) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Findings of one rule, keyed.
	 *
	 * @param array<string, mixed> $report Report.
	 * @param string               $rule   Rule ID.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function findingsOf(array $report, string $rule): array
	{
		$rows = [];
		foreach ((array) ($report['findings'] ?? []) as $key => $finding) {
			if (is_array($finding) && $rule === ($finding['rule'] ?? '')) {
				$rows[(string) $key] = $finding;
			}
		}
		return $rows;
	}

	/**
	 * Link to the Entity Merger with both entities chosen.
	 *
	 * @param int $source Entity merged away.
	 * @param int $target Entity kept.
	 *
	 * @return string HTML.
	 */
	private static function mergeLink(int $source, int $target): string
	{
		if ($source <= 0 || $target <= 0) {
			return '';
		}
		return '<a class="button button-small" href="' . esc_url(admin_url('admin.php?page=' . EntityMergePage::PAGE_SLUG . '&source=' . $source . '&target=' . $target)) . '">'
			. esc_html__('Compare and merge', 'aeg-ai-entity-graph') . '</a>';
	}

	/**
	 * @param string $reason Reason key.
	 *
	 * @return string
	 */
	private static function reasonLabel(string $reason): string
	{
		switch ($reason) {
			case 'same_tokens':
				return __('the same words', 'aeg-ai-entity-graph');
			case 'contained':
				return __('one name inside the other', 'aeg-ai-entity-graph');
			case 'typo':
				return __('1–2 letters apart', 'aeg-ai-entity-graph');
			case 'alias':
				return __('a spelling of one is the name of the other', 'aeg-ai-entity-graph');
			case 'same_as':
				return __('a common link', 'aeg-ai-entity-graph');
			case 'posts':
				return __('common posts', 'aeg-ai-entity-graph');
			default:
				return $reason;
		}
	}

	/**
	 * Findings gone since the previous run.
	 *
	 * @param array<string, mixed> $report Report.
	 *
	 * @return void
	 */
	private static function renderResolved(array $report): void
	{
		$resolved = (array) ($report['resolved'] ?? []);
		if ($resolved === []) {
			return;
		}
		echo '<h2>' . esc_html__('Resolved since the previous run', 'aeg-ai-entity-graph') . ' — ' . esc_html((string) count($resolved)) . '</h2><ul>';
		foreach ($resolved as $row) {
			echo '<li>' . esc_html((string) ($row['rule'] ?? '')) . ': ' . self::entityLink((array) $row) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() / esc_url() parts: entityLink(), mergeLink() and the lists above.
		}
		echo '</ul>';
	}

	/**
	 * Editor decisions, with "remove".
	 *
	 * @return void
	 */
	private static function renderDecisions(): void
	{
		$decisions = KnowledgeGraphAudit::decisions();
		if ($decisions === []) {
			return;
		}
		echo '<h2>' . esc_html__('Editor decisions', 'aeg-ai-entity-graph') . ' — ' . esc_html((string) count($decisions)) . '</h2>';
		echo '<table class="widefat striped" style="max-width: 900px;"><tbody>';
		foreach ($decisions as $key => $decision) {
			$parts = explode(':', (string) $key, 2);
			$links = [];
			if ('955' === $parts[0]) {
				// A candidate, not an entity: its name and posts at the decision.
				$links[] = esc_html(sprintf(
					/* translators: 1: name, 2: posts. */
					__('%1$s (posts: %2$d)', 'aeg-ai-entity-graph'),
					(string) ($decision['name'] ?? ''),
					(int) ($decision['posts'] ?? 0)
				));
				$parts[1] = '';
			}
			foreach (explode('-', (string) ($parts[1] ?? '')) as $rawId) {
				$entityId = (int) $rawId;
				if ($entityId <= 0) {
					continue;
				}
				$entity  = class_exists('\AEG\Repository\EntityRepository') ? ( new \AEG\Repository\EntityRepository() )->findById($entityId) : null;
				$links[] = self::entityLink([ 'entity_id' => $entityId, 'name' => null !== $entity ? $entity->getName() : '#' . $entityId ]);
			}
			$label = (string) ($decision['decision'] ?? '');
			if (KnowledgeGraphAudit::DECISION_NO_WIKIDATA === $label) {
				$label = __('Wikidata not expected', 'aeg-ai-entity-graph');
			} elseif (KnowledgeGraphAudit::DECISION_DIFFERENT === $label) {
				$label = __('These are different entities', 'aeg-ai-entity-graph');
			} elseif ('not_for_dictionary' === $label) {
				$label = __('Not for the Dictionary', 'aeg-ai-entity-graph');
			}
			$user   = get_userdata((int) ($decision['user'] ?? 0));
			$label .= $user instanceof \WP_User ? ', ' . $user->display_name : '';
			echo '<tr><td>AEG-KNOW-' . esc_html((string) $parts[0]) . '</td><td>'
				. implode(' — ', $links) . '</td><td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_html() / esc_url() parts: entityLink(), mergeLink() and the lists above.
				. esc_html($label)
				. ' (' . esc_html((string) ($decision['at'] ?? '')) . ')</td><td><form method="post">';
			wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
			echo '<input type="hidden" name="aeg_kg_key" value="' . esc_attr((string) $key) . '" />';
			submit_button(__('Remove', 'aeg-ai-entity-graph'), 'small', 'aeg_kg_undo', false);
			echo '</form></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Link to the entity card.
	 *
	 * @param array<string, mixed> $row Row with entity_id and name.
	 *
	 * @return string HTML.
	 */
	private static function entityLink(array $row): string
	{
		$id   = (int) ($row['entity_id'] ?? 0);
		$name = (string) ($row['name'] ?? ('#' . $id));
		if ($id <= 0) {
			return esc_html($name);
		}
		return '<a href="' . esc_url(admin_url('admin.php?page=' . EntityEditPage::PAGE_SLUG . '&id=' . $id)) . '">' . esc_html($name) . '</a>';
	}

	/**
	 * @param string $state first | new | kept.
	 *
	 * @return string
	 */
	private static function stateLabel(string $state): string
	{
		switch ($state) {
			case 'new':
				return __('new', 'aeg-ai-entity-graph');
			case 'kept':
				return __('kept', 'aeg-ai-entity-graph');
			default:
				return '—';
		}
	}

	/**
	 * @param mixed $key Missing item.
	 *
	 * @return string
	 */
	public static function missingLabel($key): string
	{
		switch ((string) $key) {
			case 'description':
				return __('description', 'aeg-ai-entity-graph');
			case 'definition':
				return __('definition', 'aeg-ai-entity-graph');
			case 'links':
				return __('links (sameAs)', 'aeg-ai-entity-graph');
			case 'org_kind':
				return __('organization type', 'aeg-ai-entity-graph');
			case 'place_kind':
				return __('place type', 'aeg-ai-entity-graph');
			case 'iso_alpha2':
				return __('country code', 'aeg-ai-entity-graph');
			case 'geo':
				return __('coordinates or parent place', 'aeg-ai-entity-graph');
			case 'thing_kind':
				return __('kind of object', 'aeg-ai-entity-graph');
			default:
				return (string) $key;
		}
	}
}
