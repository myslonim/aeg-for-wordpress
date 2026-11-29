<?php
declare(strict_types=1);
namespace AEG\Repair;
final class RepairInstruction
{
    public const CLASS_AUTO = 'auto';
    public const CLASS_ASSISTED = 'assisted';
    public const CLASS_MANUAL = 'manual';
    public function __construct(
        public readonly string $ruleId,
        public readonly string $repairClass,
        public readonly string $description,
        public readonly string $preview,
        public readonly array $parameters,
        public readonly bool $executable,
        public readonly string $postId
    ) {}
    public function toArray(): array {
        return ['rule_id' => $this->ruleId, 'repair_class' => $this->repairClass, 'description' => $this->description, 'preview' => $this->preview, 'parameters' => $this->parameters, 'executable' => $this->executable, 'post_id' => $this->postId];
    }
} 