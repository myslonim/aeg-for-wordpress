<?php
/**
 * Publication Graph DTO (GRAPH-BUILDER-DESIGN §6.2).
 *
 * The single canonical representation of a publication for all
 * downstream consumers (Schema Engine M8, future Validator M9,
 * future AI Graph Reasoner). Direct reads from Entity Storage
 * by consumers are forbidden (ARCHITECTURE §2.5).
 *
 * Note on graph_id (§6.2): it is NOT an immutable identity of
 * the graph. It is rebuilt on every build(). Versioning, diff
 * and history are deferred until M8/M9 requirements.
 *
 * Additive extension (M8.1, SCHEMA-ENGINE-DESIGN §4.5):
 * withNodesAndEdges() — immutable wither, used by
 * MapperContractGuard to drop excluded nodes together with
 * their edges (drop, not redirect).
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */

declare(strict_types=1);

namespace AEG\Graph;

final class PublicationGraph
{
	public const GRAPH_ID_PREFIX = 'pubgraph-';

	public readonly string $graph_id;
	public readonly int    $post_id;
	public readonly string $built_at;
	public readonly string $builder_version;
	/** @var GraphNode[] */
	public readonly array  $nodes;
	/** @var GraphEdge[] */
	public readonly array  $edges;
	/** @var array<string, mixed> */
	public readonly array  $metadata;

	/**
	 * Constructor.
	 *
	 * @param int                  $post_id         Post ID.
	 * @param string               $built_at        ISO 8601 build timestamp.
	 * @param string               $builder_version AEG version used to build.
	 * @param GraphNode[]          $nodes           Nodes.
	 * @param GraphEdge[]          $edges           Edges.
	 * @param array<string, mixed> $metadata        Build metadata (§6.2).
	 */
	public function __construct(
		int    $post_id,
		string $built_at,
		string $builder_version,
		array  $nodes = [],
		array  $edges = [],
		array  $metadata = []
	) {
		if ($post_id <= 0) {
			throw new \InvalidArgumentException('PublicationGraph::post_id must be > 0.');
		}
		if (trim($built_at) === '') {
			throw new \InvalidArgumentException('PublicationGraph::built_at must be non-empty.');
		}
		if (trim($builder_version) === '') {
			throw new \InvalidArgumentException(
				'PublicationGraph::builder_version must be non-empty.'
			);
		}
		foreach ($nodes as $node) {
			if (!$node instanceof GraphNode) {
				throw new \InvalidArgumentException(
					'PublicationGraph::nodes must contain GraphNode instances.'
				);
			}
		}
		foreach ($edges as $edge) {
			if (!$edge instanceof GraphEdge) {
				throw new \InvalidArgumentException(
					'PublicationGraph::edges must contain GraphEdge instances.'
				);
			}
		}
		$this->graph_id        = self::graphIdFor($post_id);
		$this->post_id         = $post_id;
		$this->built_at        = $built_at;
		$this->builder_version = $builder_version;
		$this->nodes           = array_values($nodes);
		$this->edges           = array_values($edges);
		$this->metadata        = $metadata;
	}

	/**
	 * Deterministic graph id (NOT an immutable identity, §6.2).
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string
	 */
	public static function graphIdFor(int $post_id): string
	{
		return self::GRAPH_ID_PREFIX . $post_id;
	}

	/**
	 * Immutable wither: returns a NEW instance with replaced nodes
	 * and edges (SCHEMA-ENGINE-DESIGN §4.5, M8.1).
	 *
	 * Readonly properties are not mutated; post_id, built_at,
	 * builder_version and metadata are carried over unchanged.
	 * Used by MapperContractGuard to drop excluded nodes together
	 * with their edges (drop, not redirect — mirrors
	 * GRAPH-BUILDER-DESIGN §4).
	 *
	 * @param GraphNode[] $nodes Nodes.
	 * @param GraphEdge[] $edges Edges.
	 *
	 * @return self New instance.
	 */
	public function withNodesAndEdges(array $nodes, array $edges): self
	{
		return new self(
			$this->post_id,
			$this->built_at,
			$this->builder_version,
			$nodes,
			$edges,
			$this->metadata
		);
	}

	/**
	 * Serialize the graph to a plain array (cache/storage format).
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'graph_id'        => $this->graph_id,
			'post_id'         => $this->post_id,
			'built_at'        => $this->built_at,
			'builder_version' => $this->builder_version,
			'nodes'           => array_map(
				static fn (GraphNode $n): array => $n->toArray(),
				$this->nodes
			),
			'edges'           => array_map(
				static fn (GraphEdge $e): array => $e->toArray(),
				$this->edges
			),
			'metadata'        => $this->metadata,
		];
	}

	/**
	 * Restore a graph from its array representation.
	 *
	 * @param array<string, mixed> $data Serialized graph.
	 *
	 * @return self
	 */
	public static function fromArray(array $data): self
	{
		$nodes = [];
		foreach ((array) ($data['nodes'] ?? []) as $node) {
			$nodes[] = GraphNode::fromArray((array) $node);
		}
		$edges = [];
		foreach ((array) ($data['edges'] ?? []) as $edge) {
			$edges[] = GraphEdge::fromArray((array) $edge);
		}
		return new self(
			(int)    ($data['post_id'] ?? 0),
			(string) ($data['built_at'] ?? ''),
			(string) ($data['builder_version'] ?? ''),
			$nodes,
			$edges,
			(array)  ($data['metadata'] ?? [])
		);
	}

	/**
	 * Number of nodes in the graph.
	 *
	 * @return int
	 */
	public function nodeCount(): int
	{
		return count($this->nodes);
	}

	/**
	 * Number of edges in the graph.
	 *
	 * @return int
	 */
	public function edgeCount(): int
	{
		return count($this->edges);
	}
} 