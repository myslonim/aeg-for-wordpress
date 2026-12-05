<?php
/**
 * AEG-TECH-017 description parity validator (M10.7.2 step 4, alpha25).
 *
 * The meta description of the page and the description of the
 * Article / NewsArticle node in JSON-LD should be the same text (AEG takes
 * the article description from the active SEO plugin for exactly this,
 * RICH-ARTICLE-DESIGN §3.1). A difference usually means that the SEO
 * plugin builds the meta description from a template (title, category,
 * site name) because the post has no description of its own — the
 * editor writes one and AEG takes the same text.
 *
 * Compared after decoding HTML entities and collapsing whitespace (a run
 * of spaces is the same text for a search engine); letter case counts.
 * The first <meta name="description"> is used. NOT_APPLICABLE without a
 * meta description, without an Article / NewsArticle node carrying a
 * description (pages: WebPage family) or without the rendered HTML.
 *
 * Severity NOTICE (registry); repair: manual.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha25
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class DescriptionParityValidator implements ValidatorInterface
{
	/** Characters of each text shown in the evidence. */
	private const EVIDENCE_CHARS = 80;

	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-017';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (html, content, json-ld).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$html = (string) ($asset['html'] ?? '');

		if ($html === '') {
			return self::result('NOT_APPLICABLE', __('rendered HTML not available', 'aeg-ai-entity-graph'));
		}

		$meta = self::metaDescription($html);

		if (null === $meta) {
			return self::result('NOT_APPLICABLE', __('no <meta name="description"> on the page', 'aeg-ai-entity-graph'));
		}

		$descriptions = [];

		foreach (JsonLdExtractor::findByTypes(JsonLdExtractor::flattenNodes(JsonLdExtractor::decodeBlocks($html)), [ 'Article', 'NewsArticle', 'BlogPosting' ]) as $node) {
			if (isset($node['description']) && is_string($node['description'])) {
				$descriptions[] = $node['description'];
			}
		}

		if ($descriptions === []) {
			return self::result('NOT_APPLICABLE', __('no Article/NewsArticle description in JSON-LD', 'aeg-ai-entity-graph'));
		}

		$metaText = self::normalize($meta);

		foreach ($descriptions as $description) {
			$schemaText = self::normalize($description);

			if ($schemaText !== $metaText) {
				return self::result(
					'FAIL',
					sprintf(
						/* translators: %s / %d: values filled in by the check, in this order. */ __('The meta description and the article description in the markup differ: meta «%1$s» (%2$d chars) ≠ JSON-LD «%3$s» (%4$d chars)', 'aeg-ai-entity-graph'),
						self::excerpt($metaText),
						mb_strlen($metaText, 'UTF-8'),
						self::excerpt($schemaText),
						mb_strlen($schemaText, 'UTF-8')
					)
				);
			}
		}

		return self::result(
			'PASS',
			sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('The meta description matches the article description in the markup (%d chars)', 'aeg-ai-entity-graph'), mb_strlen($metaText, 'UTF-8'))
		);
	}

	/**
	 * Content of the first <meta name="description">, or null.
	 *
	 * @param string $html Rendered HTML.
	 *
	 * @return string|null
	 */
	private static function metaDescription(string $html): ?string
	{
		if (! preg_match_all('/<meta\b[^>]*>/i', $html, $tags)) {
			return null;
		}

		foreach ($tags[0] as $tag) {
			if (! preg_match('/\bname\s*=\s*["\']?description["\'\s>\/]/i', $tag)) {
				continue;
			}

			if (preg_match('/\bcontent\s*=\s*"([^"]*)"/i', $tag, $match) || preg_match('/\bcontent\s*=\s*\'([^\']*)\'/i', $tag, $match)) {
				return $match[1];
			}
		}

		return null;
	}

	/**
	 * Decoded entities, collapsed whitespace, trimmed.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function normalize(string $text): string
	{
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = (string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text);

		return trim($text);
	}

	/**
	 * First characters of a text for the evidence.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function excerpt(string $text): string
	{
		return mb_strlen($text, 'UTF-8') > self::EVIDENCE_CHARS
			? mb_substr($text, 0, self::EVIDENCE_CHARS, 'UTF-8') . '…'
			: $text;
	}

	/**
	 * @param string $result   PASS | FAIL | NOT_APPLICABLE.
	 * @param string $evidence Evidence.
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	private static function result(string $result, string $evidence): array
	{
		return [
			'result'   => $result,
			'target'   => 'json-ld',
			'evidence' => $evidence,
		];
	}
}
