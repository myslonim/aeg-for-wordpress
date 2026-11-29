<?php
/**
 * AEG Validator Report (aggregate diagnostic container, M9.3).
 *
 * Holds normalized Diagnostic records (AEG-ENGINE-SPECIFICATION §8.2)
 * produced by ReportAggregator from the three validator families
 * (RuleRunner asset results, GraphValidator issues, SchemaValidator
 * issues). Presentation-only consumers: templates/validator-report.php.
 *
 * M10.5-UI: additionally stores the list of passed rules (tech leg)
 * for the "what was checked" tranche: rule_id, dimension, evidence.
 *
 * @package AEG\Validator
 * @since   1.0.0-alpha11
 */

declare(strict_types=1);

namespace AEG\Validator;

final class ValidatorReport
{
	/** @var int Validated post ID. */
	public int $postId = 0;

	/** @var string UTC generation timestamp (ISO 8601). */
	public string $generatedAt = '';

	/** @var int Count of PASS results (tech leg). */
	public int $passedCount = 0;

	/**
	 * Normalized diagnostics.
	 *
	 * @var array<int, array{rule_id: string, severity: string, dimension: string, message: string, source: string, ref: string|null}>
	 */
	public array $diagnostics = [];

	/**
	 * Passed rules collected during aggregation ("what was checked"
	 * tranche, M10.5-UI). Tech leg PASS results only.
	 *
	 * @var array<int, array{rule_id: string, dimension: string, evidence: string}>
	 */
	private array $passedRules = [];

	/**
	 * Append a normalized diagnostic record.
	 *
	 * @param array{rule_id: string, severity: string, dimension: string, message: string, source: string, ref: string|null} $diagnostic Record.
	 *
	 * @return void
	 */
	public function add(array $diagnostic): void
	{
		$this->diagnostics[] = $diagnostic;
	}

	/**
	 * Record a passed rule for the "what was checked" UI tranche.
	 *
	 * @param string $ruleId    Rule ID.
	 * @param string $dimension Dimension (SPEC §5.1).
	 * @param string $evidence  Validator evidence string.
	 *
	 * @return void
	 */
	public function addPassedRule(string $ruleId, string $dimension, string $evidence): void
	{
		$this->passedRules[] = [
			'rule_id'   => $ruleId,
			'dimension' => $dimension,
			'evidence'  => $evidence,
		];
	}

	/**
	 * Passed rules collected during aggregation.
	 *
	 * @return array<int, array{rule_id: string, dimension: string, evidence: string}>
	 */
	public function getPassedRules(): array
	{
		return $this->passedRules;
	}

	/**
	 * Severity counters over diagnostics.
	 *
	 * @return array{errors: int, warnings: int, notices: int}
	 */
	public function counters(): array
	{
		$counters = [ 'errors' => 0, 'warnings' => 0, 'notices' => 0 ];
		foreach ( $this->diagnostics as $diagnostic ) {
			switch ( $diagnostic['severity'] ) {
				case 'ERROR':
					$counters['errors']++;
					break;
				case 'WARNING':
					$counters['warnings']++;
					break;
				default:
					$counters['notices']++;
			}
		}
		return $counters;
	}

	/**
	 * Whether the report contains at least one ERROR.
	 *
	 * @return bool
	 */
	public function hasErrors(): bool
	{
		return $this->counters()['errors'] > 0;
	}
} 