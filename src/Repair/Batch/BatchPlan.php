<?php
/**
 * Batch repair plan DTO (M10.4.4).
 *
 * Immutable result of BatchRepairService::dryRun(): the exact set of
 * auto-class repair instructions proposed across published posts.
 * The plan is informational: the apply step always re-runs a fresh
 * dry-run server-side, so a stale plan can never be executed.
 *
 * @package AEG\Repair\Batch
 * @since   1.0.0-alpha15
 */

declare(strict_types=1);

namespace AEG\Repair\Batch;

final class BatchPlan
{
	/**
	 * @param string            $batchId     Unique batch identifier.
	 * @param int               $generatedAt Unix timestamp of the dry-run.
	 * @param BatchPlanItem[]   $items       Proposed auto-class repairs.
	 * @param array<string,int> $counters    posts / rules / changes counters.
	 */
	public function __construct(
		public readonly string $batchId,
		public readonly int $generatedAt,
		public readonly array $items,
		public readonly array $counters
	) {
	}

	/**
	 * Whether the plan contains no proposed repairs.
	 *
	 * @return bool
	 */
	public function isEmpty(): bool
	{
		return [] === $this->items;
	}

	/**
	 * Array projection for templates and audit summaries.
	 *
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'batch_id'     => $this->batchId,
			'generated_at' => $this->generatedAt,
			'items'        => array_map(
				static function (BatchPlanItem $item): array {
					return $item->toArray();
				},
				$this->items
			),
			'counters'     => $this->counters,
		];
	}
} 