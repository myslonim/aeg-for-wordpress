<?php
/**
 * AEG Validator Score (value object, M9.4).
 *
 * Holds per-dimension scores (0–100), the Overall score
 * (AEG-ENGINE-SPECIFICATION §5.2; weights default 1.0 in v1) and the
 * ai_ready flag (§5.4: Overall >= 80 AND count(ERROR) == 0).
 *
 * @package AEG\Validator
 * @since   1.0.0-alpha11
 */

declare(strict_types=1);

namespace AEG\Validator;

final class ValidatorScore
{
	/**
	 * @param array<string, int> $dimensions Dimension → score (0–100).
	 * @param int                $overall    Overall score (0–100).
	 * @param bool               $aiReady    SPEC §5.4 flag.
	 * @param int                $errors     ERROR diagnostic count.
	 * @param int                $warnings   WARNING diagnostic count.
	 * @param int                $notices    NOTICE diagnostic count.
	 */
	public function __construct(
		public readonly array $dimensions,
		public readonly int $overall,
		public readonly bool $aiReady,
		public readonly int $errors,
		public readonly int $warnings,
		public readonly int $notices
	) {
	}
} 