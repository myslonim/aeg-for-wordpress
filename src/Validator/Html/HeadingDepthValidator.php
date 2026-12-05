<?php
/**
 * AEG-TECH-029 headings not deeper than H4 validator (alpha28, AEO/GEO
 * item 5 step 4; AEG-RULES v1.12 — owner decision 2026-11-13).
 *
 * Instruction Schema.org v2.3.9: the heading hierarchy of the article is
 * H2–H4. H5 / H6 in the post content are reported (skipped levels are the
 * job of AEG-TECH-011). Reads $asset['content'] (raw post_content), real
 * tags only.
 *
 * NOT_APPLICABLE: empty post content.
 *
 * Severity NOTICE (registry; Quality score unchanged); repair: manual.
 *
 * @package AEG\Validator\Html
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\ValidatorInterface;

final class HeadingDepthValidator implements ValidatorInterface
{
	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-029';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (content).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$content = (string) ($asset['content'] ?? '');

		if ('' === trim($content)) {
			return [
				'result'   => 'NOT_APPLICABLE',
				'target'   => 'content',
				'evidence' => __('empty post content', 'aeg-ai-entity-graph'),
			];
		}

		$h5 = preg_match_all('/<h5\b/i', $content);
		$h6 = preg_match_all('/<h6\b/i', $content);

		if ($h5 + $h6 > 0) {
			return [
				'result'   => 'FAIL',
				'target'   => 'content',
				'evidence' => sprintf(
					/* translators: %s / %d: values filled in by the check, in this order. */ __('Headings deeper than H4: H5 — %1$d, H6 — %2$d (the article hierarchy is H2–H4)', 'aeg-ai-entity-graph'),
					(int) $h5,
					(int) $h6
				),
			];
		}

		return [
			'result'   => 'PASS',
			'target'   => 'content',
			'evidence' => __('No headings deeper than H4', 'aeg-ai-entity-graph'),
		];
	}
}
