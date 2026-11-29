<?php
/**
 * AEG Score Calculator (M9.4, SPEC §5.2 / §5.4).
 *
 * Dimension score = 100 − Σ penalties (ERROR −25, WARNING −10),
 * floored at 0. Diagnostics with dimension 'n/a' (aggregator meta
 * notices) are excluded from dimension scoring but remain in the
 * severity counters.
 *
 * alpha26: NOTICE does not affect the Score (AEG-RULES: «информационное
 * сообщение; не влияет на Score и релиз»; SPEC §2.3: informational).
 * Until alpha25 it cost −2 and also created a dimension of its own,
 * so a notice-only dimension (98) could even raise the Overall mean.
 * Now a NOTICE is only counted: it adds no penalty and no dimension.
 * Overall = Σ(dimension × weight) / Σ weight with all weights = 1.0
 * (v1; profiles per SPEC Part VII are future). A report without
 * scored dimensions yields Overall 100.
 * ai_ready = (Overall >= 80) AND (errors == 0) (§5.4).
 *
 * @package AEG\Validator
 * @since   1.0.0-alpha11
 */

declare(strict_types=1);

namespace AEG\Validator;

final class ScoreCalculator
{
	/**
	 * Penalties per severity (v1). Only these severities are scored;
	 * NOTICE (and any other value) is counted, never scored.
	 */
	private const PENALTY = [
		'ERROR'   => 25,
		'WARNING' => 10,
	];

	/** ai_ready threshold (SPEC §5.4). */
	private const AI_READY_THRESHOLD = 80;

	/**
	 * Compute the score for a single report.
	 *
	 * @param ValidatorReport $report Report.
	 *
	 * @return ValidatorScore
	 */
	public static function forReport(ValidatorReport $report): ValidatorScore
	{
		$penalties = [];
		$errors    = 0;
		$warnings  = 0;
		$notices   = 0;

		foreach ($report->diagnostics as $diagnostic) {
			switch ($diagnostic['severity']) {
				case 'ERROR':
					$errors++;
					break;
				case 'WARNING':
					$warnings++;
					break;
				default:
					$notices++;
					break;
			}
			if ('n/a' === $diagnostic['dimension']) {
				continue;
			}
			// Informational severities: counted above, no penalty, no dimension.
			if (! isset(self::PENALTY[$diagnostic['severity']])) {
				continue;
			}
			$dimension = $diagnostic['dimension'];
			$penalties[$dimension] = ($penalties[$dimension] ?? 0)
				+ self::PENALTY[$diagnostic['severity']];
		}

		$dimensions = [];
		foreach ($penalties as $dimension => $penalty) {
			$dimensions[$dimension] = max(0, 100 - $penalty);
		}

		if ($dimensions === []) {
			$overall = 100;
		} else {
			$overall = (int) round(array_sum($dimensions) / count($dimensions));
		}

		$aiReady = ($overall >= self::AI_READY_THRESHOLD) && (0 === $errors);

		return new ValidatorScore($dimensions, $overall, $aiReady, $errors, $warnings, $notices);
	}
} 