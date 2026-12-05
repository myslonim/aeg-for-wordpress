<?php
/**
 * AEG-SCHEMA-015 Article Mandatory Fields validator.
 *
 * Checks that Article or NewsArticle nodes in JSON-LD contain all mandatory
 * properties required for AI-readiness and rich results.
 *
 * Requirement: Technical Standard v4.6.0 §4.2 — "Обязательные свойства
 * для Article/NewsArticle: headline, datePublished, author, publisher".
 *
 * Context-aware: Returns NOT_APPLICABLE if no Article/NewsArticle nodes
 * are found in the JSON-LD (e.g., on product or category pages).
 *
 * Severity: ERROR (missing critical properties breaks AI interpretation
 * and Google News / Article rich results).
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha19
 */
declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class ArticleMandatoryFieldsValidator implements ValidatorInterface
{
    /**
     * @return string
     */
    public function getRuleId(): string
    {
        return 'AEG-SCHEMA-015';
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

        $mandatoryFields = ['headline', 'datePublished', 'author', 'publisher'];

        // Validate each Article node.
        foreach ($articles as $index => $article) {
            $missing = [];
            foreach ($mandatoryFields as $field) {
                if (!isset($article[$field]) || $article[$field] === '' || $article[$field] === []) {
                    $missing[] = $field;
                }
            }

            if ($missing !== []) {
                return [
                    'result'   => 'FAIL',
                    'target'   => 'json-ld',
                    'evidence' => sprintf(
                        /* translators: %d: node number, %s: list of missing fields. */ __('Article #%1$d missing mandatory fields: %2$s', 'aeg-ai-entity-graph'),
                        $index,
                        implode(', ', $missing)
                    ),
                ];
            }
        }

        return [
            'result'   => 'PASS',
            'target'   => 'json-ld',
            'evidence' => sprintf(/* translators: %d: number of Article nodes. */ __('all Article nodes contain mandatory fields (%d node(s))', 'aeg-ai-entity-graph'), count($articles)),
        ];
    }
}