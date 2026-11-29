<?php
/**
 * Controlled dictionary of edge types (GRAPH-BUILDER-DESIGN §3.4).
 *
 * Groups:
 *   attribution: about, mentions, mainEntity
 *   system:      author, publisher, isPartOf, category, tag
 *   semantic:    worksFor, relatedTo, locatedIn  (v1 subset
 *                of wp_aeg_relations dictionary)
 *   inferred:    spatialCoverage (produced by inference rules v1)
 *
 * Notes:
 *   - `mainEntity` is registered but NOT auto-produced by Graph
 *     Builder v1; deferred to M8 Schema mapping policy
 *     (see §3.4 of the normative document).
 *   - `semantic` group is a strict subset of the relation_type
 *     dictionary defined in ENTITY-STORAGE-DESIGN §4.
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */

declare(strict_types=1);

namespace AEG\Graph;

final class EdgeType
{
    // Attribution
    public const ABOUT       = 'about';
    public const MENTIONS    = 'mentions';
    public const MAIN_ENTITY = 'mainEntity';

    // System
    public const AUTHOR    = 'author';
    public const PUBLISHER = 'publisher';
    public const IS_PART_OF = 'isPartOf';
    public const CATEGORY  = 'category';
    public const TAG       = 'tag';

    // Semantic (v1 subset of wp_aeg_relations dictionary)
    public const WORKS_FOR  = 'worksFor';
    public const RELATED_TO = 'relatedTo';
    public const LOCATED_IN = 'locatedIn';

    // Inferred
    public const SPATIAL_COVERAGE = 'spatialCoverage';

    /**
     * @var string[]
     */
    private const ALL = [
        // attribution
        self::ABOUT,
        self::MENTIONS,
        self::MAIN_ENTITY,
        // system
        self::AUTHOR,
        self::PUBLISHER,
        self::IS_PART_OF,
        self::CATEGORY,
        self::TAG,
        // semantic
        self::WORKS_FOR,
        self::RELATED_TO,
        self::LOCATED_IN,
        // inferred
        self::SPATIAL_COVERAGE,
    ];

    /**
     * @var string[]
     */
    private const SEMANTIC_V1 = [
        self::WORKS_FOR,
        self::RELATED_TO,
        self::LOCATED_IN,
    ];

    private function __construct() {}

    public static function isValid(string $type): bool
    {
        return in_array($type, self::ALL, true);
    }

    /**
     * @return string[]
     */
    public static function all(): array
    {
        return self::ALL;
    }

    /**
     * v1 semantic subset (values that may appear as relation_type
     * in wp_aeg_relations and are carried into the graph).
     *
     * @return string[]
     */
    public static function semantic(): array
    {
        return self::SEMANTIC_V1;
    }

    public static function isSemantic(string $type): bool
    {
        return in_array($type, self::SEMANTIC_V1, true);
    }
} 