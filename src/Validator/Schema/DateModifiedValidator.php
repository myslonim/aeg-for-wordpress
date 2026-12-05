<?php
/**
 * AEG-TECH-009 Date Modified Validator (M10.5-full).
 *
 * Condition (AEG-RULES v1.5): схема содержит dateModified, согласованное
 * с датой модификации.
 *
 * Whole-page audit: ищет Article/NewsArticle/BlogPosting узел во всех
 * JSON-LD-блоках страницы (JsonLdExtractor). Если Article-узел найден:
 * - dateModified отсутствует          → FAIL;
 * - dateModified невалидно (не ISO 8601) → FAIL;
 * - dateModified валидно              → PASS.
 * Если Article-узла нет → NOT_APPLICABLE (правило не применяется).
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha13
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class DateModifiedValidator implements ValidatorInterface
{
	public function getRuleId(): string
	{
		return 'AEG-TECH-009';
	}

	public function validate(array $asset): array
	{
		$html  = (string) ($asset['html'] ?? '');
		$nodes = JsonLdExtractor::flattenNodes(JsonLdExtractor::decodeBlocks($html));

		$articleTypes = ['Article', 'NewsArticle', 'BlogPosting'];

		foreach ($nodes as $node) {
			$types = JsonLdExtractor::typesOf($node);
			if ([] === array_intersect($types, $articleTypes)) {
				continue;
			}

			if (! isset($node['dateModified'])) {
				return [
					'result'   => 'FAIL',
					'target'   => 'json-ld',
					'evidence' => __('article node missing dateModified', 'aeg-ai-entity-graph'),
				];
			}

			$date = (string) $node['dateModified'];
			if (! $this->isValidIso8601($date)) {
				return [
					'result'   => 'FAIL',
					'target'   => 'json-ld',
					'evidence' => sprintf(/* translators: %s: date value from the markup. */ __('dateModified is not valid ISO 8601: %s', 'aeg-ai-entity-graph'), $date),
				];
			}

			return [
				'result'   => 'PASS',
				'target'   => 'json-ld',
				'evidence' => sprintf(/* translators: %s: date value from the markup. */ __('dateModified present: %s', 'aeg-ai-entity-graph'), $date),
			];
		}

		return [
			'result'   => 'NOT_APPLICABLE',
			'target'   => 'json-ld',
			'evidence' => __('no Article-type node in JSON-LD', 'aeg-ai-entity-graph'),
		];
	}

	/**
	 * Loose ISO 8601 check: accepts YYYY-MM-DD, full datetime with or
	 * without timezone offset, and trailing Z.
	 *
	 * @param string $value Value to validate.
	 *
	 * @return bool
	 */
	private function isValidIso8601(string $value): bool
	{
		if ('' === $value) {
			return false;
		}

		$pattern = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)?$/';
		if (1 !== preg_match($pattern, $value)) {
			return false;
		}

		// strtotime parses anything; use DateTime for strictness.
		try {
			new \DateTimeImmutable($value);
			return true;
		} catch (\Exception $e) {
			return false;
		}
	}
} 