<?php
/**
 * AEG-TECH-019 ai-block lead placement validator (M10.7.2 step 3, alpha25).
 *
 * The lead section (data-ai-block="lead") opens the publication and occurs
 * once (RICH-ARTICLE-DESIGN §4.1): AEG takes the article description from
 * the first lead and puts it in speakable; a lead after other sections or
 * a second lead is a structure mistake.
 *
 * Reads $asset['content'] (raw post_content); only dictionary values are
 * counted, as in PostContextBuilder::computeAiBlocks(). NOT_APPLICABLE
 * without a lead section; PASS for a single lead in the first position
 * (AEG-RULES v1.10 clarification).
 *
 * Severity NOTICE (registry); repair: manual.
 *
 * @package AEG\Validator\Html
 * @since   1.0.0-alpha25
 */

declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\ValidatorInterface;

final class LeadPlacementValidator implements ValidatorInterface
{
	/** Section names AEG understands (same list as TECH-018). */
	private const VOCABULARY = [ 'lead', 'facts', 'analysis', 'faq', 'sources', 'empty' ];

	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-019';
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

		$sections = array_values(array_filter(
			array_map(static fn (string $value): string => strtolower(trim($value)), $matches[1] ?? []),
			static fn (string $value): bool => in_array($value, self::VOCABULARY, true)
		));

		$leads = count(array_keys($sections, 'lead', true));

		if ($leads === 0) {
			return [
				'result'   => 'NOT_APPLICABLE',
				'target'   => 'content',
				'evidence' => __('no lead section in the post content', 'aeg-ai-entity-graph'),
			];
		}

		if ($leads > 1) {
			return [
				'result'   => 'FAIL',
				'target'   => 'content',
				'evidence' => sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('Several lead sections (%1$d) — one is needed (section order: %2$s)', 'aeg-ai-entity-graph'), $leads, implode(', ', $sections)),
			];
		}

		if ($sections[0] !== 'lead') {
			return [
				'result'   => 'FAIL',
				'target'   => 'content',
				'evidence' => sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('The lead section is not the first one (section order: %s) — move it to the beginning', 'aeg-ai-entity-graph'), implode(', ', $sections)),
			];
		}

		return [
			'result'   => 'PASS',
			'target'   => 'content',
			'evidence' => sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('One lead section opens the post (section order: %s)', 'aeg-ai-entity-graph'), implode(', ', $sections)),
		];
	}
}
