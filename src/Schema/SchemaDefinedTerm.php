<?php
/**
 * DefinedTerm node DTO (SCHEMA-ENGINE-DESIGN §5.4.2, alpha28, AEO/GEO item 6).
 *
 * A term from the Site Dictionary tab "Terms": a word, name, abbreviation
 * or notion with a definition (Technical standard v4.6.3: DefinedTerm only
 * for a formally defined term; a concrete object is a Thing). No
 * additionalProperty (not a property of DefinedTerm). A glossary
 * (DefinedTermSet / inDefinedTermSet) is not built: the Site Dictionary is
 * an admin screen, not a page of the site (owner decision 2026-11-14).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaDefinedTerm extends SchemaNode
{
	/**
	 * Constructor.
	 *
	 * @param string|null          $id         @id ({home_url}/#entity-definedterm-{slug}, §4.3).
	 * @param string|null          $name       Term.
	 * @param array<string, mixed> $properties Registered properties (camelCase, §5).
	 */
	public function __construct(?string $id = null, ?string $name = null, array $properties = [])
	{
		parent::__construct('DefinedTerm', $id, $name, $properties);
	}
}
