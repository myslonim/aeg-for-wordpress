<?php
declare(strict_types=1);
namespace AEG\Repair;
final class RepairResult
{
    public const STATUS_APPLIED = 'applied';
    public const STATUS_PREVIEW_ONLY = 'preview_only';
    public const STATUS_MANUAL_REQUIRED = 'manual_required';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    /**
     * Display label of a result status (screens only; stored value unchanged).
     */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_APPLIED         => __('Applied', 'aeg-ai-entity-graph'),
            self::STATUS_PREVIEW_ONLY    => __('Preview only', 'aeg-ai-entity-graph'),
            self::STATUS_MANUAL_REQUIRED => __('Manual repair', 'aeg-ai-entity-graph'),
            self::STATUS_FAILED          => __('Failed', 'aeg-ai-entity-graph'),
            self::STATUS_SKIPPED         => __('Skipped', 'aeg-ai-entity-graph'),
            default                      => $status,
        };
    }
    public function __construct(
        public readonly string $ruleId,
        public readonly string $status,
        public readonly string $message,
        public readonly array $evidence = []
    ) {}
    public function toArray(): array {
        return ['rule_id' => $this->ruleId, 'status' => $this->status, 'message' => $this->message, 'evidence' => $this->evidence];
    }
} 