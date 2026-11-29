<?php
/**
 * WebSite node DTO (SCHEMA-ENGINE-DESIGN §3.2, §5.6, M8.1).
 *
 * Thin SchemaNode subclass with a fixed Schema.org @type "WebSite".
 * Создаётся из system-узла `site:{host}`; данные (name, url) приходят
 * из GraphNode / WP post context, переданного GraphBuilder'ом, —
 * Schema Engine НЕ вызывает get_bloginfo() (§5.6).
 * Связи: Article → isPartOf → WebSite; WebSite → publisher →
 * SchemaReference на {home_url}#organization (§5.6, §5.7).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaWebSite extends SchemaNode
{
	/**
	 * Constructor.
	 *
	 * @param string|null          $id         @id ({home_url}#website, §4.3).
	 * @param string|null          $name       Site name.
	 * @param array<string, mixed> $properties Registered properties (camelCase, §5).
	 */
	public function __construct(
		?string $id = null,
		?string $name = null,
		array $properties = []
	) {
		parent::__construct('WebSite', $id, $name, $properties);
	}
} 