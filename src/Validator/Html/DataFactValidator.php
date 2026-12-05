<?php
/**
 * AEG-TECH-028 data-fact vocabulary validator (alpha28, AEO/GEO item 5
 * step 4; AEG-RULES v1.12 — owner decision 2026-11-13).
 *
 * Technical standard v4.6.3 §3.4: data-fact states the status of a claim —
 * confirmed, estimated or disputed (like the data-ai-block vocabulary of
 * AEG-TECH-018). Reads $asset['content'] (raw post_content), attributes of
 * real tags only; values compared without case and spaces.
 *
 * NOT_APPLICABLE: no data-fact in the post content.
 *
 * Severity WARNING (registry); repair: manual.
 *
 * @package AEG\Validator\Html
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\ValidatorInterface;

final class DataFactValidator implements ValidatorInterface
{
	/** Claim statuses (Technical standard v4.6.3 §3.4). */
	public const VOCABULARY = [ 'confirmed', 'estimated', 'disputed' ];

	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-028';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (content).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$content = (string) ($asset['content'] ?? '');
		$values  = [];

		if (preg_match_all('/<[a-z][a-z0-9]*\b[^<>]*>/i', $content, $tags)) {
			foreach ($tags[0] as $tag) {
				if (preg_match('/\sdata-fact\s*=\s*(["\'])(.*?)\1/is', $tag, $match)) {
					$values[] = strtolower(trim($match[2]));
				}
			}
		}

		if ($values === []) {
			return [
				'result'   => 'NOT_APPLICABLE',
				'target'   => 'content',
				'evidence' => __('no data-fact in the post content', 'aeg-ai-entity-graph'),
			];
		}

		$unknown = array_values(array_unique(array_filter(
			$values,
			static fn (string $value): bool => ! in_array($value, self::VOCABULARY, true)
		)));

		if ($unknown !== []) {
			return [
				'result'   => 'FAIL',
				'target'   => 'content',
				'evidence' => sprintf(
					/* translators: %s / %d: values filled in by the check, in this order. */ __('data-fact values outside the vocabulary: %1$s (allowed: %2$s)', 'aeg-ai-entity-graph'),
					implode(', ', array_map(static fn (string $v): string => '' === $v ? __('(empty)', 'aeg-ai-entity-graph') : $v, $unknown)),
					implode(', ', self::VOCABULARY)
				),
			];
		}

		return [
			'result'   => 'PASS',
			'target'   => 'content',
			'evidence' => sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('data-fact from the vocabulary: %1$d (%2$s)', 'aeg-ai-entity-graph'), count($values), implode(', ', array_values(array_unique($values)))),
		];
	}
}
