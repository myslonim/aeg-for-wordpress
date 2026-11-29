<?php
/**
 * Node categories for Publication Graph.
 *
 * Mandatory separation (GRAPH-BUILDER-DESIGN §3.1):
 * - entity:  semantic entities stored in wp_aeg_entities;
 *            participate in lifecycle/resolve/provenance.
 * - content: structural publication elements (taxonomies);
 *            no lifecycle, no resolve, no detector provenance.
 * - system:  deterministic site/publication context objects;
 *            no lifecycle.
 *
 * Schema Engine (M8) MUST process categories differently.
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */

declare(strict_types=1);

namespace AEG\Graph;

final class NodeCategory
{
    public const ENTITY  = 'entity';
    public const CONTENT = 'content';
    public const SYSTEM  = 'system';

    /**
     * @var string[]
     */
    private const ALL = [
        self::ENTITY,
        self::CONTENT,
        self::SYSTEM,
    ];

    private function __construct() {}

    /**
     * @return string[]
     */
    public static function all(): array
    {
        return self::ALL;
    }

    public static function isValid(string $category): bool
    {
        return in_array($category, self::ALL, true);
    }
} 