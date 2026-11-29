<?php
/**
 * Schema Renderer contract (SCHEMA-ENGINE-DESIGN §3.4, M8.5).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

interface SchemaRendererInterface
{
	/**
	 * Render a SchemaDocument to a JSON-LD string.
	 *
	 * Canonical contract: {"@context": "https://schema.org", "@graph": [...]}.
	 *
	 * @param SchemaDocument $document Document.
	 *
	 * @return string JSON string; empty string on encode failure.
	 */
	public function render(SchemaDocument $document): string;
} 