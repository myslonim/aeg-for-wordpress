<?php
/**
 * Event node DTO (SCHEMA-ENGINE-DESIGN §3.2, §5.5, M8.1).
 *
 * Thin SchemaNode subclass with a fixed Schema.org @type "Event".
 * RESERVED: EventMapper отключён в production v1 до подключения
 * EventDetector (DETECTOR-CONTRACT.md); Event-узлы, присутствующие
 * в графе, в v1 пропускаются EntityMapper'ом (не публикуются)
 * с логированием на уровне NOTICE (context `schema_engine`).
 * Планируемые поля (§5.5): name, startDate, endDate, location
 * (SchemaReference на Place), organizer (SchemaReference на
 * Organization), performer (SchemaReference на Person),
 * description, sameAs.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaEvent extends SchemaNode
{
	/**
	 * Constructor.
	 *
	 * @param string|null          $id         @id ({home_url}/#entity-{schema id}, §4.3).
	 * @param string|null          $name       Event name.
	 * @param array<string, mixed> $properties Registered properties (camelCase, §5).
	 */
	public function __construct(
		?string $id = null,
		?string $name = null,
		array $properties = []
	) {
		parent::__construct('Event', $id, $name, $properties);
	}
} 