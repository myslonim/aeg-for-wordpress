<?php
declare(strict_types=1);
namespace AEG\Repair\Strategies;
use AEG\Repair\RepairInstruction;
use AEG\Repair\RepairResult;
use AEG\Repair\RepairStrategyInterface;
use AEG\Support\Logger;
use AEG\Validator\RuleRegistry;
abstract class AssistedStrategy implements RepairStrategyInterface
{
    public function supports(string $ruleId): bool {
        $def = RuleRegistry::get($ruleId);
        return null !== $def && 'assisted' === ($def->repairClass ?? '');
    }
    public function propose(array $diagnostic, array $context): RepairInstruction {
        $ruleId = (string) ($diagnostic['rule_id'] ?? '');
        $def = RuleRegistry::get($ruleId);
        $action = null !== $def ? (string) ($def->repairAction ?? '') : '';
        return new RepairInstruction($ruleId, RepairInstruction::CLASS_ASSISTED, $action, $this->buildPreview($diagnostic, $context), $context, true, (string) ($context['post_id'] ?? ''));
    }
    public function apply(RepairInstruction $instruction): RepairResult {
        try {
            $evidence = $this->doApply($instruction);
            Logger::info('Repair applied (assisted).', ['context' => 'repair_engine', 'rule_id' => $instruction->ruleId, 'post_id' => $instruction->postId, 'user_id' => function_exists('get_current_user_id') ? get_current_user_id() : 0]);
            return new RepairResult($instruction->ruleId, RepairResult::STATUS_APPLIED, __('Repair applied successfully.', 'aeg-ai-entity-graph'), $evidence);
        } catch (\Throwable $e) {
            Logger::error('Repair failed (assisted): ' . $e->getMessage(), ['context' => 'repair_engine', 'rule_id' => $instruction->ruleId, 'post_id' => $instruction->postId]);
            return new RepairResult($instruction->ruleId, RepairResult::STATUS_FAILED, __('Repair failed:', 'aeg-ai-entity-graph') . ' ' . $e->getMessage());
        }
    }
    abstract protected function buildPreview(array $diagnostic, array $context): string;
    abstract protected function doApply(RepairInstruction $instruction): array;
} 