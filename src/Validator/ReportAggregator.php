<?php
/**
 * AEG Report Aggregator (M9.3).
 *
 * Normalizes the three validator result shapes into Diagnostic
 * records (AEG-ENGINE-SPECIFICATION §8.2):
 *   - RuleRunner asset results   {result, target, evidence}  → source rule_runner;
 *   - GraphValidator issues      {rule_id, severity, message, ref} → source graph_validator;
 *   - SchemaValidator issues     {rule_id, severity, message, context} → source schema_validator.
 *
 * Severity and dimension are resolved from the Rule Registry (SSOT).
 * A missing registry entry is a governance desync: a WARNING is logged
 * (context rule_engine) and severity defaults to WARNING for display
 * (report is diagnostic UI, not an output gate).
 *
 * The graph is obtained through the M7.5 procedural API
 * (aeg_graph_get) or the DIP provider GraphBuilderAdapter —
 * never through a static GraphBuilder call (get() is an instance
 * method). The schema leg is composed through SchemaDocumentComposer
 * when its contract is available; otherwise a meta NOTICE is recorded
 * instead of a fatal (M9.3 safety guard).
 *
 * M10.5-UI: PASS results of the tech leg are additionally collected
 * into ValidatorReport::passedRules (rule_id, dimension, evidence)
 * for the "what was checked" tranche of the validator report.
 *
 * @package AEG\Validator
 * @since   1.0.0-alpha11
 */

declare(strict_types=1);

namespace AEG\Validator;

use AEG\Graph\GraphValidator;
use AEG\Graph\PublicationGraph;
use AEG\Schema\SchemaDocument;
use AEG\Schema\SchemaValidator;
use AEG\Support\Logger;

final class ReportAggregator
{
	/** Meta rule_id for aggregator-level notices (not a registry rule). */
	public const META_RULE_ID = 'meta';

	/**
	 * Build a full report for a post (tech + graph + schema legs).
	 *
	 * @param int $postId WordPress post ID.
	 *
	 * @return ValidatorReport
	 */
	public static function forPost(int $postId): ValidatorReport
	{
		$report              = new ValidatorReport();
		$report->postId      = $postId;
		$report->generatedAt = gmdate('Y-m-d\TH:i:s\Z');

		self::attachTech($report, $postId);

		$graph = self::loadGraph($postId);
		if (null === $graph) {
			$report->add(self::meta(sprintf(/* translators: %d: post ID. */ __('Publication Graph unavailable for post %d', 'aeg-ai-entity-graph'), $postId)));
			return $report;
		}

		self::attachGraph($report, $graph);
		self::attachSchema($report, $graph);

		return $report;
	}

	/**
	 * Load the Publication Graph through supported entry points.
	 *
	 * Order: M7.5 procedural API (aeg_graph_get) → DIP provider
	 * (GraphBuilderAdapter). GraphBuilder::get() is an instance
	 * method and MUST NOT be called statically.
	 *
	 * @param int $postId Post ID.
	 *
	 * @return PublicationGraph|null
	 */
	private static function loadGraph(int $postId): ?PublicationGraph
	{
		if (function_exists('aeg_graph_get')) {
			$graph = aeg_graph_get($postId);
			if ($graph instanceof PublicationGraph) {
				return $graph;
			}
		}

		if (class_exists('\AEG\Schema\GraphBuilderAdapter')) {
			try {
				$graph = (new \AEG\Schema\GraphBuilderAdapter())->get($postId);
				if ($graph instanceof PublicationGraph) {
					return $graph;
				}
			} catch (\Throwable $e) {
				Logger::warning(
					'Report aggregator: graph provider failed.',
					[
						'context' => 'rule_engine',
						'post_id' => $postId,
						'message' => $e->getMessage(),
					]
				);
			}
		}

		return null;
	}

	/**
	 * Tech leg: RuleRunner asset results.
	 *
	 * PASS results increment passedCount AND are recorded into
	 * ValidatorReport::passedRules (M10.5-UI "what was checked"
	 * tranche: rule_id, dimension from the registry, evidence).
	 * NOT_APPLICABLE results are skipped entirely (neither passed
	 * nor diagnostics). Everything else becomes a Diagnostic record.
	 *
	 * @param ValidatorReport $report Report.
	 * @param int             $postId Post ID.
	 *
	 * @return void
	 */
	private static function attachTech(ValidatorReport $report, int $postId): void
	{
		$results = (new RuleRunner())->runForPost($postId);

		foreach ($results as $result) {
			$outcome = (string) ($result['result'] ?? '');

			if ('PASS' === $outcome) {
				$ruleId = (string) ($result['rule_id'] ?? '');
				$report->passedCount++;
				$report->addPassedRule(
					$ruleId,
					RuleRegistry::dimensionOf($ruleId) ?? 'n/a',
					(string) ($result['evidence'] ?? '')
				);
				continue;
			}

			if ('NOT_APPLICABLE' === $outcome) {
				continue;
			}

			$ruleId = (string) ($result['rule_id'] ?? '');
			$report->add(self::diagnostic(
				$ruleId,
				self::severityFor($ruleId),
				sprintf('%s: %s', $outcome, (string) ($result['evidence'] ?? '')),
				'rule_runner',
				(string) ($result['target'] ?? 'html')
			));
		}
	}

	/**
	 * Graph leg: GraphValidator issues.
	 *
	 * @param ValidatorReport  $report Report.
	 * @param PublicationGraph $graph  Graph.
	 *
	 * @return void
	 */
	private static function attachGraph(ValidatorReport $report, PublicationGraph $graph): void
	{
		$issues = (new GraphValidator())->validate($graph);

		foreach ($issues as $issue) {
			$report->add(self::diagnostic(
				(string) $issue['rule_id'],
				(string) $issue['severity'],
				(string) $issue['message'],
				'graph_validator',
				isset($issue['ref']) ? (string) $issue['ref'] : null
			));
		}
	}

	/**
	 * Schema leg: SchemaValidator issues over the composed document.
	 *
	 * Guarded by contract probe: when SchemaDocumentComposer is absent
	 * or its compose() contract differs, a meta NOTICE is recorded
	 * instead of raising (report UI must never fatal).
	 *
	 * @param ValidatorReport  $report Report.
	 * @param PublicationGraph $graph  Graph.
	 *
	 * @return void
	 */
	private static function attachSchema(ValidatorReport $report, PublicationGraph $graph): void
	{
		$composer = '\AEG\Schema\SchemaDocumentComposer';

		if (! class_exists($composer) || ! method_exists($composer, 'compose')) {
			$report->add(self::meta(__('schema leg skipped: SchemaDocumentComposer contract not available', 'aeg-ai-entity-graph')));
			return;
		}

		try {
			// M10.7.1: same post context as SchemaOutput, so the report
			// validates the document that is actually published.
			$post    = get_post($graph->post_id);
			$context = $post instanceof \WP_Post && class_exists('\AEG\Context\PostContextBuilder')
				? \AEG\Context\PostContextBuilder::build($post)
				: [];

			$document = (new $composer())->compose($graph, $context);
		} catch (\Throwable $e) {
			$report->add(self::meta(sprintf(/* translators: %s: error message. */ __('schema leg failed: %s', 'aeg-ai-entity-graph'), $e->getMessage())));
			return;
		}

		if (! $document instanceof SchemaDocument) {
			$report->add(self::meta(__('schema leg skipped: composer returned non-SchemaDocument', 'aeg-ai-entity-graph')));
			return;
		}

		$issues = (new SchemaValidator())->validate($document, $graph)->issues();

		foreach ($issues as $issue) {
			$ref = $issue['context']['id'] ?? null;
			$report->add(self::diagnostic(
				(string) $issue['rule_id'],
				(string) $issue['severity'],
				(string) $issue['message'],
				'schema_validator',
				null !== $ref ? (string) $ref : null
			));
		}
	}

	/**
	 * Build a normalized diagnostic record.
	 *
	 * @param string      $ruleId   Rule ID.
	 * @param string      $severity Severity (ERROR|WARNING|NOTICE).
	 * @param string      $message  Human-readable message.
	 * @param string      $source   Validator family.
	 * @param string|null $ref      Affected target/reference.
	 *
	 * @return array{rule_id: string, severity: string, dimension: string, message: string, source: string, ref: string|null}
	 */
	private static function diagnostic(string $ruleId, string $severity, string $message, string $source, ?string $ref): array
	{
		return [
			'rule_id'   => $ruleId,
			'severity'  => $severity,
			'dimension' => RuleRegistry::dimensionOf($ruleId) ?? 'n/a',
			'message'   => $message,
			'source'    => $source,
			'ref'       => $ref,
		];
	}

	/**
	 * Aggregator-level meta notice (not a registry rule).
	 *
	 * @param string $message Message.
	 *
	 * @return array{rule_id: string, severity: string, dimension: string, message: string, source: string, ref: string|null}
	 */
	private static function meta(string $message): array
	{
		return [
			'rule_id'   => self::META_RULE_ID,
			'severity'  => 'NOTICE',
			'dimension' => 'n/a',
			'message'   => $message,
			'source'    => 'report_aggregator',
			'ref'       => null,
		];
	}

	/**
	 * Resolve severity from the registry; desync → WARNING + log.
	 *
	 * @param string $ruleId Rule ID.
	 *
	 * @return string
	 */
	private static function severityFor(string $ruleId): string
	{
		$severity = RuleRegistry::severityOf($ruleId);

		if (null === $severity) {
			Logger::warning(
				'Rule Registry desync: severity unknown for executed rule; display fallback WARNING.',
				[
					'context' => 'rule_engine',
					'rule_id' => $ruleId,
				]
			);
			return 'WARNING';
		}

		return $severity;
	}

	/**
	 * Group bulk summary rows into attention tiers (M9.4-UI).
	 *
	 * Tiers: blocking (errors > 0), recommended (warnings > 0),
	 * editorial (notices > 0). Clean rows are omitted. Pure data
	 * shaping: no storage, no logging, no ordering changes.
	 *
	 * @param array<string, mixed> $bulk Bulk summary (BulkValidator::lastReport()).
	 *
	 * @return array{blocking: array<int, array<string, mixed>>, recommended: array<int, array<string, mixed>>, editorial: array<int, array<string, mixed>>}
	 */
	public static function attentionTiers(array $bulk): array
	{
		$tiers = [ 'blocking' => [], 'recommended' => [], 'editorial' => [] ];
		$rows  = isset($bulk['posts']) && is_array($bulk['posts']) ? $bulk['posts'] : [];

		foreach ($rows as $row) {
			$errors   = (int) ($row['errors'] ?? 0);
			$warnings = (int) ($row['warnings'] ?? 0);
			$notices  = (int) ($row['notices'] ?? 0);

			if ($errors > 0) {
				$tiers['blocking'][] = $row;
				continue;
			}

			if ($warnings > 0) {
				$tiers['recommended'][] = $row;
				continue;
			}

			if ($notices > 0) {
				$tiers['editorial'][] = $row;
			}
		}

		return $tiers;
	}
} 