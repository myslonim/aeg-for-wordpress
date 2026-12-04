<?php
declare(strict_types=1);

namespace AEG\Entity\Detectors;

use AEG\Entity\Entity;
use AEG\Entity\EntityCollection;

/**
 * Detects organizations in post content.
 *
 * Dictionary-based detector with canonical names and
 * spelling variants (abbreviations, native/English forms).
 *
 * A match of any variant produces a single Entity with
 * the canonical name, keeping identity stable.
 *
 * @package AEG
 * @since   1.0.0-alpha2
 */
final class OrganizationDetector
{
    /**
 * Organization dictionary.
 *
 * Structure per entry:
 * - canonical   Canonical identity name.
 * - variants    Spelling variants used for matching.
 * - description Neutral factual description.
 * - same_as     External identifiers (Wikidata, Wikipedia, etc.).
 *
 * @var array<int, array<string, mixed>>
 */
private const DICTIONARY = [
        [
            'canonical'   => 'Министерство обороны Республики Беларусь',
            'variants'    => [
                'Министерство обороны Республики Беларусь',
                'Минобороны Беларуси',
                'МО РБ',
            ],
            'description' => 'Государственный орган военного управления Республики Беларусь',
            'same_as'     => [ 'https://www.wikidata.org/wiki/Q2576529' ],
        ],
        [
            'canonical'   => 'Министерство обороны Российской Федерации',
            'variants'    => [
                'Министерство обороны Российской Федерации',
                'Минобороны России',
                'МО РФ',
            ],
            'description' => 'Государственный орган военного управления Российской Федерации',
            'same_as'     => [ 'https://www.wikidata.org/wiki/Q1146492' ],
        ],
        [
            'canonical'   => 'Вооружённые Силы Республики Беларусь',
            'variants'    => [
                'Вооружённые Силы Республики Беларусь',
                'Вооружённые силы Беларуси',
                'ВС Беларуси',
                'ВС РБ',
            ],
            'description' => 'Военная организация Республики Беларусь',
            'same_as'     => [ 'https://www.wikidata.org/wiki/Q276318' ],
        ],
        [
            'canonical'   => 'Вооружённые силы Российской Федерации',
            'variants'    => [
                'Вооружённые силы Российской Федерации',
                'Вооружённые Силы Российской Федерации',
                'ВС России',
                'ВС РФ',
            ],
            'description' => 'Военная организация Российской Федерации',
            'same_as'     => [ 'https://www.wikidata.org/wiki/Q193159' ],
        ],
        [
            'canonical'   => 'Вооружённые силы Украины',
            'variants'    => [
                'Вооружённые силы Украины',
                'ВСУ',
            ],
            'description' => 'Военная организация Украины',
            'same_as'     => [ 'https://www.wikidata.org/wiki/Q936105' ],
        ],
        [
            'canonical'   => 'НАТО',
            'variants'    => [
                'НАТО',
                'NATO',
                'North Atlantic Treaty Organization',
            ],
            'description' => 'Военно-политический блок североатлантических государств',
            'same_as'     => [
                'https://www.wikidata.org/wiki/Q7184',
                'https://en.wikipedia.org/wiki/NATO',
            ],
        ],
        [
            'canonical'   => 'ООН',
            'variants'    => [
                'ООН',
                'UN',
                'United Nations',
            ],
            'description' => 'Международная организация по поддержанию мира и безопасности',
            'same_as'     => [
                'https://www.wikidata.org/wiki/Q1065',
                'https://en.wikipedia.org/wiki/United_Nations',
            ],
        ],
    ];

    /**
     * Built-in organization dictionary (before the
     * 'aeg_organization_dictionary' filter): the Site Dictionary
     * supplements these entries field by field (DictionaryService) and
     * shows them on the Dictionary screen.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function builtInDictionary(): array
    {
        return self::DICTIONARY;
    }

    /**
     * Detect organizations.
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
         * Filters the organization dictionary.
         *
         * @param array<int, array<string, mixed>> $dictionary Organization dictionary.
         */
        $dictionary = apply_filters('aeg_organization_dictionary', self::DICTIONARY);

        foreach ($dictionary as $organization) {
            $canonical = (string) ($organization['canonical'] ?? '');

            if ($canonical === '') {
                continue;
            }

            $variants = (array) ($organization['variants'] ?? [$canonical]);

            $matchedVariants = self::matchVariants($text, $variants);

            if ($matchedVariants === []) {
                continue;
            }

            $properties = [
                'detected_by'      => 'OrganizationDetector',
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
             * Organization kind (RICH-ARTICLE-DESIGN §3.6.1) and logo:
             * dictionary keys org_kind → additionalType, logo_url →
             * logo (Site Dictionary fields). Always set (empty when
             * absent): entity metadata is merged on save, so a value
             * removed in the dictionary must overwrite the stored one;
             * empty values are omitted from the markup.
             */
            $properties['org_kind'] = trim((string) ($organization['org_kind'] ?? ''));
            $properties['logo_url'] = trim((string) ($organization['logo_url'] ?? ''));

            // alpha27: page of this site about the organization (Site Dictionary), same rule.
            $properties['page_url'] = trim((string) ($organization['page_url'] ?? ''));
            // alpha28: additional markup (Site Dictionary, SchemaExtra), same rule.
            $properties['schema_extra'] = is_array($organization['schema_extra'] ?? null) ? $organization['schema_extra'] : [];

            $collection->add(
                new Entity(
                    type: 'Organization',
                    name: $canonical,
                    description: isset($organization['description'])
                        ? (string) $organization['description']
                        : null,
                    same_as: (array) ($organization['same_as'] ?? []),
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
     * (e.g. "НАТО" must not match inside "натовский").
     *
     * @param string   $text     Source text.
     * @param string[] $variants Variants to match.
     *
     * @return string[] Matched variants.
     */
    private static function matchVariants(string $text, array $variants): array
    {
        /*
         * alpha24: case forms (Министерства обороны…, Газпрома). Guarded:
         * without WordForms.php the exact spelling is matched as before.
         */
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