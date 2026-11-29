<?php
declare(strict_types=1);
namespace AEG\Repair;
interface RepairStrategyInterface
{
    public function supports(string $ruleId): bool;
    public function propose(array $diagnostic, array $context): RepairInstruction;
    public function apply(RepairInstruction $instruction): RepairResult;
} 