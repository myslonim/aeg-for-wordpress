<?php
/**
 * AEG-TECH-007 FAQ Schema (raw markup validator).
 *
 * Implements the registry Condition: no visible FAQ content ->
 * NOT_APPLICABLE; when FAQ content exists (heading heuristic, v1),
 * a structurally valid FAQPage JSON-LD must be present: mainEntity
 * is a non-empty list of Question nodes with non-empty name and
 * acceptedAnswer.text. Protects against both gaps (content without
 * markup) and policy risk (markup without content is impossible
 * here: without content the rule is NOT_APPLICABLE).
 *
 * rev 2 (scope split, ARCHITECTURE sec.2.3 / sec.1.7 / sec.1.3):
 * the "does this article contain FAQ" heuristic is evaluated on
 * $asset['content'] (raw post_content), NOT on $asset['html'].
 * Reason: JsonLdExtractor::hasVisibleFaqContent() scans every h2-h4
 * in the supplied markup, so feeding it the full rendered page made
 * theme/widget/third-party FAQ headings (e.g. Rank Math / AIOS FAQ
 * blocks rendered outside the article body) trigger a false FAIL on
 * posts that have no authorial FAQ. The structural check of the
 * FAQPage JSON-LD deliberately STAYS on $asset['html'], because
 * ld+json lives in head/wp_head and never in post_content. Thus the
 * two roles of the former single $html argument are now separated:
 * presence-of-FAQ -> content, FAQPage-structure -> rendered html.
 *
 * Known limit of heuristic v1 (tracked for roadmap, see PHPDoc of
 * hasVisibleFaqContent and ARCHITECTURE sec.1.3): presence is still
 * inferred from heading text, not from graph Question nodes. Switching
 * the scope to post_content removes theme/plugin false positives but
 * cannot by itself distinguish a real Q/A block from a mere "FAQ" word
 * inside a section heading. The SSOT-correct gate is "graph contains
 * Question entities" (v1.2 / v3.0 AI Entity Recognition); that is a
 * separate milestone and is intentionally NOT done here (KISS/YAGNI).
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha11
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class FaqSchemaValidator implements ValidatorInterface
{
	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-007';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (html, content, json-ld).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$html    = (string) ($asset['html'] ?? '');
		$content = (string) ($asset['content'] ?? '');

		// rev 2: presence-of-FAQ is scoped to the article body, not the page render.
		if (! JsonLdExtractor::hasVisibleFaqContent($content)) {
			return [
				'result'   => 'NOT_APPLICABLE',
				'target'   => 'json-ld',
				'evidence' => __('no visible FAQ content in post_content', 'aeg-ai-entity-graph'),
			];
		}

		// FAQPage JSON-LD is read from the rendered document (head/wp_head).
		$nodes = JsonLdExtractor::flattenNodes(JsonLdExtractor::decodeBlocks($html));
		$faqs  = JsonLdExtractor::findByTypes($nodes, [ 'FAQPage' ]);

		if ($faqs === []) {
			return [
				'result'   => 'FAIL',
				'target'   => 'json-ld',
				'evidence' => __('visible FAQ content in post_content but no FAQPage JSON-LD', 'aeg-ai-entity-graph'),
			];
		}

		foreach ($faqs as $index => $faq) {
			$defect = self::defectOf($faq);
			if (null !== $defect) {
				return [
					'result'   => 'FAIL',
					'target'   => 'json-ld',
					'evidence' => sprintf(/* translators: %d: node number, %s: reason. */ __('FAQPage #%1$d invalid: %2$s', 'aeg-ai-entity-graph'), $index, $defect),
				];
			}
		}

		return [
			'result'   => 'PASS',
			'target'   => 'json-ld',
			'evidence' => sprintf(/* translators: %d: number of FAQPage nodes. */ __('valid FAQPage schema (%d node(s))', 'aeg-ai-entity-graph'), count($faqs)),
		];
	}

	/**
	 * Structural defect of a FAQPage node, or null when valid.
	 *
	 * @param array<string, mixed> $faq FAQPage node.
	 *
	 * @return string|null
	 */
	private static function defectOf(array $faq): ?string
	{
		$main = $faq['mainEntity'] ?? null;
		if (! is_array($main) || $main === []) {
			return __('mainEntity missing or empty', 'aeg-ai-entity-graph');
		}
		$questions = array_is_list($main) ? $main : [ $main ];
		foreach ($questions as $i => $question) {
			if (! is_array($question)
				|| ! in_array('Question', JsonLdExtractor::typesOf($question), true)
			) {
				return sprintf(/* translators: %d: item index. */ __('mainEntity[%d] is not a Question', 'aeg-ai-entity-graph'), $i);
			}
			if (! is_string($question['name'] ?? null) || '' === trim((string) $question['name'])) {
				return sprintf(/* translators: %d: item index. */ __('mainEntity[%d] name empty', 'aeg-ai-entity-graph'), $i);
			}
			$answer  = $question['acceptedAnswer'] ?? null;
			$answers = is_array($answer) ? (array_is_list($answer) ? $answer : [ $answer ]) : [];
			$textOk  = false;
			foreach ($answers as $answerItem) {
				if (is_array($answerItem)
					&& in_array('Answer', JsonLdExtractor::typesOf($answerItem), true)
					&& is_string($answerItem['text'] ?? null)
					&& '' !== trim((string) $answerItem['text'])
				) {
					$textOk = true;
					break;
				}
			}
			if (! $textOk) {
				return sprintf(/* translators: %d: item index. */ __('mainEntity[%d] acceptedAnswer.text missing or empty', 'aeg-ai-entity-graph'), $i);
			}
		}
		return null;
	}
}