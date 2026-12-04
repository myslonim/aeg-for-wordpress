<?php
declare(strict_types=1);

namespace AEG\Entity\Detectors;

use AEG\Entity\Entity;
use AEG\Entity\EntityCollection;

/**
 * Detects persons in post content.
 *
 * Dictionary-based detector with canonical names and
 * spelling variants (full name, initials, word order).
 *
 * A match of any variant produces a single Entity with
 * the canonical name, keeping identity stable.
 *
 * @package AEG
 * @since   1.0.0-alpha4
 */
final class PersonDetector
{
    /**
     * Temporary person dictionary.
     *
     * Structure:
     * canonical   identity name (stored in wp_aeg_entities.name);
     * variants    known spellings used for matching;
     * description optional description;
     * same_as     optional external identifiers;
     * job_title   optional position (Schema.org jobTitle,
     *             RICH-ARTICLE-DESIGN §3.5.1).
     *
     * 1.0.0-beta4: built-in entries carry no job_title and a description
     * that does not date (positions change; a plugin update would be
     * needed). A site sets the position in its Site Dictionary.
     *
     * @var array<int, array<string, mixed>>
     */
    private const DICTIONARY = [
        [
            'canonical'   => 'Хренин Виктор Геннадьевич',
            'variants'    => [
                'Хренин Виктор Геннадьевич',
                'Виктор Хренин',
                'Хренин В. Г.',
                'В. Г. Хренин',
            ],
            'description' => 'Белорусский военачальник',
            'same_as'     => [ 'https://www.wikidata.org/wiki/Q83283317' ],
        ],
        [
            'canonical'   => 'Лукашенко Александр Григорьевич',
            'variants'    => [
                'Лукашенко Александр Григорьевич',
                'Александр Лукашенко',
                'Лукашенко А. Г.',
                'А. Г. Лукашенко',
            ],
            'description' => 'Белорусский государственный и политический деятель',
            'same_as'     => [ 'https://www.wikidata.org/wiki/Q2866' ],
        ],
    ];

    /**
     * Built-in person dictionary (before the 'aeg_person_dictionary'
     * filter): the Site Dictionary supplements these entries field by
     * field (DictionaryService) and shows them on the Dictionary screen.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function builtInDictionary(): array
    {
        return self::DICTIONARY;
    }

    /**
     * Detect persons.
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
         * Filters the person dictionary.
         *
         * @param array<int, array<string, mixed>> $dictionary Person dictionary.
         */
        $dictionary = apply_filters('aeg_person_dictionary', self::DICTIONARY);

        foreach ($dictionary as $person) {
            $canonical = (string) ($person['canonical'] ?? '');

            if ($canonical === '') {
                continue;
            }

            $variants = (array) ($person['variants'] ?? [$canonical]);

            $matchedVariants = self::matchVariants($text, $variants);

            if ($matchedVariants === []) {
                continue;
            }

            $properties = [
                'detected_by'      => 'PersonDetector',
                'matched_variants' => $matchedVariants,
            ];

            /*
             * Known spellings (excluding canonical) as aliases.
             */
            $aliases = array_values(
                array_diff($variants, [$canonical])
            );

            if ($aliases !== []) {
                $properties['aliases'] = $aliases;
            }

            /*
             * Name parts for future Schema.org mapping (M8).
             */
            $properties = array_merge(
                $properties,
                self::parseNameParts($canonical)
            );

            /*
             * Position (RICH-ARTICLE-DESIGN §3.5.1): dictionary key
             * job_title (built-in or Site Dictionary properties).
             * Always set (empty when absent): entity metadata is merged
             * on save, so a position removed in the dictionary must
             * overwrite the stored one; an empty value is omitted.
             */
            $properties['job_title'] = trim((string) ($person['job_title'] ?? ''));

            // alpha27: page of this site about the person (Site Dictionary), same rule.
            $properties['page_url'] = trim((string) ($person['page_url'] ?? ''));
            // alpha28: additional markup (Site Dictionary, SchemaExtra), same rule.
            $properties['schema_extra'] = is_array($person['schema_extra'] ?? null) ? $person['schema_extra'] : [];

            $collection->add(
                new Entity(
                    type: 'Person',
                    name: $canonical,
                    description: isset($person['description'])
                        ? (string) $person['description']
                        : null,
                    same_as: (array) ($person['same_as'] ?? []),
                    confidence: 1.0,
                    source: 'dictionary',
                    properties: $properties
                )
            );
        }

        return $collection;
    }

    /**
     * Match dictionary variants against the text.
     *
     * Uses Unicode word boundaries to prevent partial matches
     * (e.g. "Иванов" must not match inside "Иванович").
     *
     * @param string   $text     Source text.
     * @param string[] $variants Variants to match.
     *
     * @return string[] Matched variants.
     */
    private static function matchVariants(string $text, array $variants): array
    {
        /*
         * alpha24: case forms of every word of the name (Хренина Виктора
         * Геннадьевича, В. Г. Хренину). Guarded: without WordForms.php the
         * exact spelling is matched as before.
         */
        if (class_exists(WordForms::class)) {
            return WordForms::match($text, $variants, WordForms::PERSON);
        }

        $matched = [];

        foreach ($variants as $variant) {
            $variant = (string) $variant;

            if ($variant === '') {
                continue;
            }

            $pattern = '/(?<![\p{L}\p{N}])'
                . preg_quote($variant, '/')
                . '(?![\p{L}\p{N}])/ui';

            if (preg_match($pattern, $text) === 1) {
                $matched[] = $variant;
            }
        }

        return $matched;
    }

    /**
     * Parse canonical name into parts.
     *
     * Expected order: family name, given name, patronymic.
     *
     * @param string $canonicalName Canonical name.
     *
     * @return array<string, string> Name parts.
     */
    private static function parseNameParts(string $canonicalName): array
    {
        $parts = preg_split('/\s+/', trim($canonicalName)) ?: [];

        $keys = ['family_name', 'given_name', 'patronymic_name'];

        $nameParts = [];

        foreach ($keys as $index => $key) {
            if (isset($parts[$index]) && $parts[$index] !== '') {
                $nameParts[$key] = $parts[$index];
            }
        }

        return $nameParts;
    }
} 