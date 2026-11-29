<?php
/**
 * Batch repair execution result (M10.4.4).
 *
 * Counters plus per-item details (status, message, rollback payload).
 * Stored as the last-batch summary in option `aeg_batch_last` so a
 * rollback can be performed for the most recent batch only (v1).
 *
 * @package AEG\Repair\Batch
 * @since   1.0.0-alpha15
 */

declare(strict_types=1);

namespace AEG\Repair\Batch;

final class BatchResult
{
	/**
	 * @param string $batchId  Batch identifier.
	 * @param int    $appliedAt Unix timestamp of execution.
	 * @param int    $applied  Items with STATUS_APPLIED.
	 * @param int    $skipped  Items with STATUS_SKIPPED (no changes).
	 * @param int    $failed   Items with STATUS_FAILED or denied.
	 * @param array<int,array<string,mixed>> $details Per-item records.
	 */
	public function __construct(
		public readonly string $batchId,
		public readonly int $appliedAt,
		public readonly int $applied,
		public readonly int $skipped,
		public readonly int $failed,
		public readonly array $details
	) {
	}

	/**
	 * Array projection for the result template and option storage.
	 *
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'batch_id'   => $this->batchId,
			'applied_at' => $this->appliedAt,
			'applied'    => $this->applied,
			'skipped'    => $this->skipped,
			'failed'     => $this->failed,
			'details'    => $this->details,
		];
	}
} 