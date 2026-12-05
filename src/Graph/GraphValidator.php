<?php
/**
 * Graph Validator (GRAPH-BUILDER-DESIGN §8, M7.6).
 *
 * Deterministic, DTO-only validation of a Publication Graph
 * (no storage reads). Foundation for M9 Validator rules.
 *
 * M9.2: per-rule severity is resolved from the machine-readable
 * Rule Registry (RuleRegistry::severityOrFail); this class owns
 * only the Conditions. The SEVERITY_* constants remain as the
 * ERROR|WARNING|NOTICE vocabulary (AEG-ENGINE-SPECIFICATION §2.3),
 * not as a per-rule severity map.
 *
 * Checks (v1):
 *   AEG-GRAPH-001 broken edge (endpoint missing in nodes)      ERROR
 *   AEG-GRAPH-002 orphan node (no edges)                       WARNING
 *   AEG-GRAPH-003 unresolved merged / excluded status          ERROR
 *   AEG-GRAPH-004 invalid provenance (empty source)            ERROR
 *       (defense-in-depth: the Provenance DTO rejects an empty
 *       source at construction time; this rule guards only paths
 *       that bypass the DTO invariants)
 *   AEG-GRAPH-005 weak provenance (generic 'detected')         NOTICE
 *   AEG-GRAPH-006 dictionary violation (type/category, edge)   ERROR
 *   AEG-GRAPH-007 duplicate node_id                            ERROR
 *   AEG-GRAPH-008 duplicate edge (source|type|target)          WARNING
 *   AEG-GRAPH-009 missing Article system node                  ERROR
 *
 * Severity vocabulary aligned with AEG-ENGINE-SPECIFICATION §2.3;
 * severity values themselves live in AEG-RULES.md (Rule Registry).
 *
 * v1.2 rev. 3 (R4): AEG-GRAPH-002 Condition exempts standalone-by-design
 * content node types (STANDALONE_TYPES; v1: Question). Such nodes carry no
 * edges by normative decision (GRAPH-BUILDER-DESIGN §3.4 v1.2, §6.1 rev. 2);
 * flagging them would emit false WARNINGs on every FAQ question. Severity and
 * registry entry unchanged; this class owns Conditions only (M9.2).
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */
declare(strict_types=1);

namespace AEG\Graph;

use AEG\Validator\RuleRegistry;

final class GraphValidator
{
	public const SEVERITY_ERROR   = 'ERROR';
	public const SEVERITY_WARNING = 'WARNING';
	public const SEVERITY_NOTICE  = 'NOTICE';

	/**
	 * Node types that are standalone by design (no edges in v1):
	 * exempt from the AEG-GRAPH-002 orphan check (GRAPH-BUILDER-DESIGN
	 * v1.2 rev. 3, M7.6; §3.4 v1.2 standalone-узлы).
	 *
	 * @var string[]
	 */
	private const STANDALONE_TYPES = [
		NodeType::QUESTION,
	];

	/**
	 * Validate a Publication Graph.
	 *
	 * @param PublicationGraph $graph Graph to validate.
	 *
	 * @return array<int, array{rule_id: string, severity: string, message: string, ref: string|null}>
	 */
	public function validate(PublicationGraph $graph): array
	{
		$issues = [];
		$nodes  = $graph->nodes;
		$edges  = $graph->edges;

		/** @var array<string, int> $nodeIdCounts */
		$nodeIdCounts = [];
		foreach ($nodes as $node) {
			$nodeIdCounts[$node->node_id] = ($nodeIdCounts[$node->node_id] ?? 0) + 1;
		}

		// AEG-GRAPH-007: duplicate node ids.
		foreach ($nodeIdCounts as $nodeId => $count) {
			if ($count > 1) {
				$issues[] = $this->issue(
					'AEG-GRAPH-007',
					sprintf(/* translators: %s: node ID, %d: number of occurrences. */ __('Duplicate node_id "%1$s" (%2$d occurrences).', 'aeg-ai-entity-graph'), $nodeId, $count),
					$nodeId
				);
			}
		}

		// AEG-GRAPH-009: missing Article system node.
		$articleId = 'post:' . $graph->post_id;
		if (!isset($nodeIdCounts[$articleId])) {
			$issues[] = $this->issue(
				'AEG-GRAPH-009',
				sprintf(/* translators: %s: node ID. */ __('Missing Article system node "%s".', 'aeg-ai-entity-graph'), $articleId),
				$articleId
			);
		}

		/** @var array<string, bool> $referenced */
		$referenced = [];
		/** @var array<string, int> $edgeKeys */
		$edgeKeys = [];
		foreach ($edges as $index => $edge) {
			// AEG-GRAPH-001: broken edges.
			if (!isset($nodeIdCounts[$edge->source_id])) {
				$issues[] = $this->issue(
					'AEG-GRAPH-001',
					sprintf(/* translators: %d: edge number, %s: node ID. */ __('Edge #%1$d source "%2$s" not present in nodes.', 'aeg-ai-entity-graph'), $index, $edge->source_id),
					$edge->source_id
				);
			}
			if (!isset($nodeIdCounts[$edge->target_id])) {
				$issues[] = $this->issue(
					'AEG-GRAPH-001',
					sprintf(/* translators: %d: edge number, %s: node ID. */ __('Edge #%1$d target "%2$s" not present in nodes.', 'aeg-ai-entity-graph'), $index, $edge->target_id),
					$edge->target_id
				);
			}
			$referenced[$edge->source_id] = true;
			$referenced[$edge->target_id] = true;

			// AEG-GRAPH-008: duplicate edges.
			$key           = $edge->source_id . '|' . $edge->type . '|' . $edge->target_id;
			$edgeKeys[$key] = ($edgeKeys[$key] ?? 0) + 1;
		}
		foreach ($edgeKeys as $key => $count) {
			if ($count > 1) {
				$issues[] = $this->issue(
					'AEG-GRAPH-008',
					sprintf(/* translators: %s: edge key, %d: number of occurrences. */ __('Duplicate edge "%1$s" (%2$d occurrences).', 'aeg-ai-entity-graph'), $key, $count),
					$key
				);
			}
		}

		// Node-level checks.
		foreach ($nodes as $node) {
			// AEG-GRAPH-002: orphan nodes (standalone-by-design content
			// types exempt per GRAPH-BUILDER-DESIGN v1.2 rev. 3, M7.6).
			if (!isset($referenced[$node->node_id])
				&& !in_array($node->type, self::STANDALONE_TYPES, true)
			) {
				$issues[] = $this->issue(
					'AEG-GRAPH-002',
					sprintf(/* translators: %s: node ID. */ __('Node "%s" has no edges.', 'aeg-ai-entity-graph'), $node->node_id),
					$node->node_id
				);
			}

			// AEG-GRAPH-003: unresolved merged / excluded status.
			if ($node->isEntity()
				&& null !== $node->status
				&& !in_array($node->status, [GraphNode::STATUS_VERIFIED, GraphNode::STATUS_DETECTED], true)
			) {
				$issues[] = $this->issue(
					'AEG-GRAPH-003',
					sprintf(/* translators: first %s: node ID, second %s: entity status code. */ __('Entity node "%1$s" carries excluded status "%2$s".', 'aeg-ai-entity-graph'), $node->node_id, (string) $node->status),
					$node->node_id
				);
			}

			// AEG-GRAPH-006: dictionary violations (node side).
			if (!NodeType::isValid($node->type)
				|| NodeType::categoryOf($node->type) !== $node->category
			) {
				$issues[] = $this->issue(
					'AEG-GRAPH-006',
					sprintf(/* translators: first %s: node ID, second %s: type, third %s: category. */ __('Node "%1$s" type "%2$s" not consistent with category "%3$s".', 'aeg-ai-entity-graph'), $node->node_id, $node->type, $node->category),
					$node->node_id
				);
			}

			// AEG-GRAPH-004 / 005: provenance quality (node side).
			if ('' === trim($node->provenance->source)) {
				$issues[] = $this->issue(
					'AEG-GRAPH-004',
					sprintf(/* translators: %s: node ID. */ __('Node "%s" provenance source is empty.', 'aeg-ai-entity-graph'), $node->node_id),
					$node->node_id
				);
			} elseif ('detected' === $node->provenance->source) {
				$issues[] = $this->issue(
					'AEG-GRAPH-005',
					sprintf(/* translators: %s: node ID. */ __('Node "%s" provenance source is generic "detected".', 'aeg-ai-entity-graph'), $node->node_id),
					$node->node_id
				);
			}
		}

		// Edge-level checks.
		foreach ($edges as $index => $edge) {
			// AEG-GRAPH-006: dictionary violations (edge side).
			if (!EdgeType::isValid($edge->type)) {
				$issues[] = $this->issue(
					'AEG-GRAPH-006',
					sprintf(/* translators: %d: edge number, %s: edge type. */ __('Edge #%1$d type "%2$s" not in controlled dictionary.', 'aeg-ai-entity-graph'), $index, $edge->type),
					$edge->type
				);
			}

			// AEG-GRAPH-004 / 005: provenance quality (edge side).
			if ('' === trim($edge->provenance->source)) {
				$issues[] = $this->issue(
					'AEG-GRAPH-004',
					sprintf(/* translators: %d: edge number. */ __('Edge #%d provenance source is empty.', 'aeg-ai-entity-graph'), $index),
					$edge->type
				);
			} elseif ('detected' === $edge->provenance->source) {
				$issues[] = $this->issue(
					'AEG-GRAPH-005',
					sprintf(/* translators: %d: edge number. */ __('Edge #%d provenance source is generic "detected".', 'aeg-ai-entity-graph'), $index),
					$edge->type
				);
			}
		}

		return $issues;
	}

	/**
	 * Whether the issue list contains at least one ERROR.
	 *
	 * @param array<int, array{rule_id: string, severity: string, message: string, ref: string|null}> $issues Issues.
	 *
	 * @return bool
	 */
	public function hasErrors(array $issues): bool
	{
		foreach ($issues as $issue) {
			if (self::SEVERITY_ERROR === $issue['severity']) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Build a diagnostic record (Engine-compatible shape, §8.2).
	 *
	 * Severity is resolved from the Rule Registry (M9.2); this
	 * validator owns only the Condition and the message.
	 *
	 * @param string      $ruleId  Rule ID.
	 * @param string      $message Human-readable message.
	 * @param string|null $ref     Affected node_id / edge key.
	 *
	 * @return array{rule_id: string, severity: string, message: string, ref: string|null}
	 */
	private function issue(string $ruleId, string $message, ?string $ref): array
	{
		return [
			'rule_id'  => $ruleId,
			'severity' => RuleRegistry::severityOrFail($ruleId),
			'message'  => $message,
			'ref'      => $ref,
		];
	}
}