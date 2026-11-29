<?php
/**
 * Schema validation result (SCHEMA-ENGINE-DESIGN §6, §6.2, M8.6).
 *
 * Immutable-ish collector of validation issues. Severity semantics
 * (§6.2): ERROR — JSON-LD must not be output; WARNING — output with
 * log; NOTICE — output, log only when AEG_DEBUG=true.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaValidationResult
{
	public const SEVERITY_ERROR   = 'error';
	public const SEVERITY_WARNING = 'warning';
	public const SEVERITY_NOTICE  = 'notice';

	/**
	 * @var array<int, array{rule_id: string, severity: string, message: string, context: array<string, mixed>}>
	 */
	private array $issues = [];

	/**
	 * Record a validation issue.
	 *
	 * @param string               $ruleId   Rule id (AEG-SCHEMA-NNN).
	 * @param string               $severity One of SEVERITY_* constants.
	 * @param string               $message  Human-readable message.
	 * @param array<string, mixed> $context  Optional context data.
	 *
	 * @return void
	 */
	public function add(string $ruleId, string $severity, string $message, array $context = []): void
	{
		$this->issues[] = [
			'rule_id'  => $ruleId,
			'severity' => $severity,
			'message'  => $message,
			'context'  => $context,
		];
	}

	/**
	 * All recorded issues.
	 *
	 * @return array<int, array{rule_id: string, severity: string, message: string, context: array<string, mixed>}>
	 */
	public function issues(): array
	{
		return $this->issues;
	}

	/**
	 * Whether any ERROR-severity issue exists (blocks output, §6.2).
	 *
	 * @return bool
	 */
	public function hasErrors(): bool
	{
		foreach ($this->issues as $issue) {
			if ($issue['severity'] === self::SEVERITY_ERROR) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Count issues of a given severity.
	 *
	 * @param string $severity One of SEVERITY_* constants.
	 *
	 * @return int
	 */
	public function countBySeverity(string $severity): int
	{
		$count = 0;
		foreach ($this->issues as $issue) {
			if ($issue['severity'] === $severity) {
				$count++;
			}
		}
		return $count;
	}

	/**
	 * Distinct rule ids present in the result.
	 *
	 * @return string[]
	 */
	public function ruleIds(): array
	{
		$ids = [];
		foreach ($this->issues as $issue) {
			$ids[$issue['rule_id']] = true;
		}
		return array_keys($ids);
	}
} 