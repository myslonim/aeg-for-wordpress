<?php
/**
 * Entity Mapper (SCHEMA-ENGINE-DESIGN §3.3, §5.0, §5.2–§5.4, M8.3).
 *
 * Maps entity GraphNodes of a guarded PublicationGraph to Schema DTO
 * nodes: Person (§5.2), Organization (§5.3), Place (§5.4).
 * Event nodes are skipped until EventDetector exists (§5.5);
 * unmapped entity types are skipped with a WARNING (defence in depth).
 *
 * Rules enforced here:
 * - sameAs: validation + dedup per §4.4; omitted when empty (§2.5);
 * - geo: SchemaGeoCoordinates only when BOTH coordinates numeric;
 * - address: SchemaPostalAddress only for non-country places;
 * - containedInPlace: explicit property contained_in first, then the
 *   first LOCATED_IN edge to a Place node (§5.0 mapping table);
 * - Person jobTitle from metadata job_title; affiliation only from
 *   WORKS_FOR edges to Organization nodes of the same graph;
 *   Organization additionalType from metadata org_kind
 *   (RICH-ARTICLE-DESIGN §3.5–§3.6, M10.7.1);
 * - url from metadata page_url — the page of this site about the entity,
 *   Site Dictionary field (alpha27, variant Г); omitted when empty;
 * - main topic only (about / mainEntity; alpha27, variant Г step 3):
 *   description, geo, address, logo, jobTitle, affiliation,
 *   containedInPlace; a mentioned entity keeps @type, @id, name, url,
 *   sameAs, additionalType and the name parts;
 * - additional markup of the Site Dictionary entry (alpha28, §5.10,
 *   SchemaExtra): main topic only, never over a property AEG filled
 *   (except Place address);
 * - nothing is invented (§2.4); omission over emptiness (§2.5).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

use AEG\Graph\EdgeType;
use AEG\Graph\GraphNode;
use AEG\Graph\NodeType;
use AEG\Graph\PublicationGraph;
use AEG\Support\Logger;
use AEG\Support\SchemaExtra;

final class EntityMapper
{
	/**
	 * Map all entity nodes of a guarded graph.
	 *
	 * @param PublicationGraph $graph Guarded Publication Graph.
	 *
	 * @return array<int, SchemaNode> Mapped Schema nodes (skips nulls).
	 */
	public function mapAllEntities(PublicationGraph $graph): array
	{
		$mapped = [];
		foreach ($graph->nodes as $node) {
			if (! $node->isEntity()) {
				continue;
			}
			$schemaNode = $this->mapEntity($graph, $node);
			if (null !== $schemaNode) {
				$mapped[] = $schemaNode;
			}
		}
		return $mapped;
	}

	/**
	 * Map a single entity node to its Schema DTO node, with the additional
	 * markup of its Site Dictionary entry (alpha28, §5.10).
	 *
	 * @param PublicationGraph $graph Guarded Publication Graph.
	 * @param GraphNode        $node  Entity node.
	 *
	 * @return SchemaNode|null Null for reserved/unmapped types.
	 */
	public function mapEntity(PublicationGraph $graph, GraphNode $node): ?SchemaNode
	{
		$schemaNode = $this->mapEntityNode($graph, $node);
		if (null !== $schemaNode) {
			$this->applyExtra($graph, $node, $schemaNode);
		}
		return $schemaNode;
	}

	/**
	 * Additional markup (alpha28, AEO/GEO item 4 step 2, §5.10): properties
	 * of the Site Dictionary entry without their own field, main topic only
	 * (like every property from the dictionary). Filtered again for the type
	 * of the node; a property AEG already filled wins, except the ones the
	 * editor may replace (Place address derived from the country code).
	 * Guarded: without SchemaExtra.php the markup is as before.
	 *
	 * @param PublicationGraph $graph      Guarded Publication Graph.
	 * @param GraphNode        $node       Entity node.
	 * @param SchemaNode       $schemaNode Mapped node.
	 *
	 * @return void
	 */
	private function applyExtra(PublicationGraph $graph, GraphNode $node, SchemaNode $schemaNode): void
	{
		if (! class_exists(SchemaExtra::class)) {
			return;
		}
		$stored = $node->properties[SchemaExtra::META_KEY] ?? null;
		if (! is_array($stored) || [] === $stored || ! $this->isMainTopic($graph, $node->node_id)) {
			return;
		}
		foreach (SchemaExtra::filter($stored, $schemaNode->type) as $key => $value) {
			if (! array_key_exists($key, $schemaNode->properties) || SchemaExtra::overrides($key)) {
				$schemaNode->properties[$key] = $value;
			}
		}
	}

	/**
	 * Map a single entity node to its Schema DTO node (own fields only).
	 *
	 * @param PublicationGraph $graph Guarded Publication Graph.
	 * @param GraphNode        $node  Entity node.
	 *
	 * @return SchemaNode|null Null for reserved/unmapped types.
	 */
	private function mapEntityNode(PublicationGraph $graph, GraphNode $node): ?SchemaNode
	{
		$uri  = SchemaUriBuilder::fromGraph($graph);
		$id   = $uri->entityIdFromNodeId($node->node_id);
		$id   = $id !== '' ? $id : null;
		$name = $node->name !== '' ? $node->name : null;

		/*
		 * alpha27 (variant Г, step 3): the main topic of the publication
		 * (about / mainEntity) gets every property; any other entity
		 * (mentions) only what identifies it — @type, @id, name, url,
		 * sameAs, additionalType, name parts. Description, geo, address,
		 * logo, jobTitle, affiliation and containedInPlace come from the
		 * Site Dictionary, not from the page (Technical standard §4.1).
		 */
		$full = $this->isMainTopic($graph, $node->node_id);

		switch ($node->type) {
			case NodeType::PERSON:
				$person = new SchemaPerson($id, $name);
				$this->applyCommon($node, $person, $uri, $full);
				foreach ([
					'given_name'      => 'givenName',
					'family_name'     => 'familyName',
					'patronymic_name' => 'additionalName',
				] as $source => $target) {
					$value = (string) ($node->properties[$source] ?? '');
					if ($value !== '') {
						$person->properties[$target] = $value;
					}
				}

				if (! $full) {
					return $person;
				}

				// M10.7.1 §3.5.1: jobTitle from entity metadata (job_title).
				$jobTitle = trim((string) ($node->properties['job_title'] ?? ''));
				if ($jobTitle !== '') {
					$person->properties['jobTitle'] = $jobTitle;
				}

				// M10.7.1 §3.5.2: affiliation is graph-driven (worksFor edges).
				$affiliation = $this->affiliationReferences($graph, $node, $uri);
				if ($affiliation !== []) {
					$person->properties['affiliation'] = 1 === count($affiliation)
						? $affiliation[0]
						: $affiliation;
				}
				return $person;

			case NodeType::ORGANIZATION:
				$organization = new SchemaOrganization($id, $name);
				$this->applyCommon($node, $organization, $uri, $full);
				$logo = (string) ($node->properties['logo_url'] ?? '');
				if ($full && $logo !== '' && $uri->isValidExternalUrl($logo)) {
					$organization->properties['logo'] = new SchemaImageObject($logo);
				}

				// M10.7.1 §3.6.1: additionalType from entity metadata (org_kind).
				$orgKind = trim((string) ($node->properties['org_kind'] ?? ''));
				if ($orgKind !== '') {
					$organization->properties['additionalType'] = $orgKind;
				}
				return $organization;

			case NodeType::PLACE:
				// alpha28: a place of kind country is a Schema.org Country (a Place subtype).
				$place = new SchemaPlace(
					$id,
					$name,
					[],
					'country' === (string) ($node->properties['place_kind'] ?? '') ? SchemaPlace::COUNTRY : 'Place'
				);
				$this->applyCommon($node, $place, $uri, $full);

				if (! $full) {
					return $place;
				}

				$latitude  = $node->properties['latitude'] ?? null;
				$longitude = $node->properties['longitude'] ?? null;
				if (is_numeric($latitude) && is_numeric($longitude)) {
					$place->properties['geo'] = new SchemaGeoCoordinates(
						(float) $latitude,
						(float) $longitude
					);
				}

				$isoAlpha2 = (string) ($node->properties['iso_alpha2'] ?? '');
				$placeKind = (string) ($node->properties['place_kind'] ?? '');
				if ($isoAlpha2 !== '' && $placeKind !== 'country') {
					$place->properties['address'] = new SchemaPostalAddress($isoAlpha2);
				}

				$containedIn = $this->containedInTarget($graph, $node);
				if (null !== $containedIn) {
					$reference = $uri->entityIdFromNodeId($containedIn);
					if ($reference !== '') {
						$place->properties['containedInPlace'] = new SchemaReference($reference);
					}
				}
				return $place;

			case NodeType::THING:
				// alpha28 (§5.4.1): objects and models; @type from the Site Dictionary.
				if (! class_exists(SchemaThing::class)) {
					return null;
				}
				$thing = new SchemaThing($id, $name, [], (string) ($node->properties['thing_type'] ?? 'Thing'));
				$this->applyCommon($node, $thing, $uri, $full);

				// Kind of object: Wikidata class (identifying — kept for mentions too).
				$kind = trim((string) ($node->properties['thing_kind'] ?? ''));
				if ($kind !== '' && $uri->isValidExternalUrl($kind)) {
					$thing->properties['additionalType'] = $kind;
				}
				return $thing;

			case 'DefinedTerm': // NodeType::DEFINED_TERM (alpha28, §5.4.2); literal: safe with an older NodeType.php
				if (! class_exists(SchemaDefinedTerm::class)) {
					return null;
				}
				$term = new SchemaDefinedTerm($id, $name);
				$this->applyCommon($node, $term, $uri, $full);
				return $term;

			case NodeType::EVENT:
				Logger::debug(
					'Schema mapping skipped: Event reserved until EventDetector',
					[
						'context' => 'schema_engine',
						'node_id' => $node->node_id,
					]
				);
				return null;

			default:
				Logger::warning(
					'Schema mapping skipped: unmapped entity type',
					[
						'context' => 'schema_engine',
						'node_id' => $node->node_id,
						'type'    => $node->type,
					]
				);
				return null;
		}
	}

	/**
	 * Apply properties shared by all entity types (§5.2–§5.4):
	 * url, description (main topic only, alpha27) + sameAs (validated,
	 * deduped, omitted when empty).
	 *
	 * @param GraphNode        $node       Entity node.
	 * @param SchemaNode       $schemaNode Target Schema node.
	 * @param SchemaUriBuilder $uri        URI builder.
	 * @param bool             $full       Main topic of the publication (about / mainEntity).
	 *
	 * @return void
	 */
	private function applyCommon(GraphNode $node, SchemaNode $schemaNode, SchemaUriBuilder $uri, bool $full = true): void
	{
		// alpha27 (variant Г): the page of this site about the entity.
		$pageUrl = trim((string) ($node->properties['page_url'] ?? ''));
		if ($pageUrl !== '' && $uri->isValidExternalUrl($pageUrl)) {
			$schemaNode->properties['url'] = $pageUrl;
		}

		$description = (string) ($node->properties['description'] ?? '');
		if ($full && $description !== '') {
			$schemaNode->properties['description'] = $description;
		}

		$sameAs = $this->mapSameAs($node, $uri);
		if ($sameAs !== []) {
			$schemaNode->properties['sameAs'] = $sameAs;
		}
	}

	/**
	 * Validate and dedup sameAs per §4.4; original URLs kept for output.
	 *
	 * @param GraphNode        $node Entity node.
	 * @param SchemaUriBuilder $uri  URI builder.
	 *
	 * @return array<int, string>
	 */
	private function mapSameAs(GraphNode $node, SchemaUriBuilder $uri): array
	{
		$raw = $node->properties['same_as'] ?? [];
		if (! is_array($raw)) {
			return [];
		}
		$output = [];
		$seen   = [];
		foreach ($raw as $url) {
			if (! is_string($url) || $url === '') {
				continue;
			}
			if (! $uri->isValidExternalUrl($url)) {
				continue;
			}
			$key = $uri->externalUrlKey($url);
			if ($key === '' || isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$output[]   = $url;
		}
		return $output;
	}

	/**
	 * Resolve the containedInPlace target for a Place node:
	 * 1) explicit editorial property `contained_in` (node_id), §5.4;
	 * 2) first LOCATED_IN edge whose target is a Place node (§5.0).
	 *
	 * @param PublicationGraph $graph Graph.
	 * @param GraphNode        $node  Place node.
	 *
	 * @return string|null Target node_id.
	 */
	private function containedInTarget(PublicationGraph $graph, GraphNode $node): ?string
	{
		$property = (string) ($node->properties['contained_in'] ?? '');
		if ($property !== '' && $this->isPlaceNode($graph, $property)) {
			return $property;
		}
		foreach ($graph->edges as $edge) {
			if ($edge->source_id === $node->node_id
				&& $edge->type === EdgeType::LOCATED_IN
				&& $this->isPlaceNode($graph, $edge->target_id)
			) {
				return $edge->target_id;
			}
		}
		return null;
	}

	/**
	 * Affiliation references for a Person node (RICH-ARTICLE-DESIGN §3.5.2).
	 *
	 * Graph-driven only: one reference per WORKS_FOR edge whose target
	 * is an Organization node of the same (guarded) graph, so every
	 * reference resolves inside the document (AEG-SCHEMA-004).
	 * No edge → empty list → affiliation omitted; nothing is invented.
	 *
	 * @param PublicationGraph $graph Graph.
	 * @param GraphNode        $node  Person node.
	 * @param SchemaUriBuilder $uri   URI builder.
	 *
	 * @return array<int, SchemaReference>
	 */
	private function affiliationReferences(PublicationGraph $graph, GraphNode $node, SchemaUriBuilder $uri): array
	{
		$references = [];
		$seen       = [];
		foreach ($graph->edges as $edge) {
			if ($edge->source_id !== $node->node_id
				|| $edge->type !== EdgeType::WORKS_FOR
				|| isset($seen[$edge->target_id])
				|| ! $this->isNodeOfType($graph, $edge->target_id, NodeType::ORGANIZATION)
			) {
				continue;
			}
			$reference = $uri->entityIdFromNodeId($edge->target_id);
			if ($reference === '') {
				continue;
			}
			$seen[$edge->target_id] = true;
			$references[]           = new SchemaReference($reference);
		}
		return $references;
	}

	/**
	 * Whether a node_id exists in the graph and is a Place.
	 *
	 * @param PublicationGraph $graph  Graph.
	 * @param string           $nodeId Node id.
	 *
	 * @return bool
	 */
	private function isPlaceNode(PublicationGraph $graph, string $nodeId): bool
	{
		return $this->isNodeOfType($graph, $nodeId, NodeType::PLACE);
	}

	/**
	 * Whether a node_id exists in the graph and has the given type.
	 *
	 * @param PublicationGraph $graph  Graph.
	 * @param string           $nodeId Node id.
	 * @param string           $type   NodeType value.
	 *
	 * @return bool
	 */
	private function isNodeOfType(PublicationGraph $graph, string $nodeId, string $type): bool
	{
		foreach ($graph->nodes as $node) {
			if ($node->node_id === $nodeId) {
				return $node->type === $type;
			}
		}
		return false;
	}

	/**
	 * Whether an entity node is a main topic of the publication: target of
	 * an ABOUT or MAIN_ENTITY edge from the publication node (alpha27,
	 * variant Г step 3). Mentioned entities get identifying data only.
	 *
	 * @param PublicationGraph $graph  Graph.
	 * @param string           $nodeId Entity node id.
	 *
	 * @return bool
	 */
	private function isMainTopic(PublicationGraph $graph, string $nodeId): bool
	{
		$articleId = 'post:' . $graph->post_id;
		foreach ($graph->edges as $edge) {
			if ($edge->source_id === $articleId
				&& $edge->target_id === $nodeId
				&& ($edge->type === EdgeType::ABOUT || $edge->type === EdgeType::MAIN_ENTITY)
			) {
				return true;
			}
		}
		return false;
	}
} 