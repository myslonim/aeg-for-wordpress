<?php
/**
 * Inference rule metadata (GRAPH-BUILDER-DESIGN §7.2).
 *
 * Statuses:
 *   - active:     rule is executed by InferenceEngine;
 *   - registered: rule is documented in the registry but NOT executed
 *                 (activation deferred; e.g. GR-002 requires EventDetector).
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */

declare(strict_types=1);

namespace AEG\Graph;

final class InferenceRule
{
	public const STATUS_ACTIVE     = 'active';
	public const STATUS_REGISTERED = 'registered';

	public readonly string $rule_id;
	public readonly string $output_edge_type;
	public readonly string $status;
	public readonly string $description;

	public function __construct(
		string $rule_id,
		string $output_edge_type,
		string $status,
		string $description = ''
	) {
		if ('' === trim($rule_id)) {
			throw new \InvalidArgumentException('InferenceRule::rule_id must be non-empty.');
		}
		if (!EdgeType::isValid($output_edge_type)) {
			throw new \InvalidArgumentException(
				sprintf('InferenceRule::output_edge_type "%s" is not in the controlled dictionary.', $output_edge_type) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
			);
		}
		if (!in_array($status, [self::STATUS_ACTIVE, self::STATUS_REGISTERED], true)) {
			throw new \InvalidArgumentException(
				sprintf('InferenceRule::status "%s" is not allowed.', $status) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
			);
		}

		$this->rule_id          = $rule_id;
		$this->output_edge_type = $output_edge_type;
		$this->status           = $status;
		$this->description      = $description;
	}

	public function isActive(): bool
	{
		return self::STATUS_ACTIVE === $this->status;
	}
} 