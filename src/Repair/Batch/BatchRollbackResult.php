<?php
/**
 * Batch rollback result (M10.4.4).
 *
 * Rollback restores, per applied item: post_content via the revision
 * created by the apply update, and post meta via the before-snapshot
 * captured at apply time.
 *
 * @package AEG\Repair\Batch
 * @since   1.0.0-alpha15
 */

declare(strict_types=1);

namespace AEG\Repair\Batch;

final class BatchRollbackResult
{
	/**
	 * @param string $batchId    Batch identifier rolled back.
	 * @param int    $rolledBack Items successfully restored.
	 * @param int    $failed     Items that could not be restored.
	 * @param array<int,array<string,mixed>> $details Per-item records.
	 */
	public function __construct(
		public readonly string $batchId,
		public readonly int $rolledBack,
		public readonly int $failed,
		public readonly array $details
	) {
	}

	/**
	 * Array projection for the result template.
	 *
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'batch_id'    => $this->batchId,
			'rolled_back' => $this->rolledBack,
			'failed'      => $this->failed,
			'details'     => $this->details,
		];
	}
} 