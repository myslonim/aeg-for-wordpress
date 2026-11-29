<?php
/**
 * Thing node DTO (SCHEMA-ENGINE-DESIGN §5.4.1, alpha28).
 *
 * An object or model from the Site Dictionary tab "Things". The Schema.org
 * @type comes from a closed list: Thing (default), Vehicle, VisualArtwork,
 * Book, CreativeWork. Product and SoftwareApplication are left out on
 * purpose: Google requires a price and reviews or a rating for them, so a
 * site that only mentions the object would get Search Console errors.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaThing extends SchemaNode
{
	/** Allowed Schema.org types (first = default). */
	public const TYPES = [ 'Thing', 'Vehicle', 'VisualArtwork', 'Book', 'CreativeWork' ];

	/**
	 * Constructor.
	 *
	 * @param string|null          $id         @id ({home_url}/#entity-{schema id}, §4.3).
	 * @param string|null          $name       Object name.
	 * @param array<string, mixed> $properties Registered properties (camelCase, §5).
	 * @param string               $type       Schema.org type from TYPES; anything else is Thing.
	 */
	public function __construct(
		?string $id = null,
		?string $name = null,
		array $properties = [],
		string $type = 'Thing'
	) {
		parent::__construct(in_array($type, self::TYPES, true) ? $type : 'Thing', $id, $name, $properties);
	}
}
