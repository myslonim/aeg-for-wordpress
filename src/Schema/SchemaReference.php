<?php
/**
 * Typed reference to another node (SCHEMA-ENGINE-DESIGN §3.2, M8.1).
 * Serialized as {"@id": "..."}.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaReference
{
	public function __construct(public readonly string $id) {}
} 