<?php
/**
 * ImageObject DTO (SCHEMA-ENGINE-DESIGN §3.2, §5.7, M8.1).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaImageObject extends SchemaNode
{
	public string $url;
	public ?int $width;
	public ?int $height;

	/**
	 * Constructor.
	 *
	 * @param string      $url    Image URL.
	 * @param int|null    $width  Width (optional).
	 * @param int|null    $height Height (optional).
	 * @param string|null $id     @id (optional).
	 */
	public function __construct(
		string $url,
		?int $width = null,
		?int $height = null,
		?string $id = null
	) {
		parent::__construct('ImageObject', $id, null);
		$this->url    = $url;
		$this->width  = $width;
		$this->height = $height;
	}
} 