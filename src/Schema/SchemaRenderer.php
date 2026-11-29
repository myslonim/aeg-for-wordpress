<?php
/**
 * JSON-LD Renderer (SCHEMA-ENGINE-DESIGN §3.4, M8.5).
 *
 * Canonical output contract: {"@context": "https://schema.org", "@graph": [...]}.
 * - @context from SchemaDocument::CONTEXT (constant, never mutable);
 * - @graph always a JSON array (even for a single node);
 * - SchemaReference → {"@id": "..."};
 * - typed DTOs (SchemaImageObject, SchemaGeoCoordinates,
 *   SchemaPostalAddress, SchemaListItem) → nested objects with @type
 *   AND their public fields (typed DTO serialization contract,
 *   rev 2026-09-18): url/width/height, latitude/longitude,
 *   addressCountry, position/itemText/item;
 * - omission over emptiness (§2.5): null, '' and empty arrays dropped;
 * - NO name transformations: keys are emitted verbatim as defined by
 *   the Mapper / registry and the typed-DTO contract;
 * - deterministic key order: @type, @id, name, then typed fields,
 *   then registry properties in mapper insertion order (§2.6);
 * - flags: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE.
 *
 * The Renderer is dumb by design: it never inspects node types beyond
 * instanceof checks and never invents or renames keys (§11.3).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaRenderer implements SchemaRendererInterface
{
	/**
	 * Render a SchemaDocument to a JSON-LD string.
	 *
	 * @param SchemaDocument $document Document.
	 *
	 * @return string JSON string; empty string on encode failure.
	 */
	public function render(SchemaDocument $document): string
	{
		$payload = [
			'@context' => SchemaDocument::CONTEXT,
			'@graph'   => array_map(
				fn (SchemaNode $node): array => $this->serializeNode($node),
				$document->graph
			),
		];

		$json = wp_json_encode(
			$payload,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		return is_string($json) ? $json : '';
	}

	/**
	 * Serialize one SchemaNode to an associative array.
	 *
	 * @param SchemaNode $node Node.
	 *
	 * @return array<string, mixed>
	 */
	private function serializeNode(SchemaNode $node): array
	{
		$out = [ '@type' => $node->type ];

		if (null !== $node->id && '' !== $node->id) {
			$out['@id'] = $node->id;
		}
		if (null !== $node->name && '' !== $node->name) {
			$out['name'] = $node->name;
		}

		foreach ($this->typedPayload($node) as $key => $value) {
			$serialized = $this->serializeValue($value);
			if (null === $serialized) {
				continue; // omission over emptiness (§2.5)
			}
			$out[$key] = $serialized;
		}

		return $out;
	}

	/**
	 * Merge typed DTO public fields with registry properties.
	 *
	 * Typed DTO fields are part of the serialized payload
	 * (typed DTO serialization contract, rev 2026-09-18).
	 * Registry properties are merged after typed fields.
	 *
	 * @param SchemaNode $node Node.
	 *
	 * @return array<string, mixed>
	 */
	private function typedPayload(SchemaNode $node): array
	{
		$payload = [];

		if ($node instanceof SchemaImageObject) {
			$payload['url']    = $node->url;
			$payload['width']  = $node->width;
			$payload['height'] = $node->height;
		} elseif ($node instanceof SchemaGeoCoordinates) {
			$payload['latitude']  = $node->latitude;
			$payload['longitude'] = $node->longitude;
		} elseif ($node instanceof SchemaPostalAddress) {
			$payload['addressCountry'] = $node->addressCountry;
		} elseif ($node instanceof SchemaListItem) {
			$payload['position'] = $node->position;
			$payload['itemText'] = $node->itemText;
			$payload['item']     = $node->item;
		}

		foreach ($node->properties as $key => $value) {
			$payload[$key] = $value;
		}

		return $payload;
	}

	/**
	 * Serialize a property value recursively.
	 *
	 * @param mixed $value Value.
	 *
	 * @return mixed|null Null signals "omit the property" (§2.5).
	 */
	private function serializeValue($value)
	{
		if (null === $value) {
			return null;
		}

		if ($value instanceof SchemaReference) {
			return [ '@id' => $value->id ];
		}

		if ($value instanceof SchemaNode) {
			return $this->serializeNode($value);
		}

		if (is_array($value)) {
			if ([] === $value) {
				return null;
			}
			$isList = array_is_list($value);
			$out    = [];
			foreach ($value as $key => $item) {
				$serialized = $this->serializeValue($item);
				if (null === $serialized) {
					continue;
				}
				if ($isList) {
					$out[] = $serialized;
				} else {
					$out[$key] = $serialized;
				}
			}
			return [] === $out ? null : $out;
		}

		if (is_string($value)) {
			return '' === trim($value) ? null : $value;
		}

		if (is_scalar($value)) {
			return $value;
		}

		// Unknown object types must never leak into output (§11.3).
		return null;
	}
} 