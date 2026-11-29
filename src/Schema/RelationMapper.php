<?php
/**
 * Relationship Mapper (SCHEMA-ENGINE-DESIGN §3.3, §4.1, §4.2, §5.0, M8.4).
 *
 * Attaches graph relationships to the mapped SchemaArticle node:
 * - about      ← Article—ABOUT→Entity edges (§4.2);
 * - mentions   ← Article—MENTIONS→Entity edges (§4.2);
 * - mainEntity ← Article—MAIN_ENTITY→Entity edge (§4.1, level 1 only:
 *                explicit editorial edge; no scoring, no inference).
 *
 * author / publisher references are owned by ArticleMapper (M8.2,
 * blocking fields of AEG-SCHEMA-008) and are NOT duplicated here;
 * the §3.3 grouping is organizational, not contractual.
 *
 * about / mentions are always serialized as JSON-LD lists (arrays)
 * for determinism (§2.6); values are SchemaReference objects to
 * global entity @id (§2.2). Duplicate edges to the same entity are
 * collapsed (AEG-SCHEMA-010 parity). Edges whose target is not an
 * entity node present in the guarded graph are skipped (defence
 * against dangling references, AEG-SCHEMA-004 parity).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

use AEG\Graph\EdgeType;
use AEG\Graph\PublicationGraph;
use AEG\Support\Logger;

final class RelationMapper
{
	/**
	 * Attach about / mentions / mainEntity to the Article node.
	 *
	 * @param SchemaArticle    $article Mapped Article node.
	 * @param PublicationGraph $graph   Guarded Publication Graph.
	 *
	 * @return void
	 */
	public function applyRelations(SchemaArticle $article, PublicationGraph $graph): void
	{
		$uri       = SchemaUriBuilder::fromGraph($graph);
		$articleId = 'post:' . $graph->post_id;

		$about = $this->referencesFor($graph, $articleId, EdgeType::ABOUT, $uri);
		if ($about !== []) {
			$article->properties['about'] = $about;
		}

		$mentions = $this->referencesFor($graph, $articleId, EdgeType::MENTIONS, $uri);
		if ($mentions !== []) {
			$article->properties['mentions'] = $mentions;
		}

		// mainEntity: explicit editorial edge only (§4.1, level 1).
		$targets = $this->edgeTargets($graph, $articleId, EdgeType::MAIN_ENTITY);
		if (count($targets) === 1) {
			$target = $targets[0];
			if ($this->isEntityNode($graph, $target)) {
				$reference = $uri->entityIdFromNodeId($target);
				if ($reference !== '') {
					$article->properties['mainEntity'] = new SchemaReference($reference);
				}
			}
		} elseif (count($targets) > 1) {
			Logger::warning(
				'Schema mapping skipped: conflicting MAIN_ENTITY edges',
				[
					'context' => 'schema_engine',
					'post_id' => $graph->post_id,
					'rule_id' => 'AEG-SCHEMA-012',
				]
			);
		}
	}

	/**
	 * Build deduplicated SchemaReference list for an edge type.
	 *
	 * @param PublicationGraph $graph    Graph.
	 * @param string           $sourceId Source node id.
	 * @param string           $edgeType EdgeType value.
	 * @param SchemaUriBuilder $uri      URI builder.
	 *
	 * @return array<int, SchemaReference>
	 */
	private function referencesFor(
		PublicationGraph $graph,
		string $sourceId,
		string $edgeType,
		SchemaUriBuilder $uri
	): array {
		$references = [];
		$seen       = [];
		foreach ($this->edgeTargets($graph, $sourceId, $edgeType) as $target) {
			if (! $this->isEntityNode($graph, $target)) {
				continue;
			}
			$reference = $uri->entityIdFromNodeId($target);
			if ($reference === '' || isset($seen[$reference])) {
				continue;
			}
			$seen[$reference] = true;
			$references[]    = new SchemaReference($reference);
		}
		return $references;
	}

	/**
	 * Collect edge targets of the given type from a source node,
	 * preserving graph edge order (determinism, §2.6).
	 *
	 * @param PublicationGraph $graph    Graph.
	 * @param string           $sourceId Source node id.
	 * @param string           $edgeType EdgeType value.
	 *
	 * @return array<int, string>
	 */
	private function edgeTargets(PublicationGraph $graph, string $sourceId, string $edgeType): array
	{
		$targets = [];
		foreach ($graph->edges as $edge) {
			if ($edge->source_id === $sourceId && $edge->type === $edgeType) {
				$targets[] = $edge->target_id;
			}
		}
		return $targets;
	}

	/**
	 * Whether a node_id exists in the graph and is an entity node.
	 *
	 * @param PublicationGraph $graph  Graph.
	 * @param string           $nodeId Node id.
	 *
	 * @return bool
	 */
	private function isEntityNode(PublicationGraph $graph, string $nodeId): bool
	{
		foreach ($graph->nodes as $node) {
			if ($node->node_id === $nodeId) {
				return $node->isEntity();
			}
		}
		return false;
	}
} 