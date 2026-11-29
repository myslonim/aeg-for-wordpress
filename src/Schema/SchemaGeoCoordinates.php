<?php
/**
 * GeoCoordinates DTO (SCHEMA-ENGINE-DESIGN §3.2, §5.4, M8.1).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaGeoCoordinates extends SchemaNode
{
	public float $latitude;
	public float $longitude;

	/**
	 * Constructor.
	 *
	 * @param float $latitude  Latitude.
	 * @param float $longitude Longitude.
	 */
	public function __construct(float $latitude, float $longitude)
	{
		parent::__construct('GeoCoordinates');
		$this->latitude  = $latitude;
		$this->longitude = $longitude;
	}
} 