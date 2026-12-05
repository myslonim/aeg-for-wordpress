<?php
/**
 * Publication Graph edge (GRAPH-BUILDER-DESIGN §3.3).
 *
 * Invariants:
 *   - source_id and target_id must be non-empty (node_id format)
 *   - type must belong to the controlled dictionary (EdgeType)
 *   - confidence must be in [0.0, 1.0]
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */

declare(strict_types=1);

namespace AEG\Graph;

final class GraphEdge
{
    public readonly string     $source_id;
    public readonly string     $target_id;
    public readonly string     $type;
    public readonly float      $confidence;
    public readonly Provenance $provenance;

    public function __construct(
        string     $source_id,
        string     $target_id,
        string     $type,
        float      $confidence,
        Provenance $provenance
    ) {
        if (trim($source_id) === '') {
            throw new \InvalidArgumentException('GraphEdge::source_id must be non-empty.');
        }
        if (trim($target_id) === '') {
            throw new \InvalidArgumentException('GraphEdge::target_id must be non-empty.');
        }
        if (!EdgeType::isValid($type)) {
            throw new \InvalidArgumentException(
                sprintf('GraphEdge::type "%s" is not in the controlled dictionary.', $type) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
            );
        }
        if ($confidence < 0.0 || $confidence > 1.0) {
            throw new \InvalidArgumentException(
                'GraphEdge::confidence must be between 0.0 and 1.0.'
            );
        }

        $this->source_id  = $source_id;
        $this->target_id  = $target_id;
        $this->type       = $type;
        $this->confidence = $confidence;
        $this->provenance = $provenance;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source_id'  => $this->source_id,
            'target_id'  => $this->target_id,
            'type'       => $this->type,
            'confidence' => $this->confidence,
            'provenance' => $this->provenance->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['source_id'] ?? ''),
            (string) ($data['target_id'] ?? ''),
            (string) ($data['type'] ?? ''),
            (float)  ($data['confidence'] ?? 0.0),
            Provenance::fromArray((array) ($data['provenance'] ?? []))
        );
    }

    /**
     * Whether this edge is a semantic one (carried from wp_aeg_relations).
     */
    public function isSemantic(): bool
    {
        return EdgeType::isSemantic($this->type);
    }
} 