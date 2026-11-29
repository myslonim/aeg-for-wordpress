<?php
/**
 * ListItem DTO (SCHEMA-ENGINE-DESIGN §3.2, §5.8, M8.1).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaListItem extends SchemaNode
{
	public int $position;
	public ?string $itemText;
	public ?SchemaReference $item;

	/**
	 * Constructor.
	 *
	 * @param int                  $position 1-based position.
	 * @param string|null          $itemText Text item (optional).
	 * @param SchemaReference|null $item     Reference item (optional).
	 */
	public function __construct(
		int $position,
		?string $itemText = null,
		?SchemaReference $item = null
	) {
		parent::__construct('ListItem');
		$this->position = $position;
		$this->itemText = $itemText;
		$this->item     = $item;
	}
} 