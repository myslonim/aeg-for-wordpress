<?php
/**
 * AEG-TECH-027 no data-entity in HTML validator (alpha28, AEO/GEO item 5
 * step 4; AEG-RULES v1.12 — owner decision 2026-11-13).
 *
 * Technical standard v4.6.3 §3.4.1 and Instruction Schema.org v2.3.9:
 * entities reach search engines and AI only through Schema.org JSON-LD
 * (the AEG graph); data-entity, data-entity-id, data-entity-type and other
 * data-entity-* attributes in the post HTML are forbidden.
 *
 * Reads $asset['content'] (raw post_content): only attributes of real tags
 * ("<span data-entity=…"); a code example shown in the text ("&lt;span
 * data-entity=…") is not a tag and is not counted.
 *
 * Severity WARNING (registry); repair: manual.
 *
 * @package AEG\Validator\Html
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\ValidatorInterface;

final class DataEntityValidator implements ValidatorInterface
{
	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-027';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (content).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$content = (string) ($asset['content'] ?? '');
		$found   = [];

		if (preg_match_all('/<[a-z][a-z0-9]*\b[^<>]*>/i', $content, $tags)) {
			foreach ($tags[0] as $tag) {
				if (preg_match_all('/\s(data-entity(?:-[a-z0-9_-]+)?)\s*=\s*(["\'])(.*?)\2/is', $tag, $attributes, PREG_SET_ORDER)) {
					foreach ($attributes as $attribute) {
						$found[] = sprintf('%s="%s"', strtolower($attribute[1]), mb_substr(trim($attribute[3]), 0, 40, 'UTF-8'));
					}
				}
			}
		}

		if ($found === []) {
			return [
				'result'   => 'PASS',
				'target'   => 'content',
				'evidence' => __('No data-entity attributes in the post text', 'aeg-ai-entity-graph'),
			];
		}

		return [
			'result'   => 'FAIL',
			'target'   => 'content',
			'evidence' => sprintf(
				/* translators: %s / %d: values filled in by the check, in this order. */ __('data-entity attributes in the post text: %1$d (%2$s%3$s) — entities are passed only through the JSON-LD markup; the standard forbids such attributes', 'aeg-ai-entity-graph'),
				count($found),
				implode(', ', array_slice(array_values(array_unique($found)), 0, 3)),
				count(array_unique($found)) > 3 ? ', …' : ''
			),
		];
	}
}
