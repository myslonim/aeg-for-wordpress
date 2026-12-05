<?php
/**
 * Default strategy for the manual repair class (M10.4).
 *
 * Returns only the instruction (Repair Action text from the registry);
 * never applies — executable=false.
 *
 * M10.4.2: apply() distinguishes "manual by design" (Repair Class =
 * manual) from "assisted/auto but no automated strategy registered
 * yet" (registry fallback). The fallback message states explicitly
 * that no automated strategy exists, so the toast does not mask the
 * degradation as intentional manual repair.
 *
 * @package AEG\Repair\Strategies
 * @since   1.0.0-alpha14
 */

declare(strict_types=1);

namespace AEG\Repair\Strategies;

use AEG\Repair\RepairInstruction;
use AEG\Repair\RepairResult;
use AEG\Repair\RepairStrategyInterface;
use AEG\Validator\RuleRegistry;

final class ManualStrategy implements RepairStrategyInterface
{
	/**
	 * Whether this strategy handles the given rule.
	 *
	 * Catches every rule with Repair Class = manual. Explicit
	 * registration is not required: RepairStrategyRegistry also uses
	 * this class as the fallback for rules without a dedicated
	 * strategy (those are handled in apply() via the honesty message).
	 *
	 * @param string $ruleId Rule ID.
	 *
	 * @return bool
	 */
	public function supports(string $ruleId): bool
	{
		$definition = RuleRegistry::get($ruleId);
		return null !== $definition && 'manual' === ($definition->repairClass ?? '');
	}

	/**
	 * Build a proposal (instruction) from a diagnostic record.
	 *
	 * @param array<string, mixed> $diagnostic Diagnostic record.
	 * @param array<string, mixed> $context    Execution context (post_id, …).
	 *
	 * @return RepairInstruction
	 */
	public function propose(array $diagnostic, array $context): RepairInstruction
	{
		$ruleId     = (string) ($diagnostic['rule_id'] ?? '');
		$definition = RuleRegistry::get($ruleId);
		$action     = null !== $definition ? (string) ($definition->repairAction ?? '') : '';

		return new RepairInstruction(
			$ruleId,
			RepairInstruction::CLASS_MANUAL,
			$action,
			'',
			$context,
			false,
			(string) ($context['post_id'] ?? '')
		);
	}

	/**
	 * Apply the instruction.
	 *
	 * Manual class is never auto-applied. M10.4.2 honesty: when the
	 * rule's Repair Class is assisted/auto but no automated strategy
	 * is registered (registry fallback path), the message says so
	 * explicitly instead of pretending the rule is manual by design.
	 *
	 * @param RepairInstruction $instruction Instruction.
	 *
	 * @return RepairResult
	 */
	public function apply(RepairInstruction $instruction): RepairResult
	{
		$definition = RuleRegistry::get($instruction->ruleId);
		$ruleClass  = null !== $definition ? $definition->repairClass : 'manual';

		$message = ('manual' === $ruleClass)
			? __('Manual repair required:', 'aeg-ai-entity-graph') . ' ' . $instruction->description
			: sprintf(/* translators: %s: repair class of the rule. */ __('Automated repair is not available yet (Repair Class: %s); follow the instruction:', 'aeg-ai-entity-graph'), $ruleClass) . ' ' . $instruction->description;

		return new RepairResult(
			$instruction->ruleId,
			RepairResult::STATUS_MANUAL_REQUIRED,
			$message,
			['description' => $instruction->description]
		);
	}
} 