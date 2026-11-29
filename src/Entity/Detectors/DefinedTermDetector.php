<?php
declare(strict_types=1);

namespace AEG\Entity\Detectors;

use AEG\Entity\Entity;
use AEG\Entity\EntityCollection;

/**
 * Detects terms in post content (alpha28, AEO/GEO item 6, DETECTOR-CONTRACT
 * v1.7): words, names, abbreviations and notions with a definition
 * (Schema.org DefinedTerm) — for sites of any topic.
 *
 * Dictionary-based like the other detectors. There is no built-in
 * dictionary: entries come from the Site Dictionary (tab "Terms") through
 * the 'aeg_term_dictionary' filter (DictionaryService). The definition
 * (description) is never searched for. Matching (WordForms::TERM):
 * - case forms in any letter case ("граф знаний", "графа знаний");
 * - a variant in capitals only (RAG, ООН) — in capitals only;
 * - term_exact = '1' ("exact spelling only", ambiguous short words such as
 *   "Мир"): no case forms, letter case kept (WordForms::TERM_EXACT).
 * Entry keys beyond the common ones (DETECTOR-CONTRACT §2): term_exact,
 * page_url, schema_extra.
 *
 * @package AEG
 * @since   1.0.0-alpha28
 */
final class DefinedTermDetector
{
	/**
	 * Built-in dictionary: none (terms differ from site to site).
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private const DICTIONARY = [];

	/**
	 * Built-in dictionary (empty; DictionaryService calls it for every type).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function builtInDictionary(): array
	{
		return self::DICTIONARY;
	}

	/**
	 * Detect terms.
	 *
	 * @param array<string, mixed> $context Normalized post context.
	 *
	 * @return EntityCollection
	 */
	public static function detect(array $context): EntityCollection
	{
		$collection = new EntityCollection();

		$text = sprintf(
			'%s %s',
			$context['title'] ?? '',
			$context['content'] ?? ''
		);

		/**
		 * Filters the term dictionary (Site Dictionary, tab "Terms").
		 *
		 * @param array<int, array<string, mixed>> $dictionary Term dictionary.
		 */
		$dictionary = apply_filters('aeg_term_dictionary', self::DICTIONARY);

		if (! is_array($dictionary) || $dictionary === []) {
			return $collection;
		}

		foreach ($dictionary as $term) {
			if (! is_array($term)) {
				continue;
			}

			$canonical = trim((string) ($term['canonical'] ?? ''));

			if ($canonical === '') {
				continue;
			}

			$variants = (array) ($term['variants'] ?? [$canonical]);
			$exact    = '1' === (string) ($term['term_exact'] ?? '');

			$matchedVariants = self::matchVariants($text, $variants, $exact);

			if ($matchedVariants === []) {
				continue;
			}

			$properties = [
				'detected_by'      => 'DefinedTermDetector',
				'matched_variants' => $matchedVariants,
			];

			$aliases = array_values(array_diff($variants, [$canonical]));

			if ($aliases !== []) {
				$properties['aliases'] = $aliases;
			}

			/*
			 * Always set (empty when absent): entity metadata is merged on
			 * save, so a value removed in the dictionary must overwrite the
			 * stored one; empty values are omitted from the markup.
			 */
			$properties['term_exact']   = $exact ? '1' : '';
			$properties['page_url']     = trim((string) ($term['page_url'] ?? ''));
			$properties['schema_extra'] = is_array($term['schema_extra'] ?? null) ? $term['schema_extra'] : [];

			$collection->add(
				new Entity(
					type: 'DefinedTerm',
					name: $canonical,
					description: isset($term['description'])
						? (string) $term['description']
						: null,
					same_as: (array) ($term['same_as'] ?? []),
					confidence: 1.0,
					source: 'dictionary',
					properties: $properties
				)
			);
		}

		return $collection;
	}

	/**
	 * Match dictionary variants against the text (WordForms term rules;
	 * exact spelling with the letter case kept without it).
	 *
	 * @param string   $text     Source text.
	 * @param string[] $variants Variants to match.
	 * @param bool     $exact    Exact spelling only.
	 *
	 * @return string[] Matched variants.
	 */
	private static function matchVariants(string $text, array $variants, bool $exact): array
	{
		if (class_exists(WordForms::class) && defined(WordForms::class . '::TERM')) {
			return WordForms::match($text, $variants, $exact ? WordForms::TERM_EXACT : WordForms::TERM);
		}

		$matched = [];

		foreach ($variants as $variant) {
			$variant = (string) $variant;

			if ($variant === '') {
				continue;
			}

			$pattern = '/(?<![\p{L}\p{N}])'
				. preg_quote($variant, '/')
				. '(?![\p{L}\p{N}])/u';

			if (preg_match($pattern, $text) === 1) {
				$matched[] = $variant;
			}
		}

		return $matched;
	}
}
