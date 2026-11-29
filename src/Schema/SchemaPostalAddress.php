<?php
/**
 * PostalAddress DTO (SCHEMA-ENGINE-DESIGN §3.2, §5.4, M8.1).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaPostalAddress extends SchemaNode
{
	public ?string $addressCountry;

	/**
	 * Constructor.
	 *
	 * @param string|null $addressCountry ISO alpha-2 country code.
	 */
	public function __construct(?string $addressCountry = null)
	{
		parent::__construct('PostalAddress');
		$this->addressCountry = $addressCountry;
	}
} 