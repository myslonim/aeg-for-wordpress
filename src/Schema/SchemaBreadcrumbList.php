<?php
/**
 * BreadcrumbList node DTO (SCHEMA-ENGINE-DESIGN §3.2, §5.8, M8.1).
 *
 * Thin SchemaNode subclass with a fixed Schema.org @type "BreadcrumbList".
 * Optional в v1: активируется фильтром `aeg_schema_breadcrumbs_enabled`
 * (по умолчанию `false`). Формируется SiteMapper'ом (M8.4) из таксономий
 * поста (Category, Tag) в порядке иерархии WordPress; элементы —
 * `SchemaListItem` (`position` + `item` (SchemaReference) или `itemText`).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaBreadcrumbList extends SchemaNode
{
	/**
	 * Constructor.
	 *
	 * @param string|null          $id         @id ({canonical_url}#breadcrumb, §4.3).
	 * @param string|null          $name       List name (optional).
	 * @param array<string, mixed> $properties Registered properties (camelCase, §5);
	 *                                         itemListElement — массив SchemaListItem.
	 */
	public function __construct(
		?string $id = null,
		?string $name = null,
		array $properties = []
	) {
		parent::__construct('BreadcrumbList', $id, $name, $properties);
	}
} 