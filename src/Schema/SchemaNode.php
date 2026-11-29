<?php
/**
 * Abstract Schema.org node DTO (SCHEMA-ENGINE-DESIGN §3.2, M8.1).
 *
 * Intermediate layer between PublicationGraph and JSON-LD.
 * Property names are fixed in camelCase by the Mapper / schema-property
 * registry; the Renderer performs no name transformations.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

abstract class SchemaNode
{
	/** @var string Schema.org @type. */
	public string $type;

	/** @var string|null @id (optional). */
	public ?string $id = null;

	/** @var string|null name. */
	public ?string $name = null;

	/**
	 * Only properties registered in the schema-property registry
	 * (SCHEMA-ENGINE-DESIGN §5). Arbitrary keys are forbidden.
	 *
	 * @var array<string, mixed>
	 */
	public array $properties = [];

	/**
	 * Constructor.
	 *
	 * @param string               $type       Schema.org @type.
	 * @param string|null          $id         @id.
	 * @param string|null          $name       name.
	 * @param array<string, mixed> $properties Registered properties.
	 */
	public function __construct(
		string $type,
		?string $id = null,
		?string $name = null,
		array $properties = []
	) {
		$this->type       = $type;
		$this->id         = $id;
		$this->name       = $name;
		$this->properties = $properties;
	}
} 