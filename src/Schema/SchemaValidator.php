<?php
/**
 * Schema Validator (SCHEMA-ENGINE-DESIGN §6, §6.1–§6.3, M8.6).
 *
 * Validates a finished SchemaDocument (post-Mapper) before output.
 * Implements document-observable rules:
 *   001 non-empty document + @context constant;
 *   002 at least one node with @type;
 *   003 unique @id;
 *   004 no dangling references (full reference-property traversal,
 *       including breadcrumb.itemListElement.item);
 *   005 sameAs values pass the §4.4 URL policy;
 *   007 mainEntity target exists in nodes;
 *   008 Article blocking fields (@type, @id, headline, datePublished,
 *       url, author, publisher);
 *   009 Article recommended fields (dateModified, inLanguage,
 *       isPartOf) — WARNING;
 *   010 about/mentions without duplicate @id — WARNING;
 *   011 empty about while entity nodes exist — NOTICE;
 *   013 boundary: unpublishable entity node reached the document
 *       (guard bypass / mapper bug) — ERROR, requires the guarded
 *       source graph as auxiliary input (SchemaNode carries no
 *       lifecycle status).
 *
 * Rule ownership notes: AEG-SCHEMA-006 is owned by MapperContractGuard
 * (§4.5); AEG-SCHEMA-012 is owned by RelationMapper (MAIN_ENTITY
 * conflict is edge-level and invisible in the document). The Validator
 * does not re-implement them.
 *
 * M9.2 severity ownership: per-rule severity is resolved from the
 * machine-readable Rule Registry (RuleRegistry::severityOrFail);
 * this class owns only the Conditions. SchemaValidationResult keeps
 * the ERROR|WARNING|NOTICE vocabulary for result shaping and logging
 * (AEG-ENGINE-SPECIFICATION §2.3). A registry desync fails closed:
 * severityOrFail returns ERROR and logs a WARNING (context
 * rule_engine).
 *
 * Logging (§6.3): every issue is logged via Logger with context
 * `schema_engine`; NOTICE maps to Logger::debug (gated by AEG_DEBUG,
 * §6.2). The Validator never outputs JSON-LD and never mutates the
 * document: the output decision belongs to the Adapter (M8.7).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

use AEG\Graph\PublicationGraph;
use AEG\Support\Logger;
use AEG\Validator\RuleRegistry;

final class SchemaValidator
{
	/**
	 * Reference properties traversed by AEG-SCHEMA-004 (§6.1).
	 */
	private const REFERENCE_PROPERTIES = [
		'author',
		'publisher',
		'isPartOf',
		'about',
		'mentions',
		'mainEntity',
		'location',
		'organizer',
		'performer',
		'containedInPlace',
	];

	/**
	 * Schema.org types treated as entity nodes for 011/013.
	 */
	private const ENTITY_TYPES = [ 'Person', 'Organization', 'Place', 'Country', 'Event', 'Thing', 'Vehicle', 'VisualArtwork', 'Book', 'CreativeWork', 'DefinedTerm' ];

	/**
	 * Blocking fields of Article (AEG-SCHEMA-008, §5.1).
	 */
	private const ARTICLE_BLOCKING = [ 'headline', 'datePublished', 'url', 'author', 'publisher' ];

	/**
	 * Recommended fields of Article (AEG-SCHEMA-009, §5.1).
	 */
	private const ARTICLE_RECOMMENDED = [ 'dateModified', 'inLanguage', 'isPartOf' ];

	/**
	 * Validate a SchemaDocument.
	 *
	 * @param SchemaDocument        $document    Document to validate.
	 * @param PublicationGraph|null $sourceGraph Guarded source graph;
	 *                                           required only for the
	 *                                           AEG-SCHEMA-013 boundary
	 *                                           check (skipped when null).
	 *
	 * @return SchemaValidationResult
	 */
	public function validate(SchemaDocument $document, ?PublicationGraph $sourceGraph = null): SchemaValidationResult
	{
		$result = new SchemaValidationResult();
		$nodes  = $document->graph;

		// AEG-SCHEMA-001: non-empty document; @context from constant.
		if ($nodes === [] || SchemaDocument::CONTEXT !== 'https://schema.org') {
			$result->add(
				'AEG-SCHEMA-001',
				RuleRegistry::severityOrFail('AEG-SCHEMA-001'),
				__('SchemaDocument is empty or @context mismatch', 'aeg-ai-entity-graph')
			);
		}

		// AEG-SCHEMA-002: at least one node with @type.
		$hasType = false;
		foreach ($nodes as $node) {
			if ($node->type !== '') {
				$hasType = true;
				break;
			}
		}
		if (! $hasType) {
			$result->add(
				'AEG-SCHEMA-002',
				RuleRegistry::severityOrFail('AEG-SCHEMA-002'),
				__('No SchemaNode with @type found', 'aeg-ai-entity-graph')
			);
		}

		// AEG-SCHEMA-003: unique @id within the document.
		$ids = [];
		foreach ($nodes as $node) {
			if (null === $node->id || '' === $node->id) {
				continue;
			}
			if (isset($ids[$node->id])) {
				$result->add(
					'AEG-SCHEMA-003',
					RuleRegistry::severityOrFail('AEG-SCHEMA-003'),
					sprintf(/* translators: %s: node @id. */ __('Duplicate @id: %s', 'aeg-ai-entity-graph'), $node->id),
					[ 'id' => $node->id ]
				);
			} else {
				$ids[$node->id] = true;
			}
		}

		$uri = SchemaUriBuilder::forPolicyChecks();

		// 004 / 005 / 007 / 010: per-node traversal.
		foreach ($nodes as $node) {
			foreach (self::REFERENCE_PROPERTIES as $property) {
				if (! isset($node->properties[$property])) {
					continue;
				}
				$refs = $this->extractRefs($node->properties[$property]);
				foreach ($refs as $refId) {
					if (! isset($ids[$refId])) {
						$result->add(
							'AEG-SCHEMA-004',
							RuleRegistry::severityOrFail('AEG-SCHEMA-004'),
							sprintf(/* translators: first %s: property name, second %s: referenced @id. */ __('Dangling reference: %1$s → %2$s', 'aeg-ai-entity-graph'), $property, $refId),
							[ 'property' => $property, 'id' => $refId ]
						);
						if ('mainEntity' === $property) {
							$result->add(
								'AEG-SCHEMA-007',
								RuleRegistry::severityOrFail('AEG-SCHEMA-007'),
								sprintf(/* translators: %s: referenced @id. */ __('mainEntity target missing in nodes: %s', 'aeg-ai-entity-graph'), $refId),
								[ 'id' => $refId ]
							);
						}
					}
				}
				if (in_array($property, [ 'about', 'mentions' ], true)) {
					$seen = [];
					foreach ($refs as $refId) {
						if (isset($seen[$refId])) {
							$result->add(
								'AEG-SCHEMA-010',
								RuleRegistry::severityOrFail('AEG-SCHEMA-010'),
								sprintf(/* translators: first %s: property name, second %s: @id. */ __('Duplicate @id in %1$s: %2$s', 'aeg-ai-entity-graph'), $property, $refId),
								[ 'property' => $property, 'id' => $refId ]
							);
						}
						$seen[$refId] = true;
					}
				}
			}

			// 004: breadcrumb itemListElement item references.
			$items = $node->properties['itemListElement'] ?? null;
			if (is_array($items)) {
				foreach ($items as $item) {
					if ($item instanceof SchemaListItem
						&& $item->item instanceof SchemaReference
						&& ! isset($ids[$item->item->id])
					) {
						$result->add(
							'AEG-SCHEMA-004',
							RuleRegistry::severityOrFail('AEG-SCHEMA-004'),
							sprintf(/* translators: %s: referenced @id. */ __('Dangling reference: breadcrumb.itemListElement.item → %s', 'aeg-ai-entity-graph'), $item->item->id),
							[ 'id' => $item->item->id ]
						);
					}
				}
			}

			// 005: sameAs URL policy (§4.4).
			$sameAs = $node->properties['sameAs'] ?? null;
			if (is_array($sameAs)) {
				foreach ($sameAs as $url) {
					if (! is_string($url) || $url === '' || ! $uri->isValidExternalUrl($url)) {
						$result->add(
							'AEG-SCHEMA-005',
							RuleRegistry::severityOrFail('AEG-SCHEMA-005'),
							sprintf(/* translators: %s: URL or value type. */ __('Invalid sameAs URL: %s', 'aeg-ai-entity-graph'), is_string($url) ? $url : gettype($url)),
							[ 'node_id' => (string) $node->id ]
						);
					}
				}
			}
		}

		// 008 / 009: blocking and recommended fields of the main node.
		// The main node is the ArticleMapper's SchemaArticle whatever its
		// @type: Article, NewsArticle, or a page type (WebPage, AboutPage,
		// ContactPage, CollectionPage — RICH-ARTICLE-DESIGN §3.3.4). A
		// check on the literal type 'Article' rejected NewsArticle and
		// page-typed documents as "Article node missing" (an ERROR that
		// suppresses the whole JSON-LD output).
		$articles = [];
		foreach ($nodes as $node) {
			if ($node instanceof SchemaArticle) {
				$articles[] = $node;
			}
		}
		if ($articles === []) {
			$result->add(
				'AEG-SCHEMA-008',
				RuleRegistry::severityOrFail('AEG-SCHEMA-008'),
				__('Article node missing in document', 'aeg-ai-entity-graph')
			);
		}
		foreach ($articles as $article) {
			$missing = [];
			if (null === $article->id || '' === $article->id) {
				$missing[] = '@id';
			}
			foreach (self::ARTICLE_BLOCKING as $field) {
				if (! isset($article->properties[$field])) {
					$missing[] = $field;
				}
			}
			if ($missing !== []) {
				$result->add(
					'AEG-SCHEMA-008',
					RuleRegistry::severityOrFail('AEG-SCHEMA-008'),
					sprintf(/* translators: %s: list of missing fields. */ __('Article missing blocking fields: %s', 'aeg-ai-entity-graph'), implode(', ', $missing)),
					[ 'missing' => $missing ]
				);
			}
			$recMissing = [];
			foreach (self::ARTICLE_RECOMMENDED as $field) {
				if (! isset($article->properties[$field])) {
					$recMissing[] = $field;
				}
			}
			if ($recMissing !== []) {
				$result->add(
					'AEG-SCHEMA-009',
					RuleRegistry::severityOrFail('AEG-SCHEMA-009'),
					sprintf(/* translators: %s: list of missing fields. */ __('Article missing recommended fields: %s', 'aeg-ai-entity-graph'), implode(', ', $recMissing)),
					[ 'missing' => $recMissing ]
				);
			}
		}

		// 011: empty about while entity nodes exist (NOTICE).
		$hasEntityNodes = false;
		$aboutEmpty     = true;
		foreach ($nodes as $node) {
			if (in_array($node->type, self::ENTITY_TYPES, true)
				&& null !== $node->id
				&& SchemaUriBuilder::isEntityId($node->id)
			) {
				$hasEntityNodes = true;
			}
			if (isset($node->properties['about']) && $this->extractRefs($node->properties['about']) !== []) {
				$aboutEmpty = false;
			}
		}
		if ($hasEntityNodes && $aboutEmpty) {
			$result->add(
				'AEG-SCHEMA-011',
				RuleRegistry::severityOrFail('AEG-SCHEMA-011'),
				__('about is empty while entity nodes exist (default mentions)', 'aeg-ai-entity-graph')
			);
		}

		// 013: boundary check against the guarded source graph.
		if (null !== $sourceGraph) {
			$graphUri    = SchemaUriBuilder::fromGraph($sourceGraph);
			$entityState = [];
			foreach ($sourceGraph->nodes as $graphNode) {
				if ($graphNode->isEntity()) {
					$entityState[$graphUri->entityIdFromNodeId($graphNode->node_id)] = $graphNode->status;
				}
			}
			foreach ($nodes as $node) {
				if (in_array($node->type, self::ENTITY_TYPES, true)
					&& null !== $node->id
					&& SchemaUriBuilder::isEntityId($node->id)
				) {
					$status = $entityState[$node->id] ?? null;
					if (null === $status || ! in_array($status, [ 'verified', 'detected' ], true)) {
						$result->add(
							'AEG-SCHEMA-013',
							RuleRegistry::severityOrFail('AEG-SCHEMA-013'),
							sprintf(/* translators: %s: node @id. */ __('Unpublishable entity node in SchemaDocument: %s', 'aeg-ai-entity-graph'), $node->id),
							[ 'id' => $node->id, 'status' => (string) $status ]
						);
					}
				}
			}
		}

		// Logging (§6.3).
		foreach ($result->issues() as $issue) {
			$context = array_merge(
				[
					'context' => 'schema_engine',
					'rule_id' => $issue['rule_id'],
					'message' => $issue['message'],
				],
				$issue['context']
			);
			if (null !== $sourceGraph) {
				$context['post_id'] = $sourceGraph->post_id;
			}
			switch ($issue['severity']) {
				case SchemaValidationResult::SEVERITY_ERROR:
					Logger::error('Schema validation failed', $context);
					break;
				case SchemaValidationResult::SEVERITY_WARNING:
					Logger::warning('Schema validation warning', $context);
					break;
				default:
					Logger::debug('Schema validation notice', $context);
					break;
			}
		}

		return $result;
	}

	/**
	 * Extract reference ids from a property value (single reference
	 * or list of references).
	 *
	 * @param mixed $value Property value.
	 *
	 * @return string[]
	 */
	private function extractRefs($value): array
	{
		if ($value instanceof SchemaReference) {
			return [ $value->id ];
		}
		$refs = [];
		if (is_array($value)) {
			foreach ($value as $item) {
				if ($item instanceof SchemaReference) {
					$refs[] = $item->id;
				}
			}
		}
		return $refs;
	}
} 