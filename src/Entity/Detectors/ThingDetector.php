<?php
declare(strict_types=1);

namespace AEG\Entity\Detectors;

use AEG\Entity\Entity;
use AEG\Entity\EntityCollection;

/**
 * Detects objects and models in post content (alpha28, DETECTOR-CONTRACT
 * v1.5): equipment, machines, vehicles, works of art, books… — for sites
 * of any topic.
 *
 * Dictionary-based like the other detectors. There is no built-in
 * dictionary: entries come from the Site Dictionary (tab "Things") through
 * the 'aeg_thing_dictionary' filter (DictionaryService). Entry keys beyond
 * the common ones (DETECTOR-CONTRACT §2):
 * - thing_type  Schema.org type: Thing | Vehicle | VisualArtwork | Book |
 *               CreativeWork (closed list, SCHEMA-ENGINE-DESIGN §5.4.1);
 * - thing_kind  Wikidata class link for additionalType;
 * - page_url    page of this site about the object.
 *
 * @package AEG
 * @since   1.0.0-alpha28
 */
final class ThingDetector
{
    /**
     * Built-in dictionary: none (objects differ from site to site).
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
     * Detect objects.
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
         * Filters the object dictionary (Site Dictionary, tab "Things").
         *
         * @param array<int, array<string, mixed>> $dictionary Object dictionary.
         */
        $dictionary = apply_filters('aeg_thing_dictionary', self::DICTIONARY);

        if (! is_array($dictionary) || $dictionary === []) {
            return $collection;
        }

        foreach ($dictionary as $thing) {
            if (! is_array($thing)) {
                continue;
            }

            $canonical = (string) ($thing['canonical'] ?? '');

            if ($canonical === '') {
                continue;
            }

            $variants = (array) ($thing['variants'] ?? [$canonical]);

            $matchedVariants = self::matchVariants($text, $variants);

            if ($matchedVariants === []) {
                continue;
            }

            $properties = [
                'detected_by'      => 'ThingDetector',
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
            $properties['thing_type'] = trim((string) ($thing['thing_type'] ?? ''));
            $properties['thing_kind'] = trim((string) ($thing['thing_kind'] ?? ''));
            $properties['page_url']   = trim((string) ($thing['page_url'] ?? ''));
            $properties['schema_extra'] = is_array($thing['schema_extra'] ?? null) ? $thing['schema_extra'] : []; // additional markup (SchemaExtra)

            $collection->add(
                new Entity(
                    type: 'Thing',
                    name: $canonical,
                    description: isset($thing['description'])
                        ? (string) $thing['description']
                        : null,
                    same_as: (array) ($thing['same_as'] ?? []),
                    confidence: 1.0,
                    source: 'dictionary',
                    properties: $properties
                )
            );
        }

        return $collection;
    }

    /**
     * Match dictionary variants against the text (case forms through
     * WordForms, as for organizations; exact spelling without it).
     *
     * @param string   $text     Source text.
     * @param string[] $variants Variants to match.
     *
     * @return string[] Matched variants.
     */
    private static function matchVariants(string $text, array $variants): array
    {
        if (class_exists(WordForms::class)) {
            return WordForms::match($text, $variants, WordForms::NAME);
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
}
