<?php
/**
 * Registered extension provider contract (SCHEMA-ENGINE-DESIGN §7.4, M8.7).
 *
 * Registration: `aeg_schema_extension_providers` filter. Providers not
 * registered through that filter are ignored (TC-14); the raw
 * `aeg_schema_document` filter is NOT applied by the Adapter — the
 * provider contract is the only legitimate extension path.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

interface SchemaExtensionProviderInterface
{
	/**
	 * Stable provider identifier (logging, diagnostics).
	 *
	 * @return string
	 */
	public function providerId(): string;

	/**
	 * Allowed Schema.org @types for additional nodes.
	 *
	 * @return string[]
	 */
	public function allowedTypes(): array;

	/**
	 * Allowed property names (camelCase) for added nodes/properties.
	 *
	 * @return string[]
	 */
	public function allowedProperties(): array;

	/**
	 * Extend the document: may ONLY add nodes of allowedTypes() and
	 * properties listed in allowedProperties(). The Adapter validates
	 * the output and discards violations with WARNING records (§7.4).
	 *
	 * @param SchemaDocument $document Input document.
	 *
	 * @return SchemaDocument Extended document.
	 */
	public function extend(SchemaDocument $document): SchemaDocument;
} 