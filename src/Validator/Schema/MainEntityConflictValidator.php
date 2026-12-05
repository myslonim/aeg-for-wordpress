<?php
/**
 * AEG-SCHEMA-012 Main Entity Conflict validator.
 *
 * Checks that there is no more than one Article/NewsArticle node in the
 * rendered JSON-LD. The Golden Rule (Schema.org Instruction v2.3.6 §0)
 * forbids inserting a second Article/NewsArticle node via manual Entity
 * Graph, because the theme already generates the primary article node.
 *
 * Requirement: Schema.org Instruction v2.3.6 §0 (Golden Rule) —
 * "MUST NOT: insert a full alternative JSON-LD article graph into the
 * post. Creating a second Article/NewsArticle leads to duplication of
 * the main article node and may cause data desynchronization."
 *
 * Context-aware: Returns NOT_APPLICABLE if no Article/NewsArticle nodes
 * are found (e.g., on product or category pages).
 *
 * Severity: WARNING (architectural violation, not a critical error).
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha19
 */
declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class MainEntityConflictValidator implements ValidatorInterface
{
    /**
     * @return string
     */
    public function getRuleId(): string
    {
        return 'AEG-SCHEMA-012';
    }

    /**
     * @param array<string, mixed> $asset Information asset (html, content, json-ld).
     *
     * @return array{result: string, target: string, evidence: string}
     */
    public function validate(array $asset): array
    {
        $html = (string) ($asset['html'] ?? '');

        if ($html === '') {
            return [
                'result'   => 'NOT_APPLICABLE',
                'target'   => 'json-ld',
                'evidence' => __('rendered HTML not available', 'aeg-ai-entity-graph'),
            ];
        }

        // Extract JSON-LD from rendered HTML.
        $nodes = JsonLdExtractor::flattenNodes(JsonLdExtractor::decodeBlocks($html));
        $articles = JsonLdExtractor::findByTypes($nodes, ['Article', 'NewsArticle', 'BlogPosting']); // alpha28: BlogPosting

        // If no Article nodes found, rule is not applicable.
        if ($articles === []) {
            return [
                'result'   => 'NOT_APPLICABLE',
                'target'   => 'json-ld',
                'evidence' => __('no Article/NewsArticle nodes found in JSON-LD', 'aeg-ai-entity-graph'),
            ];
        }

        // Check for multiple Article nodes.
        $count = count($articles);
        if ($count > 1) {
            /*
             * alpha28 (item 7 step 2): two separate article nodes (different
             * @id — a duplicate article) differ from two descriptions of one
             * node (the same @id — conflicting definitions of the same node).
             */
            $byId  = [];
            $names = [];
            foreach ($articles as $node) {
                $id    = isset($node['@id']) && is_string($node['@id']) ? $node['@id'] : '';
                $types = implode('/', JsonLdExtractor::typesOf($node));
                $names[] = $types . ' ' . ($id !== '' ? $id : __('(no @id)', 'aeg-ai-entity-graph'));
                if ($id !== '') {
                    $byId[$id][] = $types;
                }
            }
            $shared = array_keys(array_filter($byId, static fn (array $list): bool => count($list) > 1));

            return [
                'result'   => 'FAIL',
                'target'   => 'json-ld',
                'evidence' => $shared !== []
                    ? sprintf(
                        /* translators: %s / %d: values filled in by the check, in this order. */ __('The same article node is described several times (%1$s): %2$s — descriptions with one @id must not differ; keep one', 'aeg-ai-entity-graph'),
                        implode(', ', $shared),
                        implode('; ', $names)
                    )
                    : sprintf(
                        /* translators: %s / %d: values filled in by the check, in this order. */ __('The page has %1$d separate article nodes with different @id (%2$s) — a duplicate article: keep one source of the article markup', 'aeg-ai-entity-graph'),
                        $count,
                        implode('; ', $names)
                    ),
            ];
        }

        return [
            'result'   => 'PASS',
            'target'   => 'json-ld',
            'evidence' => __('Single Article node present (no conflict)', 'aeg-ai-entity-graph'),
        ];
    }
}