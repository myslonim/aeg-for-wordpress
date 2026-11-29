<?php
/**
 * Place node DTO (SCHEMA-ENGINE-DESIGN §3.2, §5.4, M8.1).
 *
 * Thin SchemaNode subclass with the Schema.org @type "Place", or its
 * subtype "Country" for a place of kind country (alpha28; Schema.org
 * Country → AdministrativeArea → Place; the owner's Schema.org
 * instruction v2.3.9 lists countries as a category of their own).
 * Property mapping (name, description, geo as SchemaGeoCoordinates,
 * address as SchemaPostalAddress with addressCountry for non-country
 * places, containedInPlace as SchemaReference, sameAs) is performed
 * by EntityMapper (M8.3) through the schema-property registry.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaPlace extends SchemaNode
{
	/** Schema.org @type of a place of kind country (alpha28). */
	public const COUNTRY = 'Country';

	/**
	 * Constructor.
	 *
	 * @param string|null          $id         @id ({home_url}/#entity-{schema id}, §4.3).
	 * @param string|null          $name       Place name.
	 * @param array<string, mixed> $properties Registered properties (camelCase, §5).
	 * @param string               $type       'Place' (default) or 'Country'; anything else is 'Place'.
	 */
	public function __construct(
		?string $id = null,
		?string $name = null,
		array $properties = [],
		string $type = 'Place'
	) {
		parent::__construct(self::COUNTRY === $type ? self::COUNTRY : 'Place', $id, $name, $properties);
	}
}
