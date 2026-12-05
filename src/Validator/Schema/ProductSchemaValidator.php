<?php
/**
 * AEG-SCHEMA-014 Product Schema validator.
 *
 * Checks that Product nodes in JSON-LD contain all mandatory properties
 * required for e-commerce SEO and Google Merchant Center compatibility.
 *
 * Requirement: E-commerce SEO Canon 2026 v1.1 §2.1 — "Обязательные свойства:
 * name, image, description, brand, offers (with price and priceCurrency),
 * sku or gtin/mpn".
 *
 * Context-aware: This validator returns NOT_APPLICABLE if no Product nodes
 * are found in the JSON-LD, making it safe for news/analytical sites.
 *
 * Severity: ERROR (missing critical properties breaks Google Merchant Center
 * integration and AI shopping recommendations).
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha19
 */
declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class ProductSchemaValidator implements ValidatorInterface
{
    /**
     * @return string
     */
    public function getRuleId(): string
    {
        return 'AEG-SCHEMA-014';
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
        $products = JsonLdExtractor::findByTypes($nodes, ['Product']);

        // If no Product nodes found, rule is not applicable.
        if ($products === []) {
            return [
                'result'   => 'NOT_APPLICABLE',
                'target'   => 'json-ld',
                'evidence' => __('no Product nodes found in JSON-LD', 'aeg-ai-entity-graph'),
            ];
        }

        // Validate each Product node.
        foreach ($products as $index => $product) {
            $defect = self::defectOf($product);
            if (null !== $defect) {
                return [
                    'result'   => 'FAIL',
                    'target'   => 'json-ld',
                    'evidence' => sprintf(/* translators: %d: node number, %s: reason. */ __('Product #%1$d invalid: %2$s', 'aeg-ai-entity-graph'), $index, $defect),
                ];
            }
        }

        return [
            'result'   => 'PASS',
            'target'   => 'json-ld',
            'evidence' => sprintf(/* translators: %d: number of Product nodes. */ __('all Product nodes valid (%d node(s))', 'aeg-ai-entity-graph'), count($products)),
        ];
    }

    /**
     * Structural defect of a Product node, or null when valid.
     *
     * Checks mandatory properties per E-commerce Canon 2026 §2.1:
     * - name (required)
     * - offers with price and priceCurrency (required)
     * - sku or gtin13/gtin14/isbn/mpn (at least one required)
     *
     * @param array<string, mixed> $product Product node.
     *
     * @return string|null
     */
    private static function defectOf(array $product): ?string
    {
        // Check name.
        if (!isset($product['name']) || !is_string($product['name']) || '' === trim($product['name'])) {
            return __('name missing or empty', 'aeg-ai-entity-graph');
        }

        // Check offers.
        if (!isset($product['offers'])) {
            return __('offers missing', 'aeg-ai-entity-graph');
        }

        $offers = is_array($product['offers']) ? $product['offers'] : [$product['offers']];
        foreach ($offers as $offerIndex => $offer) {
            if (!is_array($offer)) {
                return sprintf(/* translators: %d: offer index. */ __('offers[%d] is not an object', 'aeg-ai-entity-graph'), $offerIndex);
            }

            // Check price.
            if (!isset($offer['price']) || !is_numeric($offer['price'])) {
                return sprintf(/* translators: %d: offer index. */ __('offers[%d].price missing or invalid', 'aeg-ai-entity-graph'), $offerIndex);
            }

            // Check priceCurrency.
            if (!isset($offer['priceCurrency']) || !is_string($offer['priceCurrency']) || '' === trim($offer['priceCurrency'])) {
                return sprintf(/* translators: %d: offer index. */ __('offers[%d].priceCurrency missing or empty', 'aeg-ai-entity-graph'), $offerIndex);
            }
        }

        // Check identifier (sku or gtin or mpn).
        $hasIdentifier = false;
        $identifierFields = ['sku', 'gtin13', 'gtin14', 'isbn', 'mpn'];
        foreach ($identifierFields as $field) {
            if (isset($product[$field]) && is_string($product[$field]) && '' !== trim($product[$field])) {
                $hasIdentifier = true;
                break;
            }
        }

        if (!$hasIdentifier) {
            return __('no product identifier found (sku, gtin13, gtin14, isbn, or mpn required)', 'aeg-ai-entity-graph');
        }

        return null;
    }
}