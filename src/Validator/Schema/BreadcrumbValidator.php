<?php
/**
 * AEG-TECH-010 Breadcrumb Validator (M10.5-full, rev 2: all serializations).
 *
 * Condition (AEG-RULES v1.6): присутствует BreadcrumbList в любом
 * формате структурированной разметки страницы:
 *   1) JSON-LD  — узел @type=BreadcrumbList с непустым itemListElement;
 *   2) microdata — itemtype="…schema.org/BreadcrumbList" с itemprop=itemListElement;
 *   3) RDFa     — typeof="…BreadcrumbList".
 *
 * Обоснование rev 2: реальные сайты (SVU.by: Breadcrumb NavXT) выводят
 * крошки в microdata; аудит только JSON-LD давал ложные FAIL при
 * валидной разметке (расхождение с validator.schema.org).
 *
 * Result (AEG-RULES): PASS | FAIL. Отсутствие крошек во всех форматах → FAIL.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha13
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class BreadcrumbValidator implements ValidatorInterface
{
	public function getRuleId(): string
	{
		return 'AEG-TECH-010';
	}

	public function validate(array $asset): array
	{
		$html = (string) ($asset['html'] ?? '');

		/* 1) JSON-LD path. */
		$nodes = JsonLdExtractor::flattenNodes(JsonLdExtractor::decodeBlocks($html));
		foreach ($nodes as $node) {
			if (! in_array('BreadcrumbList', JsonLdExtractor::typesOf($node), true)) {
				continue;
			}
			$items = $node['itemListElement'] ?? null;
			if (! is_array($items) || [] === $items) {
				return [
					'result'   => 'FAIL',
					'target'   => 'json-ld',
					'evidence' => __('JSON-LD BreadcrumbList found but itemListElement empty or missing', 'aeg-ai-entity-graph'),
				];
			}
			return [
				'result'   => 'PASS',
				'target'   => 'json-ld',
				'evidence' => sprintf(/* translators: %d: number of breadcrumb items. */ __('JSON-LD BreadcrumbList with %d items', 'aeg-ai-entity-graph'), count($items)),
			];
		}

		/* 2) Microdata path (Breadcrumb NavXT and similar). */
		if (1 === preg_match('/itemtype\s*=\s*["\']https?:\/\/(?:www\.)?schema\.org\/BreadcrumbList["\']/i', $html)) {
			$itemCount = preg_match_all('/itemprop\s*=\s*["\']itemListElement["\']/i', $html);
			if (false === $itemCount || 0 === $itemCount) {
				return [
					'result'   => 'FAIL',
					'target'   => 'html',
					'evidence' => __('microdata BreadcrumbList found but no itemprop=itemListElement entries', 'aeg-ai-entity-graph'),
				];
			}
			return [
				'result'   => 'PASS',
				'target'   => 'html',
				'evidence' => sprintf(/* translators: %d: number of breadcrumb items. */ __('microdata BreadcrumbList with %d itemListElement entries', 'aeg-ai-entity-graph'), $itemCount),
			];
		}

		/* 3) RDFa path. */
		if (1 === preg_match('/typeof\s*=\s*["\'](?:schema:|https?:\/\/(?:www\.)?schema\.org\/)?BreadcrumbList["\']/i', $html)) {
			return [
				'result'   => 'PASS',
				'target'   => 'html',
				'evidence' => __('RDFa BreadcrumbList detected', 'aeg-ai-entity-graph'),
			];
		}

		return [
			'result'   => 'FAIL',
			'target'   => 'html',
			'evidence' => __('no BreadcrumbList schema found in JSON-LD, microdata or RDFa', 'aeg-ai-entity-graph'),
		];
	}
} 