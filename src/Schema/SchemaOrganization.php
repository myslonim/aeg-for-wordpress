<?php
/**
 * Organization node DTO (SCHEMA-ENGINE-DESIGN §3.2, §5.3, M8.1).
 *
 * Thin SchemaNode subclass with a fixed Schema.org @type "Organization".
 * Property mapping (name, description, sameAs, logo as inline
 * SchemaImageObject from properties.logo_url) is performed by
 * EntityMapper (M8.3) through the schema-property registry;
 * if logo_url is absent the logo property is omitted (§2.5).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaOrganization extends SchemaNode
{
	/**
	 * Constructor.
	 *
	 * @param string|null          $id         @id ({home_url}/#entity-{schema id}, §4.3).
	 * @param string|null          $name       Organization name.
	 * @param array<string, mixed> $properties Registered properties (camelCase, §5).
	 */
	public function __construct(
		?string $id = null,
		?string $name = null,
		array $properties = []
	) {
		parent::__construct('Organization', $id, $name, $properties);
	}
} 