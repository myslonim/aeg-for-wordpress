<?php
/**
 * FAQ Mapper (SCHEMA-ENGINE-DESIGN §3.3, v1.2 §5.3 / R4 milestone).
 *
 * Aggregates QUESTION-typed GraphNodes of a guarded PublicationGraph into
 * zero-or-one SchemaFAQPage node per post. Complements EntityMapper (which
 * handles ENTITY-category nodes individually) by introducing an AGGREGATE
 * mapping strategy required by Schema.org FAQPage.mainEntity[] shape.
 *
 * Why a separate mapper and not a case in EntityMapper.mapEntity():
 *   - EntityMapper returns ?SchemaNode PER NODE (atomic 1:1 transformation);
 *     FAQPage requires N:1 aggregation (multiple Question nodes collapse into
 *     one container with mainEntity list). Mixing aggregation into atomic
 *     switch-case violates SRP (§4.5 "one class = one task") and would force
 *     EntityMapper to traverse the full node set twice.
 *   - Following the established composer pattern (ArticleMapper/EntityMapper/
 *     RelationMapper/SiteMapper each own one mapping concern), FaqMapper owns
 *     exactly one: graph→FAQPage aggregation.
 *
 * Design decisions locked in spec review (R4):
 *   1. Node category placement: NodeType::QUESTION lives under NodeCategory::CONTENT
 *      (NOT ENTITY). Consequence: MapperContractGuard.guard() short-circuits on
 *      non-entity nodes (it filters only $node->isEntity()), so auto-detected
 *      questions bypass lifecycle-status gating without needing artificial
 *      status='detected' definitions. This is intentional per SSOT integrity:
 *      question text originates from editorial content, not AI inference.
 *   2. AcceptedAnswer representation: INLINE nested object literal stored in
 *      $questionNode->properties['accepted_answer_text'], serialized as
 *      {"@type":"Answer","text":"..."} inside each mainEntity[i]. NOT modeled
 *      as separate Answer GraphNodes + HAS_ANSWER edges. Rationale: avoids
 *      expanding TWO controlled dictionaries simultaneously (NodeType.ANSWER
 *      + EdgeType.HAS_ANSWER), both gated by GRAPH-BUILDER-DESIGN.md updates;
 *      keeps governance surface area minimal per §7 YAGNI. Cross-article
 *      answer deduplication deferred to v2.0/v3.0 Knowledge Platform scope.
 *      NOTE: this deviates from CHANGELOG alpha17 backlog card wording which
 *      mentioned "Question->Answer edges"; deviation is deliberate and documented
 *      here for roadmap alignment in next release notes.
 *   3. Grouping granularity: ALL Question nodes belonging to the SAME post_id
 *      collapse into ONE FAQPage container. Multi-section FAQ support within
 *      a single article is out of scope for v1.2 deterministic parser.
 *   4. Determinism: iteration order follows $graph->nodes insertion order
 *      (preserved by GraphBuilder per §2.6 determinism contract). No sorting,
 *      no randomization, no hash-based reordering.
 *
 * Invariant guarantees enforced here (see R4 spec section 2):
 *   - SCHEMA-003 (unique @id): FAQPage wrapper receives stable synthetic id via
 *     SchemaUriBuilder.entityIdFromNodeId('faq:<post_id>'). Individual Question
 *     entries are emitted as ANONYMOUS inline fragments WITHOUT their own @id —
 *     this is valid per Schema.org FAQPage specification (mainEntity[] items may
 *     omit @id when they are nested literals rather than globally-addressable
 *     resources). Omitting @id also sidesteps potential entityIdFromNodeId()
 *     uniqueness collisions for non-entity types. If future requirements demand
 *     addressable Question nodes, revisit alongside cross-article deduplication
 *     (v2.0+ scope).
 *   - SCHEMA-004 (no dangling refs): satisfied automatically by INLINE approach
 *     (no cross-node references emitted; acceptedAnswer is a nested literal).
 *   - SCHEMA-007 (mainEntity present): guaranteed by returning empty array
 *     when zero valid Question nodes found; composer skips adding FAQPage node
 *     entirely rather than emitting malformed structure with empty mainEntity.
 *   - SCHEMA-006/013 (publishable through guard): automatic since QUESTION ∈
 *     CONTENT category bypasses MapperContractGuard lifecycle filtering.
 *
 * Prerequisites for activation (deployment ordering):
 *   1. GRAPH-BUILDER-DESIGN.md updated to register 'Question' under CONTENT
 *      category (governance gate; skipping this triggers AEG-GRAPH-006 ERROR
 *      cascade and drops ai_ready site-wide).
 *   2. NodeType.php extended with const QUESTION = 'Question' and added to
 *      BY_CATEGORY[NodeCategory::CONTENT] array.
 *   3. FaqDetector implemented in src/Entity/Detectors/ and wired into entity
 *      detection pipeline producing GraphNodes with type='Question' and
 *      properties['accepted_answer_text'].
 *   4. SchemaDocumentComposer modified to accept optional FaqMapper dependency
 *      (nullable constructor param + conditional call in compose()).
 *   5. SchemaFAQPage verified to accept ?string @id (null-safe serialization).
 *   6. SchemaFAQPage->properties type-compatible with mixed JSON-LD fragment
 *      arrays (not restricted to SchemaNode-only values).
 *   7. SchemaRenderer confirmed to serialize nested associative arrays inside
 *      properties passthrough without requiring instanceof checks.
 *   8. MapperContractGuard.contract() verified to filter ONLY $node->isEntity()
 *      nodes (non-entity categories like CONTENT pass through unfiltered).
 *   9. GraphBuilder insertion-order preservation verified for $graph->nodes.
 *  10. PublicationGraph->post_id / GraphNode->type|name|node_id|properties
 *      accessed as public snake_case properties (verify against actual DTOs).
 *
 * Until steps 1–10 land, this class exists but is NEVER INSTANTIATED OR INVOKED
 * AT RUNTIME. Creating it ahead of time enables isolated unit testing against
 * mock PublicationGraph fixtures without touching production code paths.
 *
 * DO NOT ADD TO legacy-autoload.php UNTIL PREREQUISITES 1–10 ARE COMPLETE:
 *   - wiring the mapper alone (without NodeType::QUESTION) triggers
 *     AEG-GRAPH-006 HARD ERROR cascade on every post with FAQ section;
 *   - wiring it without SchemaFAQPage (prereq 5/6) causes PHP fatal
 *     on instantiation (undefined class or incompatible signature);
 *   - wiring it while MapperContractGuard behaves differently than assumed
 *     (prereq 8) silently drops FAQPage nodes → TECH-007 stays WARNING forever.
 * Dormant file = safe. Wired file = requires FULL prerequisite chain closure.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha18 (file created; activation deferred to v1.2 §5.3)
 */
declare(strict_types=1);

namespace AEG\Schema;

use AEG\Graph\GraphNode;
use AEG\Graph\PublicationGraph;
use AEG\Support\Logger;

final class FaqMapper
{
    /**
     * Synthetic node_id prefix for the FAQPage container itself.
     *
     * Format: 'faq:<post_id>'. Chosen over UUID/hash schemes because:
     *   - stable across regenerations (same post always yields same @id);
     *   - human-debuggable in validator reports and Rich Results Test output;
     *   - collision-free with entity node_ids which use 'entity:<uuid>' or
     *     similar patterns defined in SchemaUriBuilder.
     */
    private const FAQ_PAGE_ID_PREFIX = 'faq:';

    /**
     * Map all Question nodes of a guarded graph into FAQPage schema nodes.
     *
     * Returns zero-or-one-element array (typically one FAQPage per post when
     * questions exist; empty array when none detected). Caller (composer)
     * appends results to $nodes list alongside other mapped entities.
     *
     * Algorithm:
     *   1. Scan $graph->nodes collecting those with type === 'Question'.
     *   2. For each collected node, extract name + accepted_answer_text.
     *   3. Skip incomplete pairs defensively (shouldn't occur if upstream
     *      FaqDetector validates, but defence-in-depth mirrors EntityMapper's
     *      handling of unmapped types).
     *   4. If no valid questions remain, return [] immediately (AC6: graceful
     *      absence handling — posts without FAQ sections produce NOT_APPLICABLE
     *      downstream in TECH-007 validator, unchanged from rev 2 behavior).
     *   5. Otherwise build ONE SchemaFAQPage node wrapping all valid questions
     *      as mainEntity entries with inline acceptedAnswer objects.
     *
     * @param PublicationGraph $graph Guarded Publication Graph (already passed
     *                                through MapperContractGuard upstream).
     *
     * @return array<int, SchemaNode> Zero-or-one FAQPage nodes. Empty array
     *                                signals "nothing to map"; caller must
     *                                skip appending rather than emit malformed
     *                                FAQPage with empty mainEntity (SCHEMA-007).
     */
    public function mapAllFaqs(PublicationGraph $graph): array
    {
        $questions = [];

        foreach ($graph->nodes as $node) {
            // TODO(E2b): replace string literal with NodeType::QUESTION constant
            // once governed dictionary extension lands (GRAPH-BUILDER-DESIGN.md
            // update + NodeType.php diff). Functional equivalence holds either
            // way today; switching prevents silent breakage if constant renamed.
            if ('Question' !== $node->type) {
                continue;
            }

            $mapped = $this->mapOneQuestion($node, $graph->post_id);
            if ([] !== $mapped) {
                $questions[] = $mapped;
            }
        }

        if ([] === $questions) {
            Logger::debug(
                'FAQ mapping skipped: no valid Question nodes in graph',
                [
                    'context' => 'schema_engine',
                    'post_id' => $graph->post_id,
                    'related_rule' => 'AEG-TECH-007',
                ]
            );
            return [];
        }

        $uri       = SchemaUriBuilder::fromGraph($graph);
        $faqPageId = $uri->entityIdFromNodeId(self::FAQ_PAGE_ID_PREFIX . $graph->post_id);
        $faqPageId = '' !== $faqPageId ? $faqPageId : null;

        $faqPage = new SchemaFAQPage($faqPageId);
        $faqPage->properties['mainEntity'] = $questions;

        Logger::debug(
            sprintf('FAQ mapping produced %d question(s) in FAQPage', count($questions)),
            [
                'context' => 'schema_engine',
                'post_id' => $graph->post_id,
                'related_rule' => 'AEG-TECH-007',
            ]
        );

        return [$faqPage];
    }

    /**
     * Transform a single Question GraphNode into its mainEntity entry shape.
     *
     * Output conforms to Schema.org FAQPage.specification:
     *   {
     *     "@type": "Question",
     *     "name": "<question-text>",
     *     "acceptedAnswer": {
     *       "@type": "Answer",
     *       "text": "<answer-plain-text>"
     *     }
     *   }
     *
     * Both name and answer text are REQUIRED non-empty after trimming. Missing
     * either field causes silent omission of that pair (defence-in-depth against
     * partial detector failures) with a WARNING log carrying sufficient context
     * for debugging without leaking sensitive content into logs.
     *
     * IMPORTANT: returned fragment intentionally OMITS @id. Per Schema.org FAQPage
     * spec, mainEntity[] items may be anonymous nested literals when they are not
     * globally-addressable resources. Adding @id here would require verifying
     * SchemaUriBuilder.entityIdFromNodeId() produces unique ids for non-entity
     * node types (risk of SCHEMA-003 false positives/negatives depending on impl).
     * Current design defers addressability to v2.0+ cross-article deduplication
     * scope where global Question addressing becomes meaningful.
     *
     * @param GraphNode $node    Question node from graph (type='Question').
     * @param int       $postId  Parent post ID for diagnostic logging context.
     *
     * @return array<string, mixed> Associative array matching JSON-LD fragment
     *                              shape, OR empty array signaling omission.
     */
    private function mapOneQuestion(GraphNode $node, int $postId): array
    {
        $name       = trim((string) ($node->name ?? ''));
        $answerText = trim((string) ($node->properties['accepted_answer_text'] ?? ''));

        if ('' === $name || '' === $answerText) {
            Logger::warning(
                'FAQ mapping skipped: incomplete Question node (missing name or answer)',
                [
                    'context'    => 'schema_engine',
                    'node_id'    => $node->node_id,
                    'post_id'    => $postId,
                    'has_name'   => '' !== $name,
                    'has_answer' => '' !== $answerText,
                    'related_rule' => 'AEG-TECH-007',
                ]
            );
            return [];
        }

        return [
            '@type'          => 'Question',
            'name'           => $name,
            'acceptedAnswer' => [
                '@type' => 'Answer',
                'text'  => $answerText,
            ],
        ];
    }
}