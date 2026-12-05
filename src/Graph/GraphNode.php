<?php
/**
 * Publication Graph node (GRAPH-BUILDER-DESIGN §3.2).
 *
 * Invariants:
 *   - category must be one of NodeCategory::*
 *   - type     must belong to the controlled dictionary (NodeType)
 *   - type's category must equal the declared category
 *   - entity nodes MUST carry both status and confidence
 *     (status ∈ {verified, detected}; confidence ∈ [0.0, 1.0])
 *   - content/system nodes MUST NOT carry status or confidence
 *   - confidence for verified entity nodes is expected to be 1.0,
 *     but is not hard-enforced here (M8 decides its use)
 *
 * Node identifiers (node_id format, §3.1):
 *   entity:  "entity:{id}"
 *   content: "term:{taxonomy}:{term_id}"
 *   system:  "post:{id}", "user:{id}", "site:{host}", "publisher:{host}"
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */

declare(strict_types=1);

namespace AEG\Graph;

final class GraphNode
{
	/** Statuses allowed for entity nodes (subset of Entity lifecycle). */
	public const STATUS_VERIFIED = 'verified';
	public const STATUS_DETECTED = 'detected';

	private const ALLOWED_STATUSES = [
		self::STATUS_VERIFIED,
		self::STATUS_DETECTED,
	];

	public readonly string     $node_id;
	public readonly string     $category;
	public readonly string     $type;
	public readonly string     $name;
	public readonly ?string    $status;
	public readonly ?float     $confidence;
	/** @var array<string, mixed> */
	public readonly array      $properties;
	public readonly Provenance $provenance;

	/**
	 * @param array<string, mixed> $properties
	 */
	public function __construct(
		string     $node_id,
		string     $category,
		string     $type,
		string     $name,
		Provenance $provenance,
		?string    $status = null,
		?float     $confidence = null,
		array      $properties = []
	) {
		if (trim($node_id) === '') {
			throw new \InvalidArgumentException('GraphNode::node_id must be non-empty.');
		}
		if (!NodeCategory::isValid($category)) {
			throw new \InvalidArgumentException(
				sprintf('GraphNode::category "%s" is not in the controlled dictionary.', $category) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
			);
		}
		if (!NodeType::isValid($type)) {
			throw new \InvalidArgumentException(
				sprintf('GraphNode::type "%s" is not in the controlled dictionary.', $type) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
			);
		}
		if (NodeType::categoryOf($type) !== $category) {
			throw new \InvalidArgumentException(
				sprintf(
					'GraphNode::type "%s" does not belong to category "%s".',
					$type, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
					$category // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
				)
			);
		}

		if ($category === NodeCategory::ENTITY) {
			// Entity nodes MUST carry both status and confidence
			// (GRAPH-BUILDER-DESIGN §4, §5.2): only verified/detected
			// entities are included in the Publication Graph;
			// confidence is defined for both statuses (verified → 1.0,
			// detected → detector confidence).
			if ($status === null || $confidence === null) {
				throw new \InvalidArgumentException(
					'GraphNode: entity nodes must have both status and confidence.'
				);
			}
			if (!in_array($status, self::ALLOWED_STATUSES, true)) {
				throw new \InvalidArgumentException(
					sprintf('GraphNode::status "%s" is not in the v1 inclusion set.', $status) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
				);
			}
			if ($confidence < 0.0 || $confidence > 1.0) {
				throw new \InvalidArgumentException(
					'GraphNode::confidence must be between 0.0 and 1.0.'
				);
			}
		} else {
			// Non-entity categories (content, system) are excluded from
			// lifecycle — no status, no confidence allowed
			// (GRAPH-BUILDER-DESIGN §3.1).
			if ($status !== null || $confidence !== null) {
				throw new \InvalidArgumentException(
					'GraphNode: status and confidence are allowed only for entity nodes.'
				);
			}
		}

		if (trim($name) === '') {
			throw new \InvalidArgumentException('GraphNode::name must be non-empty.');
		}

		$this->node_id    = $node_id;
		$this->category   = $category;
		$this->type       = $type;
		$this->name       = $name;
		$this->provenance = $provenance;
		$this->status     = $status;
		$this->confidence = $confidence;
		$this->properties = $properties;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'node_id'    => $this->node_id,
			'category'   => $this->category,
			'type'       => $this->type,
			'name'       => $this->name,
			'status'     => $this->status,
			'confidence' => $this->confidence,
			'properties' => $this->properties,
			'provenance' => $this->provenance->toArray(),
		];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		return new self(
			(string) ($data['node_id'] ?? ''),
			(string) ($data['category'] ?? ''),
			(string) ($data['type'] ?? ''),
			(string) ($data['name'] ?? ''),
			Provenance::fromArray((array) ($data['provenance'] ?? [])),
			isset($data['status']) ? (string) $data['status'] : null,
			isset($data['confidence']) ? (float) $data['confidence'] : null,
			(array) ($data['properties'] ?? [])
		);
	}

	public function isEntity(): bool
	{
		return $this->category === NodeCategory::ENTITY;
	}

	public function isContent(): bool
	{
		return $this->category === NodeCategory::CONTENT;
	}

	public function isSystem(): bool
	{
		return $this->category === NodeCategory::SYSTEM;
	}
} 