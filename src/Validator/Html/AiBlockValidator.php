<?php
/**
 * AEG-TECH-018 ai-block vocabulary validator (M10.7.2 step 3, alpha25).
 *
 * Every data-ai-block value in post_content must be one of the section
 * names AEG understands (RICH-ARTICLE-DESIGN §4.1.2): lead, facts,
 * analysis, faq, sources, empty. Other values are ignored by AEG
 * (PostContextBuilder::computeAiBlocks() keeps dictionary values only), so
 * a typo like data-ai-block="led" silently loses the section.
 *
 * Reads $asset['content'] (raw post_content) with the same pattern and
 * lower-casing as PostContextBuilder, so the check sees exactly what AEG
 * reads. NOT_APPLICABLE when the content has no data-ai-block.
 *
 * Severity WARNING (registry); repair: manual.
 *
 * @package AEG\Validator\Html
 * @since   1.0.0-alpha25
 */

declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\ValidatorInterface;

final class AiBlockValidator implements ValidatorInterface
{
	/** Section names AEG understands (RICH-ARTICLE-DESIGN §4.1.2). */
	public const VOCABULARY = [ 'lead', 'facts', 'analysis', 'faq', 'sources', 'empty' ];

	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-018';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (html, content, json-ld).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$content = (string) ($asset['content'] ?? '');

		preg_match_all('/data-ai-block=["\']([^"\']+)["\']/i', $content, $matches);
		$values = array_map(static fn (string $value): string => strtolower(trim($value)), $matches[1] ?? []);

		if ($values === []) {
			return [
				'result'   => 'NOT_APPLICABLE',
				'target'   => 'content',
				'evidence' => __('no data-ai-block sections in the post content', 'aeg-ai-entity-graph'),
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
					/* translators: %s / %d: values filled in by the check, in this order. */ __('data-ai-block values outside the vocabulary: %1$s (allowed: %2$s) — AEG ignores such sections', 'aeg-ai-entity-graph'),
					implode(', ', $unknown),
					implode(', ', self::VOCABULARY)
				),
			];
		}

		return [
			'result'   => 'PASS',
			'target'   => 'content',
			'evidence' => sprintf(
				/* translators: %s / %d: values filled in by the check, in this order. */ __('data-ai-block sections from the vocabulary: %s', 'aeg-ai-entity-graph'),
				implode(', ', array_values(array_unique($values)))
			),
		];
	}
}
