<?php
/**
 * Provenance value object (GRAPH-BUILDER-DESIGN §5.1).
 *
 * Reserved sources:
 *   - {DetectorName}    (e.g. "PersonDetector", "OrganizationDetector")
 *   - manual
 *   - wordpress_core
 *   - site_config
 *   - rule:{rule_id}    (use Provenance::ruleSource($id))
 *   - merge_carryover   (reserved; auto-assignment deferred in v1
 *                        because M6.3 storage does not mark
 *                        carried-over rows; manual use allowed)
 *
 * AFES: every node and every edge carries provenance.
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */

declare(strict_types=1);

namespace AEG\Graph;

final class Provenance
{
    public const SOURCE_MANUAL          = 'manual';
    public const SOURCE_WORDPRESS_CORE  = 'wordpress_core';
    public const SOURCE_SITE_CONFIG     = 'site_config';
    public const SOURCE_MERGE_CARRYOVER = 'merge_carryover';

    private const RESERVED_SOURCES = [
        self::SOURCE_MANUAL,
        self::SOURCE_WORDPRESS_CORE,
        self::SOURCE_SITE_CONFIG,
        self::SOURCE_MERGE_CARRYOVER,
    ];

    public readonly string  $source;
    public readonly ?string $detected_by;
    public readonly ?int    $verified_by;
    public readonly ?string $verified_at;

    public function __construct(
        string  $source,
        ?string $detected_by = null,
        ?int    $verified_by = null,
        ?string $verified_at = null
    ) {
        if (trim($source) === '') {
            throw new \InvalidArgumentException(
                'Provenance::source must be a non-empty string.'
            );
        }
        $this->source       = $source;
        $this->detected_by  = $detected_by;
        $this->verified_by  = $verified_by;
        $this->verified_at  = $verified_at;
    }

    /**
     * Build a rule-based provenance source identifier.
     */
    public static function ruleSource(string $rule_id): string
    {
        return 'rule:' . $rule_id;
    }

    public static function isReservedSource(string $source): bool
    {
        return in_array($source, self::RESERVED_SOURCES, true);
    }

    /**
     * Serialisation to internal array representation (snake_case keys,
     * per ARCHITECTURE §3.13).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source'      => $this->source,
            'detected_by' => $this->detected_by,
            'verified_by' => $this->verified_by,
            'verified_at' => $this->verified_at,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['source'] ?? ''),
            isset($data['detected_by']) ? (string) $data['detected_by'] : null,
            isset($data['verified_by']) ? (int) $data['verified_by'] : null,
            isset($data['verified_at']) ? (string) $data['verified_at'] : null
        );
    }
}