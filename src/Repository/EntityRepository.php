<?php
/**
 * Entity repository implementation.
 *
 * Storage layer for the global entity registry (wp_aeg_entities).
 * Maps the domain model (Entity) to the database row.
 *
 * M10.5-policy (save): manual-wins merge on re-detection —
 * manual description/same_as are preserved; verification provenance
 * kept. alpha23: the source of description / same_as is recorded in
 * metadata (dictionary | manual); dictionary-sourced values follow the
 * Site Dictionary on re-detection, values edited on the entity screen
 * (update()) are manual and kept.
 *
 * @package AEG
 * @since   1.0.0-alpha4
 */

declare(strict_types=1);

/*
 * Justified exceptions (SECURITY-AUDIT.md §8), checked by hand:
 * - direct queries: the plugin's own aeg_* tables and set-based reads of core tables that the
 *   WordPress API cannot express; results are used once per request or batch, not cached;
 * - interpolated SQL: only table names ($wpdb->prefix . 'aeg_*', $wpdb->posts, ...) and
 *   placeholder lists built as implode(',', array_fill(..., '%s')); every value goes through
 *   $wpdb->prepare(), so the placeholder-count sniffs misread the spread arguments.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

namespace AEG\Repository;

use AEG\Entity\Entity;
use AEG\Entity\EntityCollection;
use AEG\Support\Logger;
use AEG\Support\SchemaIdentifier;
use AEG\Support\SiteIdentity;

/**
 * Entity repository.
 */
final class EntityRepository implements EntityRepositoryInterface
{
	/**
	 * Maximum merge chain traversal depth (cycle protection).
	 *
	 * @var int
	 */
	private const MAX_MERGE_DEPTH = 10;

	/**
	 * Metadata keys recording where the description / same_as came from
	 * (alpha23): SOURCE_DICTIONARY — detection (Site Dictionary or the
	 * built-in one), follows the dictionary on re-detection;
	 * SOURCE_MANUAL — edited on the entity screen, kept on re-detection.
	 */
	public const DESCRIPTION_SOURCE_KEY = 'description_source';
	public const SAME_AS_SOURCE_KEY     = 'same_as_source';
	public const SOURCE_DICTIONARY      = 'dictionary';
	public const SOURCE_MANUAL          = 'manual';

	/** alpha27: metadata key of the stable schema id (see SchemaIdentifier). */
	public const SCHEMA_ID_KEY = 'schema_id';

	/** alpha27: metadata key of the page of this site about the entity (Schema url). */
	public const PAGE_URL_KEY = 'page_url';

	/** alpha27: option and version of the one-time schema id migration. */
	private const SCHEMA_IDS_OPTION  = 'aeg_schema_ids_version';
	private const SCHEMA_IDS_VERSION = 1;

	/**
	 * Allowed lifecycle statuses.
	 *
	 * @var array<string>
	 */
	private const STATUSES = [
		'detected',
		'proposed',
		'verified',
		'merged',
		'deprecated',
	];

	/**
	 * Whether metadata already holds a well-formed schema id.
	 *
	 * @param array<string, mixed> $metadata Entity metadata.
	 *
	 * @return bool
	 */
	private function hasSchemaId( array $metadata ): bool
	{
		if ( ! class_exists( SchemaIdentifier::class ) ) {
			return false; // Without the helper nothing is assigned (newSchemaId() returns '').
		}

		return is_string( $metadata[ self::SCHEMA_ID_KEY ] ?? null )
			&& SchemaIdentifier::isValid( $metadata[ self::SCHEMA_ID_KEY ] );
	}

	/**
	 * First free schema id for an entity ('' when the helper is missing).
	 *
	 * @param string               $type       Entity type.
	 * @param string               $name       Canonical name.
	 * @param array<string, mixed> $properties Entity metadata.
	 * @param int                  $exceptId   Entity whose own id does not count as taken.
	 *
	 * @return string
	 */
	private function newSchemaId( string $type, string $name, array $properties, int $exceptId = 0 ): string
	{
		if ( ! class_exists( SchemaIdentifier::class ) ) {
			return '';
		}

		return SchemaIdentifier::unique(
			SchemaIdentifier::propose( $type, $name, $properties ),
			fn( string $candidate ): bool => $this->schemaIdTaken( $candidate, $exceptId )
		);
	}

	/**
	 * Whether another entity already uses a schema id.
	 *
	 * @param string $schemaId Schema id.
	 * @param int    $exceptId Entity to ignore.
	 *
	 * @return bool
	 */
	private function schemaIdTaken( string $schemaId, int $exceptId = 0 ): bool
	{
		global $wpdb;

		$like = '%' . $wpdb->esc_like( '"' . self::SCHEMA_ID_KEY . '":"' . $schemaId . '"' ) . '%';

		return null !== $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$this->getTable()} WHERE metadata LIKE %s AND id <> %d LIMIT 1",
				$like,
				$exceptId
			)
		);
	}

	/**
	 * Find entity by storage identifier.
	 *
	 * @param int $id Entity ID.
	 *
	 * @return Entity|null
	 */
	public function findById( int $id ): ?Entity
	{
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$this->getTable()} WHERE id = %d LIMIT 1",
				$id
			),
			ARRAY_A
		);

		if ( ! $row ) {
			return null;
		}

		return $this->hydrateEntity( $row );
	}

	/**
	 * Find entity by identity key (normalized_name + entity_type).
	 *
	 * @param string $normalizedName Normalized name.
	 * @param string $type           Entity type.
	 *
	 * @return Entity|null
	 */
	public function findByIdentity( string $normalizedName, string $type ): ?Entity
	{
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$this->getTable()}
				WHERE normalized_name = %s AND entity_type = %s
				LIMIT 1",
				$normalizedName,
				$type
			),
			ARRAY_A
		);

		if ( ! $row ) {
			return null;
		}

		return $this->hydrateEntity( $row );
	}

	/**
	 * Find all entities of a given type.
	 *
	 * @param string $type Entity type.
	 *
	 * @return EntityCollection
	 */
	public function findByType( string $type ): EntityCollection
	{
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$this->getTable()}
				WHERE entity_type = %s
				ORDER BY name ASC",
				$type
			),
			ARRAY_A
		);

		$collection = new EntityCollection();

		foreach ( $rows ?: [] as $row ) {
			$collection->add( $this->hydrateEntity( $row ) );
		}

		return $collection;
	}

	/**
	 * Find entities by lifecycle status.
	 *
	 * @param string $status Lifecycle status.
	 *
	 * @return EntityCollection
	 */
	public function findByStatus( string $status ): EntityCollection
	{
		$collection = new EntityCollection();

		if ( ! in_array( $status, self::STATUSES, true ) ) {
			Logger::error(
				'Invalid entity status in findByStatus',
				[ 'status' => $status ]
			);
			return $collection;
		}

		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$this->getTable()}
				WHERE status = %s
				ORDER BY updated_at DESC",
				$status
			),
			ARRAY_A
		);

		foreach ( $rows ?: [] as $row ) {
			$collection->add( $this->hydrateEntity( $row ) );
		}

		return $collection;
	}

	/**
	 * Find entities with filtering, search and pagination.
	 *
	 * Returns raw storage rows for admin UI presentation.
	 *
	 * @param string|null $type    Entity type filter.
	 * @param string|null $status  Lifecycle status filter.
	 * @param string|null $search  Search term.
	 * @param int         $page    Page number (1-based).
	 * @param int         $perPage Items per page.
	 *
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function findFiltered(
		?string $type = null,
		?string $status = null,
		?string $search = null,
		int $page = 1,
		int $perPage = 20
	): array {
		global $wpdb;

		if ( $page < 1 ) {
			$page = 1;
		}

		if ( $perPage < 1 ) {
			$perPage = 20;
		}

		$where  = [];
		$params = [];

		if ( $type !== null && $type !== '' ) {
			$where[]  = 'entity_type = %s';
			$params[] = $type;
		}

		if ( $status !== null && $status !== '' ) {
			if ( ! in_array( $status, self::STATUSES, true ) ) {
				return [ 'items' => [], 'total' => 0 ];
			}
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		if ( $search !== null && $search !== '' ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(name LIKE %s OR normalized_name LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}

		$whereClause = $where !== []
			? 'WHERE ' . implode( ' AND ', $where )
			: '';

		$countSql = "SELECT COUNT(*) FROM {$this->getTable()} {$whereClause}";
		if ( $params !== [] ) {
			$countSql = $wpdb->prepare( $countSql, $params );
		}

		$total = (int) $wpdb->get_var( $countSql );

		if ( $total === 0 ) {
			return [ 'items' => [], 'total' => 0 ];
		}

		$offset     = ( $page - 1 ) * $perPage;
		$itemsSql   = "SELECT * FROM {$this->getTable()} {$whereClause}
			ORDER BY name ASC
			LIMIT %d OFFSET %d";
		$itemParams = array_merge( $params, [ $perPage, $offset ] );

		$rows = $wpdb->get_results(
			$wpdb->prepare( $itemsSql, $itemParams ),
			ARRAY_A
		);

		return [
			'items' => $rows ?: [],
			'total' => $total,
		];
	}

	/**
	 * Get distinct entity types present in storage.
	 *
	 * @return array<int, string>
	 */
	public function findTypes(): array
	{
		global $wpdb;

		$types = $wpdb->get_col(
			"SELECT DISTINCT entity_type
			FROM {$this->getTable()}
			ORDER BY entity_type ASC"
		);

		return $types ?: [];
	}

	/**
	 * Get the allowed lifecycle statuses.
	 *
	 * @return array<string>
	 */
	public function getAllowedStatuses(): array
	{
		return self::STATUSES;
	}

	/**
	 * Save entity (upsert by identity).
	 *
	 * M10.5-policy (manual-wins merge on re-detection), refined in alpha23
	 * by the source markers (DESCRIPTION_SOURCE_KEY / SAME_AS_SOURCE_KEY):
	 * - description: a manual (entity screen) non-empty value wins; any
	 *   other value follows the dictionary — a corrected Site Dictionary
	 *   description replaces the stored one (rows without the marker,
	 *   stored before alpha23, count as dictionary-sourced);
	 * - same_as: the same rule, NO union (a manual list is kept as-is,
	 *   a dictionary list follows the dictionary);
	 * - metadata: detection refreshes system fields (detected_by,
	 *   matched_variants, aliases, place metadata); verification
	 *   provenance (verified_at, verified_by) is preserved;
	 * - status: preserved from the stored row (lifecycle is managed
	 *   by setStatus()).
	 *
	 * @param Entity $entity Entity to save.
	 *
	 * @return int Entity ID.
	 */
	public function save( Entity $entity ): int
	{
		global $wpdb;

		$normalizedName = $entity->getNormalizedName();
		$type           = $entity->getType();
		$existing       = $this->findByIdentity( $normalizedName, $type );

		if ( null === $existing ) {
			$sameAs = $this->sanitizeSameAs( $entity->getSameAs() );
			$extra  = [
				self::DESCRIPTION_SOURCE_KEY => self::SOURCE_DICTIONARY,
				self::SAME_AS_SOURCE_KEY     => self::SOURCE_DICTIONARY,
			];
			// alpha27: stable schema id, set once at creation (variant Г).
			$schemaId = $this->newSchemaId( $type, $entity->getName(), $entity->getProperties() );
			if ( '' !== $schemaId ) {
				$extra[ self::SCHEMA_ID_KEY ] = $schemaId;
			}
			$entity->setProperties( array_merge( $entity->getProperties(), $extra ) );
			return $this->insertEntity( $entity, $normalizedName, $sameAs );
		}

		/* ---- Source-aware merge (alpha23; M10.5 manual-wins refined) ---- */

		$existingProperties  = $existing->getProperties();
		$existingDescription = trim( (string) $existing->getDescription() );
		$existingSameAs      = $this->sanitizeSameAs( $existing->getSameAs() );

		/*
		 * A value edited on the entity screen (source 'manual') wins while
		 * it is not empty; any other value — dictionary-sourced, or a row
		 * without the marker (stored before alpha23) — follows the
		 * dictionary, so a corrected Site Dictionary description or link
		 * list reaches the markup on the next post update.
		 */
		$descriptionManual = self::SOURCE_MANUAL === ( $existingProperties[ self::DESCRIPTION_SOURCE_KEY ] ?? '' )
			&& '' !== $existingDescription;
		$description       = $descriptionManual
			? $existing->getDescription()
			: $entity->getDescription();

		$sameAsManual = self::SOURCE_MANUAL === ( $existingProperties[ self::SAME_AS_SOURCE_KEY ] ?? '' )
			&& [] !== $existingSameAs;
		$sameAs       = $sameAsManual
			? $existingSameAs
			: $this->sanitizeSameAs( $entity->getSameAs() );

		/* Metadata: detection refreshes system fields; provenance kept. */
		$metadata = array_merge( $existingProperties, $entity->getProperties() );
		foreach ( [ 'verified_at', 'verified_by' ] as $preservedKey ) {
			if ( isset( $existingProperties[ $preservedKey ] ) ) {
				$metadata[ $preservedKey ] = $existingProperties[ $preservedKey ];
			}
		}
		$metadata[ self::DESCRIPTION_SOURCE_KEY ] = $descriptionManual ? self::SOURCE_MANUAL : self::SOURCE_DICTIONARY;
		$metadata[ self::SAME_AS_SOURCE_KEY ]     = $sameAsManual ? self::SOURCE_MANUAL : self::SOURCE_DICTIONARY;

		/*
		 * alpha27: the stored schema id is kept (changed only by setSchemaId());
		 * an entity stored before the schema id gets one now.
		 */
		if ( $this->hasSchemaId( $existingProperties ) ) {
			$metadata[ self::SCHEMA_ID_KEY ] = $existingProperties[ self::SCHEMA_ID_KEY ];
		} elseif ( ! $this->hasSchemaId( $metadata ) || $this->schemaIdTaken( (string) $metadata[ self::SCHEMA_ID_KEY ], (int) $existing->getId() ) ) {
			$schemaId = $this->newSchemaId( $existing->getType(), $existing->getName(), $metadata, (int) $existing->getId() );
			if ( '' !== $schemaId ) {
				$metadata[ self::SCHEMA_ID_KEY ] = $schemaId;
			}
		}

		/* Status preserved from storage (lifecycle managed separately). */
		$status = $existing->getStatus();

		$data = [
			'name'        => $entity->getName(),
			'slug'        => $entity->getSlug(),
			'description' => $description,
			'same_as'     => $this->encodeJson( $sameAs ),
			'metadata'    => $this->encodeJson( $metadata ),
			'status'      => $status,
			'updated_at'  => current_time( 'mysql' ),
		];

		$wpdb->update(
			$this->getTable(),
			$data,
			[ 'id' => $existing->getId() ],
			array_fill( 0, count( $data ), '%s' ),
			[ '%d' ]
		);

		$entity->setId( (int) $existing->getId() );
		$entity->setStatus( $status );
		$entity->setSameAs( $sameAs );
		$entity->setProperties( $metadata );

		Logger::debug(
			'Entity updated (manual-wins policy applied)',
			[
				'entity_id'          => $existing->getId(),
				'entity_type'        => $type,
				'entity_name'        => $entity->getName(),
				'description_source' => $metadata[ self::DESCRIPTION_SOURCE_KEY ],
				'same_as_source'     => $metadata[ self::SAME_AS_SOURCE_KEY ],
			]
		);

		if ( (string) $description !== (string) $existing->getDescription() || $sameAs !== $existingSameAs ) {
			$this->notifyAttributesChanged( (int) $existing->getId() );
		}

		/**
		 * Fires after an entity is saved (updated).
		 *
		 * @param Entity $entity Saved entity.
		 */
		do_action( 'aeg_entity_saved', $entity );

		return (int) $existing->getId();
	}

	/**
	 * Update existing entity attributes.
	 *
	 * @param Entity $entity Entity to update (must have id set).
	 *
	 * @return bool Success.
	 */
	public function update( Entity $entity ): bool
	{
		$entityId = $entity->getId();

		if ( null === $entityId || $entityId < 1 ) {
			Logger::error(
				'Update failed: entity has no storage identifier',
				[ 'entity_name' => $entity->getName() ]
			);
			return false;
		}

		$existing = $this->findById( $entityId );

		if ( null === $existing ) {
			Logger::error(
				'Update failed: entity not found',
				[ 'entity_id' => $entityId ]
			);
			return false;
		}

		global $wpdb;

		$sameAs   = $this->sanitizeSameAs( $entity->getSameAs() );
		$metadata = array_merge(
			$existing->getProperties(),
			$entity->getProperties()
		);

		/* alpha27: the schema id is changed only by setSchemaId(). */
		if ( $this->hasSchemaId( $existing->getProperties() ) ) {
			$metadata[ self::SCHEMA_ID_KEY ] = $existing->getProperties()[ self::SCHEMA_ID_KEY ];
		}

		/*
		 * update() is the editor path (EntityEditPage): a changed
		 * description / same_as becomes manual and is then kept on
		 * re-detection; a field emptied by the editor goes back to the
		 * dictionary (it is filled again on the next post update).
		 */
		if ( trim( (string) $entity->getDescription() ) !== trim( (string) $existing->getDescription() ) ) {
			$metadata[ self::DESCRIPTION_SOURCE_KEY ] = '' !== trim( (string) $entity->getDescription() )
				? self::SOURCE_MANUAL
				: self::SOURCE_DICTIONARY;
		}
		if ( $sameAs !== $this->sanitizeSameAs( $existing->getSameAs() ) ) {
			$metadata[ self::SAME_AS_SOURCE_KEY ] = [] !== $sameAs
				? self::SOURCE_MANUAL
				: self::SOURCE_DICTIONARY;
		}

		$data = [
			'name'        => $entity->getName(),
			'slug'        => $entity->getSlug(),
			'description' => $entity->getDescription(),
			'same_as'     => $this->encodeJson( $sameAs ),
			'metadata'    => $this->encodeJson( $metadata ),
			'updated_at'  => current_time( 'mysql' ),
		];

		$result = $wpdb->update(
			$this->getTable(),
			$data,
			[ 'id' => $entityId ],
			array_fill( 0, count( $data ), '%s' ),
			[ '%d' ]
		);

		if ( false === $result ) {
			Logger::error(
				'Update failed: database update error',
				[ 'entity_id' => $entityId ]
			);
			return false;
		}

		$entity->setSameAs( $sameAs );
		$entity->setProperties( $metadata );

		Logger::debug(
			'Entity attributes updated',
			[
				'entity_id'   => $entityId,
				'entity_type' => $entity->getType(),
				'entity_name' => $entity->getName(),
			]
		);

		if ( (string) $entity->getDescription() !== (string) $existing->getDescription()
			|| $sameAs !== $this->sanitizeSameAs( $existing->getSameAs() )
		) {
			$this->notifyAttributesChanged( $entityId );
		}

		/**
		 * Fires after an entity is updated via Entity Manager.
		 *
		 * @param Entity $entity Updated entity.
		 */
		do_action( 'aeg_entity_updated', $entity );

		return true;
	}

	/**
	 * Update entity lifecycle status.
	 *
	 * @param int    $id     Entity ID.
	 * @param string $status Lifecycle status.
	 *
	 * @return bool Success.
	 */
	public function setStatus( int $id, string $status ): bool
	{
		global $wpdb;

		if ( ! in_array( $status, self::STATUSES, true ) ) {
			Logger::error(
				'Invalid entity status',
				[
					'entity_id' => $id,
					'status'    => $status,
				]
			);
			return false;
		}

		$result = $wpdb->update(
			$this->getTable(),
			[
				'status'     => $status,
				'updated_at' => current_time( 'mysql' ),
			],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		return false !== $result;
	}

	/**
	 * Rename an entity in place (alpha26): the main name of its Site
	 * Dictionary entry changed. id, links, relations, manual description /
	 * same_as and the editor's roles in posts (keyed by id) are kept; name,
	 * normalized_name and slug follow the new name. Refused for a merged
	 * entity, an empty name, or when another entity already has the new
	 * identity (the caller merges instead — ENTITY-MANAGER-DESIGN §11.2.1).
	 * Linked posts get their graph / schema rebuilt
	 * (aeg_entity_attributes_changed).
	 *
	 * @param int    $id   Entity ID.
	 * @param string $name New name.
	 *
	 * @return bool Success.
	 */
	public function rename( int $id, string $name ): bool
	{
		global $wpdb;

		$name    = trim( $name );
		$current = $this->findById( $id );

		if ( null === $current || '' === $name || 'merged' === $current->getStatus() ) {
			return false;
		}

		$probe      = new Entity( $current->getType(), $name );
		$normalized = $probe->getNormalizedName();

		if ( '' === $normalized ) {
			return false;
		}

		$other = $this->findByIdentity( $normalized, $current->getType() );

		if ( null !== $other && $other->getId() !== $id ) {
			return false;
		}

		$result = $wpdb->update(
			$this->getTable(),
			[
				'name'            => $name,
				'normalized_name' => $normalized,
				'slug'            => $probe->getSlug(),
				'updated_at'      => current_time( 'mysql' ),
			],
			[ 'id' => $id ],
			[ '%s', '%s', '%s', '%s' ],
			[ '%d' ]
		);

		if ( false === $result ) {
			Logger::error(
				'Entity rename failed',
				[
					'entity_id' => $id,
					'new_name'  => $name,
					'error'     => $wpdb->last_error,
				]
			);
			return false;
		}

		Logger::info(
			'Entity renamed (Site Dictionary)',
			[
				'entity_id' => $id,
				'old_name'  => $current->getName(),
				'new_name'  => $name,
			]
		);

		$this->notifyAttributesChanged( $id );

		return true;
	}

	/**
	 * Entity of a Site Dictionary entry (same identity: type + normalized
	 * canonical name), or null when it was not detected yet or is merged.
	 *
	 * @param string $type      Entity type.
	 * @param string $canonical Canonical name of the dictionary entry.
	 *
	 * @return Entity|null
	 */
	public function findForDictionaryEntry( string $type, string $canonical ): ?Entity
	{
		$canonical = trim( $canonical );
		if ( '' === $canonical ) {
			return null;
		}

		$normalized = ( new Entity( $type, $canonical ) )->getNormalizedName();
		if ( '' === $normalized ) {
			return null;
		}

		$entity = $this->findByIdentity( $normalized, $type );

		return ( null !== $entity && 'merged' !== $entity->getStatus() ) ? $entity : null;
	}

	/**
	 * Apply the "page about this entity" of a Site Dictionary entry to its
	 * entity at once (alpha27, variant Г): metadata page_url → Schema url.
	 * Detection keeps it in step later (detectors always pass page_url).
	 *
	 * @param string $type      Entity type.
	 * @param string $canonical Canonical name of the dictionary entry.
	 * @param string $pageUrl   Page URL ('' = none).
	 *
	 * @return bool True when the entity changed (its posts are rebuilt).
	 */
	public function syncPageUrl( string $type, string $canonical, string $pageUrl ): bool
	{
		return [] !== $this->syncDictionaryFields( $type, $canonical, [ self::PAGE_URL_KEY => $pageUrl ] );
	}

	/**
	 * Apply fields of a Site Dictionary entry to its entity at once
	 * (alpha27 page_url; alpha28 also schema_extra — the additional
	 * markup): the posts with the entity are rebuilt, detection keeps the
	 * fields in step later (detectors always pass them).
	 *
	 * @param string               $type      Entity type.
	 * @param string               $canonical Canonical name of the dictionary entry.
	 * @param array<string, mixed> $fields    Metadata key => value ('' / [] = none).
	 *
	 * @return string[] Keys that changed (empty: nothing to do or no entity).
	 */
	public function syncDictionaryFields( string $type, string $canonical, array $fields ): array
	{
		global $wpdb;

		$entity = $this->findForDictionaryEntry( $type, $canonical );
		if ( null === $entity || [] === $fields ) {
			return [];
		}

		$metadata = $entity->getProperties();
		$changed  = [];
		foreach ( $fields as $key => $value ) {
			$current = $metadata[ $key ] ?? ( is_array( $value ) ? [] : '' );
			if ( $current === $value ) {
				continue;
			}
			$metadata[ $key ] = $value;
			$changed[]        = (string) $key;
		}

		if ( [] === $changed ) {
			return [];
		}

		$entityId = (int) $entity->getId();

		$result = $wpdb->update(
			$this->getTable(),
			[
				'metadata'   => $this->encodeJson( $metadata ),
				'updated_at' => current_time( 'mysql' ),
			],
			[ 'id' => $entityId ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		if ( false === $result ) {
			Logger::error(
				'Dictionary fields sync failed',
				[
					'entity_id' => $entityId,
					'fields'    => $changed,
					'error'     => $wpdb->last_error,
				]
			);
			return [];
		}

		Logger::info(
			'Entity fields changed (Site Dictionary)',
			[
				'entity_id' => $entityId,
				'fields'    => $changed,
			]
		);

		$this->notifyAttributesChanged( $entityId );

		return $changed;
	}

	/**
	 * Change the schema id of an entity (entity screen, alpha27).
	 *
	 * The @id {home}/#entity-{schema id} changes on every page that shows
	 * the entity; every cached graph / JSON-LD is rebuilt.
	 *
	 * @param int    $id       Entity ID.
	 * @param string $schemaId New schema id (cleaned here).
	 *
	 * @return string '' on success (or no change); error code otherwise:
	 *                'unavailable' | 'not_found' | 'invalid' | 'taken' | 'db_error'.
	 */
	public function setSchemaId( int $id, string $schemaId ): string
	{
		global $wpdb;

		if ( ! class_exists( SchemaIdentifier::class ) ) {
			return 'unavailable';
		}

		$current = $this->findById( $id );
		if ( null === $current ) {
			return 'not_found';
		}

		$schemaId = SchemaIdentifier::clean( $schemaId );
		if ( ! SchemaIdentifier::isValid( $schemaId ) ) {
			return 'invalid';
		}

		$metadata = $current->getProperties();
		$previous = (string) ( $metadata[ self::SCHEMA_ID_KEY ] ?? '' );
		if ( $previous === $schemaId ) {
			return '';
		}

		if ( $this->schemaIdTaken( $schemaId, $id ) ) {
			return 'taken';
		}

		$metadata[ self::SCHEMA_ID_KEY ] = $schemaId;

		$result = $wpdb->update(
			$this->getTable(),
			[
				'metadata'   => $this->encodeJson( $metadata ),
				'updated_at' => current_time( 'mysql' ),
			],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		if ( false === $result ) {
			Logger::error(
				'Schema id change failed',
				[
					'entity_id' => $id,
					'error'     => $wpdb->last_error,
				]
			);
			return 'db_error';
		}

		Logger::info(
			'Entity schema id changed',
			[
				'entity_id' => $id,
				'old'       => $previous,
				'new'       => $schemaId,
			]
		);

		$this->notifyAttributesChanged( $id );
		if ( class_exists( SiteIdentity::class ) ) {
			// Other entities' pages may reference it (containedInPlace, affiliation).
			SiteIdentity::bumpRevision();
		}

		return '';
	}

	/**
	 * Give every stored entity without a schema id its schema id
	 * (one-time migration, alpha27). Oldest first, active before merged /
	 * deprecated, so the plain variant goes to the entity in use.
	 *
	 * @return int Number of entities that got a schema id.
	 */
	public function assignMissingSchemaIds(): int
	{
		global $wpdb;

		if ( ! class_exists( SchemaIdentifier::class ) ) {
			return 0;
		}

		$rows = $wpdb->get_results(
			"SELECT id, entity_type, name, metadata FROM {$this->getTable()}
			ORDER BY CASE WHEN status IN ('merged', 'deprecated') THEN 1 ELSE 0 END, id ASC",
			ARRAY_A
		);

		if ( ! is_array( $rows ) || [] === $rows ) {
			return 0;
		}

		/* Ids already in use, then the missing ones in order. */
		$taken   = [];
		$pending = [];
		foreach ( $rows as $row ) {
			$metadata = $this->decodeJson( $row['metadata'] ?? null );
			$schemaId = (string) ( $metadata[ self::SCHEMA_ID_KEY ] ?? '' );
			if ( '' !== $schemaId && SchemaIdentifier::isValid( $schemaId ) ) {
				$taken[ $schemaId ] = true;
			} else {
				$pending[] = $row;
			}
		}

		$assigned = 0;
		foreach ( $pending as $row ) {
			$id  = (int) $row['id'];
			$raw = (string) ( $row['metadata'] ?? '' );

			/* Unreadable metadata is left alone rather than overwritten. */
			$metadata = $this->decodeJson( $raw );
			if ( [] === $metadata && '' !== trim( $raw ) && ! in_array( trim( $raw ), [ '[]', '{}', 'null' ], true ) ) {
				continue;
			}

			$schemaId = SchemaIdentifier::unique(
				SchemaIdentifier::propose( (string) $row['entity_type'], (string) $row['name'], $metadata ),
				static fn( string $candidate ): bool => isset( $taken[ $candidate ] )
			);

			$metadata[ self::SCHEMA_ID_KEY ] = $schemaId;

			$result = $wpdb->update(
				$this->getTable(),
				[ 'metadata' => $this->encodeJson( $metadata ) ],
				[ 'id' => $id ],
				[ '%s' ],
				[ '%d' ]
			);

			if ( false !== $result ) {
				$taken[ $schemaId ] = true;
				++$assigned;
			}
		}

		Logger::info(
			'Schema ids assigned to stored entities',
			[
				'assigned' => $assigned,
				'total'    => count( $rows ),
			]
		);

		return $assigned;
	}

	/**
	 * Run the schema id migration once (admin_init, alpha27). Every cached
	 * graph / JSON-LD is then rebuilt with the new @id.
	 *
	 * @return void
	 */
	public static function maybeAssignSchemaIds(): void
	{
		if ( (int) get_option( self::SCHEMA_IDS_OPTION, 0 ) >= self::SCHEMA_IDS_VERSION ) {
			return;
		}

		// Marked first: a second admin request at the same time does not run it again.
		update_option( self::SCHEMA_IDS_OPTION, self::SCHEMA_IDS_VERSION, true );

		( new self() )->assignMissingSchemaIds();

		if ( class_exists( SiteIdentity::class ) ) {
			SiteIdentity::bumpRevision();
		}
	}

	/**
	 * Merge source entity into canonical entity.
	 *
	 * @param int $sourceId    Source entity ID.
	 * @param int $canonicalId Canonical entity ID.
	 *
	 * @return bool Success.
	 */
	public function merge( int $sourceId, int $canonicalId ): bool
	{
		global $wpdb;

		if ( $sourceId === $canonicalId ) {
			Logger::error(
				'Merge rejected: source equals canonical',
				[ 'entity_id' => $sourceId ]
			);
			return false;
		}

		$source = $this->findById( $sourceId );
		if ( ! $source ) {
			Logger::error(
				'Merge failed: source entity not found',
				[ 'source_id' => $sourceId ]
			);
			return false;
		}

		$canonical = $this->resolveCanonical( $canonicalId );
		if ( ! $canonical ) {
			Logger::error(
				'Merge failed: canonical entity not found',
				[ 'canonical_id' => $canonicalId ]
			);
			return false;
		}

		if ( (int) $canonical->getId() === $sourceId ) {
			Logger::error(
				'Merge rejected: cycle detected',
				[
					'source_id'    => $sourceId,
					'canonical_id' => $canonicalId,
				]
			);
			return false;
		}

		$result = $wpdb->update(
			$this->getTable(),
			[
				'status'                => 'merged',
				'merged_into_entity_id' => $canonical->getId(),
				'updated_at'            => current_time( 'mysql' ),
			],
			[ 'id' => $sourceId ],
			[ '%s', '%d', '%s' ],
			[ '%d' ]
		);

		if ( false === $result ) {
			Logger::error(
				'Merge failed: database update error',
				[
					'source_id'    => $sourceId,
					'canonical_id' => $canonical->getId(),
				]
			);
			return false;
		}

		$properties = $canonical->getProperties();
		$mergedFrom = $properties['merged_from'] ?? [];

		if ( ! in_array( $sourceId, $mergedFrom, true ) ) {
			$mergedFrom[] = $sourceId;
		}

		$properties['merged_from'] = $mergedFrom;

		$wpdb->update(
			$this->getTable(),
			[
				'metadata'   => $this->encodeJson( $properties ),
				'updated_at' => current_time( 'mysql' ),
			],
			[ 'id' => $canonical->getId() ],
			[ '%s', '%s' ],
			[ '%d' ]
		);

		Logger::info(
			'Entity merged',
			[
				'source_id'    => $sourceId,
				'canonical_id' => $canonical->getId(),
			]
		);

		/**
		 * Fires after an entity merge.
		 *
		 * @param int $sourceId    Source entity ID.
		 * @param int $canonicalId Canonical entity ID.
		 */
		do_action( 'aeg_entity_merged', $sourceId, (int) $canonical->getId() );

		return true;
	}

	/**
	 * Resolve entity to its canonical entity.
	 *
	 * @param int $id Entity ID.
	 *
	 * @return Entity|null Canonical entity.
	 */
	public function resolveCanonical( int $id ): ?Entity
	{
		global $wpdb;

		$currentId = $id;
		$visited   = [];

		for ( $depth = 0; $depth < self::MAX_MERGE_DEPTH; $depth++ ) {
			if ( in_array( $currentId, $visited, true ) ) {
				Logger::error(
					'Merge cycle detected',
					[
						'entity_id' => $id,
						'cycle_at'  => $currentId,
					]
				);
				return null;
			}

			$visited[] = $currentId;

			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, status, merged_into_entity_id
					FROM {$this->getTable()}
					WHERE id = %d LIMIT 1",
					$currentId
				),
				ARRAY_A
			);

			if ( ! $row ) {
				return null;
			}

			if ( 'merged' !== $row['status'] || empty( $row['merged_into_entity_id'] ) ) {
				return $this->findById( $currentId );
			}

			$currentId = (int) $row['merged_into_entity_id'];
		}

		Logger::error(
			'Merge chain too deep',
			[
				'entity_id' => $id,
				'depth'     => self::MAX_MERGE_DEPTH,
			]
		);

		return null;
	}

	/**
	 * Get the entities table name with the active prefix.
	 *
	 * @return string
	 */
	private function getTable(): string
	{
		global $wpdb;

		return $wpdb->prefix . 'aeg_entities';
	}

	/**
	 * Insert a new entity record.
	 *
	 * @param Entity        $entity         Entity to insert.
	 * @param string        $normalizedName Normalized name.
	 * @param array<string> $sameAs         Sanitized external identifiers.
	 *
	 * @return int Entity ID.
	 */
	private function insertEntity(
		Entity $entity,
		string $normalizedName,
		array $sameAs
	): int {
		global $wpdb;

		$data = [
			'entity_type'     => $entity->getType(),
			'name'            => $entity->getName(),
			'normalized_name' => $normalizedName,
			'slug'            => $entity->getSlug(),
			'description'     => $entity->getDescription(),
			'same_as'         => $this->encodeJson( $sameAs ),
			'metadata'        => $this->encodeJson( $entity->getProperties() ),
			'status'          => $entity->getStatus(),
			'created_at'      => current_time( 'mysql' ),
			'updated_at'      => current_time( 'mysql' ),
		];

		$wpdb->insert(
			$this->getTable(),
			$data,
			array_fill( 0, count( $data ), '%s' )
		);

		$newId = (int) $wpdb->insert_id;

		$entity->setId( $newId );

		Logger::debug(
			'Entity created',
			[
				'entity_id'   => $newId,
				'entity_type' => $entity->getType(),
				'entity_name' => $entity->getName(),
			]
		);

		/**
		 * Fires after an entity is saved (created).
		 *
		 * @param Entity $entity Saved entity.
		 */
		do_action( 'aeg_entity_saved', $entity );

		return $newId;
	}

	/**
	 * Hydrate a domain Entity from a database row.
	 *
	 * @param array<string,mixed> $row Database row.
	 *
	 * @return Entity
	 */
	private function hydrateEntity( array $row ): Entity
	{
		$entity = new Entity(
			(string) $row['entity_type'],
			(string) $row['name'],
			isset( $row['description'] ) ? (string) $row['description'] : null,
			$this->decodeJson( $row['same_as'] ?? null ),
			(string) ( $row['status'] ?? 'detected' ),
			1.0,
			'manual',
			$this->decodeJson( $row['metadata'] ?? null )
		);

		$entity->setId( (int) $row['id'] );

		return $entity;
	}

	/**
	 * Announce that the description / same_as of an entity changed, with
	 * the posts that show it: every Publication Graph and rendered JSON-LD
	 * holding the entity is then stale, not only the post being saved
	 * (listeners: GraphIntegration, SchemaProjectionCache; events-only
	 * coupling, SCHEMA-ENGINE-DESIGN §3.6).
	 *
	 * @param int $entityId Entity ID.
	 *
	 * @return void
	 */
	private function notifyAttributesChanged( int $entityId ): void
	{
		if ( $entityId < 1 || ! class_exists( EntityLinkRepository::class ) ) {
			return;
		}

		$postIds = [];
		foreach ( ( new EntityLinkRepository() )->findByEntity( $entityId ) as $link ) {
			$postId = (int) ( $link['post_id'] ?? 0 );
			if ( $postId > 0 ) {
				$postIds[ $postId ] = $postId;
			}
		}

		/**
		 * Fires when the description or same_as of an entity changed.
		 *
		 * @param int   $entityId Entity ID.
		 * @param int[] $postIds  Posts linked to the entity.
		 */
		do_action( 'aeg_entity_attributes_changed', $entityId, array_values( $postIds ) );
	}

	/**
	 * Sanitize same_as list: keep valid absolute URLs only.
	 *
	 * @param array<mixed> $urls Raw URLs.
	 *
	 * @return array<string> Valid URLs.
	 */
	private function sanitizeSameAs( array $urls ): array
	{
		return array_values(
			array_unique(
				array_filter(
					$urls,
					static function ( $url ): bool {
						return is_string( $url )
							&& false !== filter_var( $url, FILTER_VALIDATE_URL );
					}
				)
			)
		);
	}

	/**
	 * Encode value to JSON for LONGTEXT storage.
	 *
	 * @param mixed $value Value to encode.
	 *
	 * @return string JSON string.
	 */
	private function encodeJson( $value ): string
	{
		return (string) wp_json_encode(
			$value,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * Decode JSON from LONGTEXT storage.
	 *
	 * @param string|null $raw Raw JSON.
	 *
	 * @return array<mixed> Decoded array.
	 */
	private function decodeJson( ?string $raw ): array
	{
		if ( null === $raw || '' === $raw ) {
			return [];
		}

		$decoded = json_decode( $raw, true );

		return is_array( $decoded ) ? $decoded : [];
	}
} 