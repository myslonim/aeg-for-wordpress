<?php
/**
 * Person node DTO (SCHEMA-ENGINE-DESIGN §3.2, §5.2, M8.1).
 *
 * Thin SchemaNode subclass with a fixed Schema.org @type "Person".
 * Property mapping (name, description, givenName, familyName,
 * additionalName, sameAs) is performed by EntityMapper (M8.3)
 * through the schema-property registry; patronymic_name is
 * published as additionalName (§5.2).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaPerson extends SchemaNode
{
	/**
	 * Constructor.
	 *
	 * @param string|null          $id         @id ({home_url}/#entity-{schema id}, §4.3).
	 * @param string|null          $name       Person name.
	 * @param array<string, mixed> $properties Registered properties (camelCase, §5).
	 */
	public function __construct(
		?string $id = null,
		?string $name = null,
		array $properties = []
	) {
		parent::__construct('Person', $id, $name, $properties);
	}
} 