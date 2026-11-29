<?php
/**
 * Single proposed batch repair (M10.4.4).
 *
 * Binds one auto-class RepairInstruction to its post and renders
 * context (title, preview) for the dry-run table.
 *
 * @package AEG\Repair\Batch
 * @since   1.0.0-alpha15
 */

declare(strict_types=1);

namespace AEG\Repair\Batch;

use AEG\Repair\RepairInstruction;

final class BatchPlanItem
{
	/**
	 * @param int               $postId      Target post ID.
	 * @param string            $postTitle   Human-readable post title.
	 * @param string            $ruleId      Rule ID (AEG-{DOMAIN}-{NNN}).
	 * @param string            $preview     HTML preview fragment from the strategy.
	 * @param RepairInstruction $instruction Executable instruction (auto class only).
	 */
	public function __construct(
		public readonly int $postId,
		public readonly string $postTitle,
		public readonly string $ruleId,
		public readonly string $preview,
		public readonly RepairInstruction $instruction
	) {
	}

	/**
	 * Array projection for templates and audit summaries.
	 *
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'post_id'    => $this->postId,
			'post_title' => $this->postTitle,
			'rule_id'    => $this->ruleId,
			'preview'    => $this->preview,
		];
	}
} 