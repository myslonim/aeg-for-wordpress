<?php
/**
 * Mapper Contract Guard (SCHEMA-ENGINE-DESIGN §4.5, M8.1).
 *
 * Emergency defence-in-depth layer BEFORE the Schema Mapper:
 * detects PublicationGraph contract violations (unpublishable
 * entity statuses) and removes the offending node together with
 * all edges referencing it (drop, not redirect — mirrors
 * GRAPH-BUILDER-DESIGN §4).
 *
 * First layer of AEG-SCHEMA-006 (WARNING, graceful degradation);
 * the second layer lives in the Schema Validator (M8.6, ERROR).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

use AEG\Graph\PublicationGraph;
use AEG\Support\Logger;

final class MapperContractGuard
{
	/**
	 * Sanitize a Publication Graph before mapping.
	 *
	 * @param PublicationGraph $graph Input graph.
	 *
	 * @return PublicationGraph Sanitized graph (excluded nodes
	 *                          and their edges removed). Returns the
	 *                          same instance when no violation found.
	 */
	public function guard(PublicationGraph $graph): PublicationGraph
	{
		$validNodes = [];
		$excluded   = [];

		foreach ($graph->nodes as $node) {
			if ($node->isEntity()
				&& ! in_array($node->status, [ 'verified', 'detected' ], true)
			) {
				$excluded[ $node->node_id ] = true;
				Logger::warning(
					'Contract violation: excluded lifecycle status in PublicationGraph',
					[
						'context' => 'schema_engine',
						'node_id' => $node->node_id,
						'status'  => (string) $node->status,
						'rule_id' => 'AEG-SCHEMA-006',
					]
				);
				continue;
			}
			$validNodes[] = $node;
		}

		// Fast path: no violation detected.
		if ($excluded === []) {
			return $graph;
		}

		// Edges referencing excluded nodes are dropped
		// (not redirected) — mirrors GRAPH-BUILDER-DESIGN §4.
		$validEdges = [];
		foreach ($graph->edges as $edge) {
			if (isset($excluded[ $edge->source_id ])
				|| isset($excluded[ $edge->target_id ])
			) {
				continue;
			}
			$validEdges[] = $edge;
		}

		return $graph->withNodesAndEdges($validNodes, $validEdges);
	}
} 