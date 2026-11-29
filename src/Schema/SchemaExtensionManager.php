<?php
/**
 * Extension provider manager (SCHEMA-ENGINE-DESIGN §7.4, M8.7).
 *
 * Applies registered providers (aeg_schema_extension_providers) in
 * registration order and enforces the add-only contract:
 * - new nodes must declare an allowed @type, else discarded (WARNING);
 * - new properties must be listed in allowedProperties(), else
 *   discarded (WARNING);
 * - modifications/removals of existing nodes or property values are
 *   ignored and logged (WARNING);
 * - provider exceptions are contained: input document returned.
 *
 * The raw `aeg_schema_document` filter is never applied here (TC-14).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

use AEG\Support\Logger;

final class SchemaExtensionManager
{
	/**
	 * Apply all registered providers to the document.
	 *
	 * @param SchemaDocument $document Input document.
	 *
	 * @return SchemaDocument Validated, extended document.
	 */
	public function apply(SchemaDocument $document): SchemaDocument
	{
		$providers = apply_filters('aeg_schema_extension_providers', []);
		if (! is_array($providers)) {
			return $document;
		}
		foreach ($providers as $provider) {
			if (! $provider instanceof SchemaExtensionProviderInterface) {
				Logger::warning(
					'Schema extension provider ignored: contract not implemented',
					[ 'context' => 'schema_engine' ]
				);
				continue;
			}
			$document = $this->applyProvider($provider, $document);
		}
		return $document;
	}

	/**
	 * Apply a single provider with full output validation.
	 *
	 * @param SchemaExtensionProviderInterface $provider Provider.
	 * @param SchemaDocument                   $input    Input document.
	 *
	 * @return SchemaDocument
	 */
	private function applyProvider(SchemaExtensionProviderInterface $provider, SchemaDocument $input): SchemaDocument
	{
		$allowedTypes = array_flip(array_map('strval', (array) $provider->allowedTypes()));
		$allowedProps = array_flip(array_map('strval', (array) $provider->allowedProperties()));

		try {
			$extended = $provider->extend($input);
		} catch (\Throwable $e) {
			Logger::warning(
				'Schema extension provider failed: ' . $e->getMessage(),
				[ 'context' => 'schema_engine', 'provider' => $provider->providerId() ]
			);
			return $input;
		}

		if (! $extended instanceof SchemaDocument) {
			Logger::warning(
				'Schema extension provider returned non-document',
				[ 'context' => 'schema_engine', 'provider' => $provider->providerId() ]
			);
			return $input;
		}

		$inputIndex = [];
		foreach ($input->graph as $node) {
			$inputIndex[$this->nodeKey($node)] = $node;
		}

		$result = $input->graph;

		foreach ($extended->graph as $node) {
			$key = $this->nodeKey($node);

			if (! isset($inputIndex[$key])) {
				// New node: type must be allowed.
				if (! isset($allowedTypes[$node->type])) {
					Logger::warning(
						'Schema extension node discarded: type not allowed',
						[
							'context'  => 'schema_engine',
							'provider' => $provider->providerId(),
							'type'     => $node->type,
							'id'       => (string) $node->id,
						]
					);
					continue;
				}
				$node->properties = $this->filterProperties($node->properties, $allowedProps, $provider);
				$result[]         = $node;
				continue;
			}

			// Existing node: only additive properties are accepted.
			$original = $inputIndex[$key];
			foreach ($node->properties as $property => $value) {
				if (array_key_exists($property, $original->properties)) {
					if ($original->properties[$property] !== $value) {
						Logger::warning(
							'Schema extension modification ignored: existing property',
							[
								'context'  => 'schema_engine',
								'provider' => $provider->providerId(),
								'id'       => (string) $node->id,
								'property' => (string) $property,
							]
						);
					}
					continue;
				}
				if (! isset($allowedProps[$property])) {
					Logger::warning(
						'Schema extension property discarded: not allowed',
						[
							'context'  => 'schema_engine',
							'provider' => $provider->providerId(),
							'id'       => (string) $node->id,
							'property' => (string) $property,
						]
					);
					continue;
				}
				$original->properties[$property] = $value;
			}
		}

		return new SchemaDocument($result);
	}

	/**
	 * Keep only allowed properties of a newly added node.
	 *
	 * @param array<string, mixed>             $properties Properties.
	 * @param array<string, int>               $allowedProps Flipped allowlist.
	 * @param SchemaExtensionProviderInterface $provider     Provider.
	 *
	 * @return array<string, mixed>
	 */
	private function filterProperties(array $properties, array $allowedProps, SchemaExtensionProviderInterface $provider): array
	{
		$out = [];
		foreach ($properties as $key => $value) {
			if (isset($allowedProps[$key])) {
				$out[$key] = $value;
				continue;
			}
			Logger::warning(
				'Schema extension property discarded: not allowed',
				[
					'context'  => 'schema_engine',
					'provider' => $provider->providerId(),
					'property' => (string) $key,
				]
			);
		}
		return $out;
	}

	/**
	 * Stable node identity key for diffing.
	 *
	 * @param SchemaNode $node Node.
	 *
	 * @return string
	 */
	private function nodeKey(SchemaNode $node): string
	{
		return $node->id ?? ('#obj:' . spl_object_id($node));
	}
} 