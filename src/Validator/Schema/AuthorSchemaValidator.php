<?php
/**
 * Author Schema Validator (TECH-008).
 *
 * Checks for presence of author/publisher properties or Person/Organization
 * nodes in any JSON-LD block on the page.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha12
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class AuthorSchemaValidator implements ValidatorInterface
{
	public function getRuleId(): string
	{
		return 'AEG-TECH-008';
	}

	public function validate(array $asset): array
	{
		$html  = (string) ($asset['html'] ?? '');
		$nodes = JsonLdExtractor::flattenNodes(JsonLdExtractor::decodeBlocks($html));

		foreach ($nodes as $node) {
			if (isset($node['author']) || isset($node['publisher'])) {
				return [
					'result'   => 'PASS',
					'target'   => 'json-ld',
					'evidence' => __('author or publisher property present', 'aeg-ai-entity-graph'),
				];
			}
			$types = JsonLdExtractor::typesOf($node);
			if (in_array('Person', $types, true) || in_array('Organization', $types, true)) {
				return [
					'result'   => 'PASS',
					'target'   => 'json-ld',
					'evidence' => __('Person or Organization node present (likely author/publisher)', 'aeg-ai-entity-graph'),
				];
			}
		}

		return [
			'result'   => 'FAIL',
			'target'   => 'json-ld',
			'evidence' => __('no author, publisher, Person, or Organization schema found', 'aeg-ai-entity-graph'),
		];
	}
} 