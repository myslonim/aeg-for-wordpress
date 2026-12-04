<?php
declare(strict_types=1);

namespace AEG\Entity\Detectors;

use AEG\Entity\Entity;
use AEG\Entity\EntityCollection;

/**
 * Detects places in post content.
 *
 * Dictionary-based detector with canonical names and
 * spelling variants (native/English forms, short names).
 *
 * A match of any variant produces a single Entity with
 * the canonical name, keeping identity stable.
 *
 * @package AEG
 * @since   1.0.0-alpha4
 */
final class PlaceDetector
{
    /**
     * Place dictionary.
     *
     * Structure per entry:
     * - canonical    Canonical identity name.
     * - variants     Spelling variants used for matching.
     * - description  Neutral factual description.
     * - same_as      External identifiers (Wikidata, Wikipedia).
     * - place_kind   country | city | region.
     * - iso_alpha2   ISO 3166-1 alpha-2 (countries only).
     * - latitude     Decimal latitude (WGS84).
     * - longitude    Decimal longitude (WGS84).
     * - contained_in Canonical name of parent Place.
     *
     * @var array<int, array<string, mixed>>
     */
    private const DICTIONARY = [
        [
            'canonical'   => 'Республика Беларусь',
            'variants'    => [
                'Республика Беларусь',
                'Беларусь',
                'Republic of Belarus',
                'Belarus',
            ],
            'description' => 'Государство в Восточной Европе',
            'same_as'     => [
                'https://www.wikidata.org/wiki/Q184',
                'https://en.wikipedia.org/wiki/Belarus',
            ],
            'place_kind'  => 'country',
            'iso_alpha2'  => 'BY',
            'latitude'    => 53.7098,
            'longitude'   => 27.9534,
        ],
        [
            'canonical'   => 'Российская Федерация',
            'variants'    => [
                'Российская Федерация',
                'Россия',
                'Russian Federation',
                'Russia',
            ],
            'description' => 'Государство в Восточной Европе и Северной Азии',
            'same_as'     => [
                'https://www.wikidata.org/wiki/Q159',
                'https://en.wikipedia.org/wiki/Russia',
            ],
            'place_kind'  => 'country',
            'iso_alpha2'  => 'RU',
        ],
        [
            'canonical'   => 'Украина',
            'variants'    => [
                'Украина',
                'Ukraine',
            ],
            'description' => 'Государство в Восточной Европе',
            'same_as'     => [
                'https://www.wikidata.org/wiki/Q212',
                'https://en.wikipedia.org/wiki/Ukraine',
            ],
            'place_kind'  => 'country',
            'iso_alpha2'  => 'UA',
        ],
        [
            'canonical'    => 'Минск',
            'variants'     => [
                'Минск',
                'Minsk',
            ],
            'description'  => 'Столица Республики Беларусь',
            'same_as'      => [
                'https://www.wikidata.org/wiki/Q2280',
                'https://en.wikipedia.org/wiki/Minsk',
            ],
            'place_kind'   => 'city',
            'contained_in' => 'Республика Беларусь',
            'latitude'     => 53.9045,
            'longitude'    => 27.5615,
        ],
        [
            'canonical'    => 'Москва',
            'variants'     => [
                'Москва',
                'Moscow',
            ],
            'description'  => 'Столица Российской Федерации',
            'same_as'      => [
                'https://www.wikidata.org/wiki/Q649',
                'https://en.wikipedia.org/wiki/Moscow',
            ],
            'place_kind'   => 'city',
            'contained_in' => 'Российская Федерация',
        ],
		[
            'canonical'    => 'Киев',
            'variants'     => [
                'Киев',
                'Kyiv',
                'Kiev',
                'Київ',
            ],
            'description'  => 'Киев (укр. Київ, англ. Kyiv) — столица и крупнейший город Украины, расположенный на реке Днепр. Capital and largest city of Ukraine, situated on the Dnipro River.',
            'same_as'      => [
                'https://www.wikidata.org/wiki/Q1899',
                'https://en.wikipedia.org/wiki/Kyiv',
            ],
            'place_kind'   => 'city',
            'contained_in' => 'Украина',
            'latitude'     => 50.4501,
            'longitude'    => 30.5234,
        ],
        [
            'canonical'    => 'Минская область',
            'variants'     => [
                'Минская область',
                'Minsk Region',
            ],
            'description'  => 'Административно-территориальная единица Республики Беларусь',
            'same_as'      => [ 'https://www.wikidata.org/wiki/Q192959' ],
            'place_kind'   => 'region',
            'contained_in' => 'Республика Беларусь',
        ],
    ];

    /**
     * Built-in place dictionary (before the 'aeg_place_dictionary' filter):
     * the Site Dictionary supplements these entries field by field
     * (DictionaryService) and shows them on the Dictionary screen.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function builtInDictionary(): array
    {
        return self::DICTIONARY;
    }

    /**
     * Detect places.
     *
     * @param array<string, mixed> $context Normalized post context.
     *
     * @return EntityCollection
     */
    public static function detect(array $context): EntityCollection
    {
        $collection = new EntityCollection();

        $title = isset($context['title']) ? (string) $context['title'] : '';
        $content = isset($context['content']) ? (string) $context['content'] : '';
        $text = $title . ' ' . $content;

        /**
         * Filters the place dictionary.
         *
         * @param array<int, array<string, mixed>> $dictionary Place dictionary.
         */
        $dictionary = apply_filters('aeg_place_dictionary', self::DICTIONARY);

        if (! is_array($dictionary)) {
            return $collection;
        }

        foreach ($dictionary as $place) {
            if (! is_array($place)) {
                continue;
            }

            $canonical = isset($place['canonical']) ? trim((string) $place['canonical']) : '';

            if ($canonical === '') {
                continue;
            }

            $variants = self::normalizeVariants($place['variants'] ?? [$canonical], $canonical);

            if ($variants === []) {
                continue;
            }

            $matchedVariants = self::matchVariants($text, $variants);

            if ($matchedVariants === []) {
                continue;
            }

            $properties = self::buildMetadata($place, $canonical, $variants, $matchedVariants);

            $collection->add(
                new Entity(
                    type: 'Place',
                    name: $canonical,
                    description: isset($place['description']) ? (string) $place['description'] : null,
                    same_as: self::normalizeSameAs($place['same_as'] ?? []),
                    confidence: 1.0,
                    source: 'dictionary',
                    properties: $properties
                )
            );
        }

        return $collection;
    }

    /**
     * Normalize dictionary variants.
     *
     * Keeps only non-empty string values and removes duplicates.
     *
     * @param mixed  $variants  Raw variants.
     * @param string $canonical Canonical name.
     *
     * @return string[]
     */
    private static function normalizeVariants(mixed $variants, string $canonical): array
    {
        if (! is_array($variants)) {
            $variants = [$canonical];
        }

        $normalized = [];

        foreach ($variants as $variant) {
            if (! is_string($variant)) {
                continue;
            }

            $variant = trim($variant);

            if ($variant === '') {
                continue;
            }

            $normalized[] = $variant;
        }

        if ($normalized === []) {
            $normalized[] = $canonical;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Match dictionary variants against the text.
     *
     * Uses Unicode word boundaries to prevent partial matches.
     * A single regular expression is used for all variants
     * belonging to one dictionary entry for performance.
     *
     * @param string   $text     Source text.
     * @param string[] $variants Variants to match.
     *
     * @return string[] Matched variants.
     */
    private static function matchVariants(string $text, array $variants): array
    {
        if ($text === '' || $variants === []) {
            return [];
        }

        /*
         * alpha24: case forms (в Минске, Республики Беларусь). Guarded:
         * without WordForms.php the exact spelling is matched as before.
         */
        if (class_exists(WordForms::class)) {
            return WordForms::match($text, $variants, WordForms::NAME);
        }

        $escapedVariants = [];

        foreach ($variants as $variant) {
            if ($variant === '') {
                continue;
            }
            $escapedVariants[] = preg_quote($variant, '/');
        }

        if ($escapedVariants === []) {
            return [];
        }

        $pattern = '/(?<![\p{L}\p{N}])(?:' . implode('|', $escapedVariants) . ')(?![\p{L}\p{N}])/ui';

        $matched = preg_match_all($pattern, $text, $matches);

        if ($matched === false || empty($matches[0])) {
            return [];
        }

        $found = [];

        foreach ($matches[0] as $match) {
            foreach ($variants as $variant) {
                if (mb_strtolower($match, 'UTF-8') === mb_strtolower($variant, 'UTF-8')) {
                    $found[] = $variant;
                    break;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Normalize sameAs values.
     *
     * @param mixed $sameAs Raw sameAs value.
     *
     * @return string[]
     */
    private static function normalizeSameAs(mixed $sameAs): array
    {
        if (! is_array($sameAs)) {
            return [];
        }

        $result = [];

        foreach ($sameAs as $url) {
            if (! is_string($url)) {
                continue;
            }

            $url = trim($url);

            if ($url === '') {
                continue;
            }

            $result[] = $url;
        }

        return array_values(array_unique($result));
    }

    /**
     * Build metadata for a detected Place.
     *
     * @param array<string, mixed> $place           Dictionary entry.
     * @param string               $canonical       Canonical name.
     * @param string[]             $variants        Normalized variants.
     * @param string[]             $matchedVariants Variants found in text.
     *
     * @return array<string, mixed> Metadata.
     */
    private static function buildMetadata(array $place, string $canonical, array $variants, array $matchedVariants): array
    {
        $metadata = [
            'detected_by'      => 'PlaceDetector',
            'matched_variants' => $matchedVariants,
        ];

        $aliases = array_values(array_diff($variants, [$canonical]));

        if ($aliases !== []) {
            $metadata['aliases'] = $aliases;
        }

        $placeSpecificKeys = [
            'place_kind',
            'iso_alpha2',
            'latitude',
            'longitude',
            'contained_in',
        ];

        foreach ($placeSpecificKeys as $key) {
            if (array_key_exists($key, $place) && $place[$key] !== null) {
                $metadata[$key] = $place[$key];
            }
        }

        /*
         * alpha27: page of this site about the place (Site Dictionary).
         * Always set (empty when absent): entity metadata is merged on
         * save, so a page removed in the dictionary must overwrite the
         * stored one; an empty value is omitted from the markup.
         */
        $metadata['page_url'] = trim((string) ($place['page_url'] ?? ''));
        // alpha28: additional markup (Site Dictionary, SchemaExtra), same rule.
        $metadata['schema_extra'] = is_array($place['schema_extra'] ?? null) ? $place['schema_extra'] : [];

        return $metadata;
    }
} 