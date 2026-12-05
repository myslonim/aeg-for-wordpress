<?php
declare(strict_types=1);
namespace AEG\Repair;
use AEG\Support\Logger;
use AEG\Validator\ValidatorReport;
final class RepairEngine
{
    public function proposeForReport(ValidatorReport $report, array $context = []): array
    {
        $instructions = [];
        $context['post_id'] = $context['post_id'] ?? $report->postId;
        foreach ($report->diagnostics as $diagnostic) {
            $ruleId = (string) ($diagnostic['rule_id'] ?? '');
            if ('' === $ruleId || 'meta' === $ruleId) continue;
            $strategy = RepairStrategyRegistry::resolve($ruleId);
            $instructions[] = $strategy->propose($diagnostic, $context);
        }
        return $instructions;
    }
    public function apply(RepairInstruction $instruction): RepairResult
    {
        if (! $instruction->executable) {
            return new RepairResult($instruction->ruleId, RepairResult::STATUS_MANUAL_REQUIRED, __('Manual repair required:', 'aeg-ai-entity-graph') . ' ' . $instruction->description);
        }
        return RepairStrategyRegistry::resolve($instruction->ruleId)->apply($instruction);
    }
    public static function isLocked(int $postId): bool { return false !== get_transient('aeg_repair_lock_' . $postId); }
    public static function lock(int $postId): void { set_transient('aeg_repair_lock_' . $postId, 1, 10); }
    public static function verifyRequest(string $ruleId, int $postId): bool
    {
        if (! current_user_can('manage_options')) {
            Logger::warning('Repair denied: insufficient capability.', ['context' => 'repair_engine', 'rule_id' => $ruleId, 'post_id' => $postId, 'user_id' => get_current_user_id()]);
            return false;
        }
        $nonce = isset($_POST['aeg_repair_nonce']) && is_string($_POST['aeg_repair_nonce']) ? sanitize_text_field(wp_unslash($_POST['aeg_repair_nonce'])) : '';
        if (! wp_verify_nonce($nonce, 'aeg_repair_' . $ruleId . '_' . $postId)) {
            Logger::warning('Repair denied: invalid nonce.', ['context' => 'repair_engine', 'rule_id' => $ruleId, 'post_id' => $postId]);
            return false;
        }
        return true;
    }
} 