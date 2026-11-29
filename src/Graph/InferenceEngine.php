<?php
/**
 * Inference Engine v1 (GRAPH-BUILDER-DESIGN §7, M7.4).
 *
 * Hard constraints (§7.1):
 *   - deterministic rules only;
 *   - registered rules only;
 *   - edges between EXISTING nodes only (rules never create nodes
 *     and never pull nodes from the global graph).
 *
 * Registry v1 (§7.3):
 *   - GR-001 (active): Article—about→Person + Person—worksFor→Organization
 *     (Organization present in the graph) ⇒ Article—mentions→Organization;
 *   - GR-002 (registered; activation deferred): Event—locatedIn→Place
 *     ⇒ Article—spatialCoverage→Place (requires EventDetector).
 *
 * Confidence of an inferred edge = min(confidence of inputs) (§7.2).
 * Provenance of an inferred edge: source = 'rule:{rule_id}' (§5.1).
 *
 * Out of scope (§7.4): probabilistic inference, one-hop enrichment,
 * "probably worksFor" — future AI Graph Reasoner component.
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */

declare(strict_types=1);

namespace AEG\Graph;

final class InferenceEngine
{
	/** @var array<string, InferenceRule> */
	private array $rules = [];

	public function __construct()
	{
		$this->register(new InferenceRule(
			'GR-001',
			EdgeType::MENTIONS,
			InferenceRule::STATUS_ACTIVE,
			'Article about Person + Person worksFor Organization (present) => Article mentions Organization.'
		));
		$this->register(new InferenceRule(
			'GR-002',
			EdgeType::SPATIAL_COVERAGE,
			InferenceRule::STATUS_REGISTERED,
			'Event locatedIn Place => Article spatialCoverage Place. Activation deferred until EventDetector.'
		));
	}

	/**
	 * @param InferenceRule $rule Rule to register.
	 * @return void
	 */
	public function register(InferenceRule $rule): void
	{
		$this->rules[$rule->rule_id] = $rule;
	}

	/**
	 * @return array<string, InferenceRule>
	 */
	public function all(): array
	{
		return $this->rules;
	}

	/**
	 * Run all ACTIVE rules over the given nodes/edges.
	 *
	 * Callable signature matches GraphBuilder::setInference():
	 *   fn(array $nodes, array $edges, int $postId):
	 *     array{edges: array<int, GraphEdge>, applied: array<int, string>}
	 *
	 * @param array<string, GraphNode> $nodes  Graph nodes (keyed by node_id).
	 * @param array<int, GraphEdge>    $edges  Graph edges.
	 * @param int                      $postId Post ID.
	 * @return array{edges: array<int, GraphEdge>, applied: array<int, string>}
	 */
	public function __invoke(array $nodes, array $edges, int $postId): array
	{
		$nodeById = [];
		foreach ($nodes as $node) {
			$nodeById[$node->node_id] = $node;
		}

		$newEdges = [];
		$applied  = [];

		if (isset($this->rules['GR-001']) && $this->rules['GR-001']->isActive()) {
			$inferred = $this->runGr001($nodeById, $edges);
			if ($inferred !== []) {
				$newEdges = array_merge($newEdges, $inferred);
				$applied[] = 'GR-001';
			}
		}

		// GR-002: registered but deferred — intentionally not executed in v1.

		return [
			'edges'   => $newEdges,
			'applied' => $applied,
		];
	}

	/**
	 * GR-001 matcher: deterministic, existing-nodes-only.
	 *
	 * @param array<string, GraphNode> $nodeById Nodes indexed by node_id.
	 * @param array<int, GraphEdge>    $edges    Current edges.
	 * @return array<int, GraphEdge>
	 */
	private function runGr001(array $nodeById, array $edges): array
	{
		$aboutEdges    = [];
		$worksForBySource = [];
		$seenMentions  = [];

		foreach ($edges as $edge) {
			if (EdgeType::ABOUT === $edge->type) {
				$aboutEdges[] = $edge;
			} elseif (EdgeType::WORKS_FOR === $edge->type) {
				$worksForBySource[$edge->source_id][] = $edge;
			} elseif (EdgeType::MENTIONS === $edge->type) {
				$seenMentions[$edge->source_id . '|' . $edge->target_id] = true;
			}
		}

		$newEdges = [];

		foreach ($aboutEdges as $about) {
			$article = $nodeById[$about->source_id] ?? null;
			$person  = $nodeById[$about->target_id] ?? null;
			if (null === $article || NodeType::ARTICLE !== $article->type) {
				continue;
			}
			if (null === $person || NodeType::PERSON !== $person->type) {
				continue;
			}

			foreach ($worksForBySource[$person->node_id] ?? [] as $worksFor) {
				$organization = $nodeById[$worksFor->target_id] ?? null;
				if (null === $organization || NodeType::ORGANIZATION !== $organization->type) {
					continue;
				}

				$key = $article->node_id . '|' . $organization->node_id;
				if (isset($seenMentions[$key])) {
					continue; // dedup: do not duplicate an existing mentions edge
				}
				$seenMentions[$key] = true;

				$newEdges[] = new GraphEdge(
					$article->node_id,
					$organization->node_id,
					EdgeType::MENTIONS,
					min($about->confidence, $worksFor->confidence),
					new Provenance(Provenance::ruleSource('GR-001'))
				);
			}
		}

		return $newEdges;
	}
} 