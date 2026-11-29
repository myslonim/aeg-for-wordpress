<?php
/**
 * M10.6: Dictionary Service.
 *
 * Merges built-in detector dictionaries with user-defined entries
 * from wp_aeg_dictionary. Registers filters for detectors.
 *
 * alpha23: a site entry with the canonical name of a built-in entry
 * supplements it field by field (filled fields win, empty ones keep the
 * built-in value, variants of both are matched) instead of replacing it.
 *
 * @package AEG\Entity
 * @since   1.0.0-alpha17
 */
declare(strict_types=1);
namespace AEG\Entity;

use AEG\Repository\DictionaryRepository;
use AEG\Support\Logger;

final class DictionaryService
{
    private DictionaryRepository $repository;

    public function __construct()
    {
        $this->repository = new DictionaryRepository();
    }

    public function register(): void
    {
        Logger::debug(
            'DictionaryService::register() called',
            ['context' => 'dictionary']
        );
        add_filter('aeg_place_dictionary', [$this, 'mergePlaceDictionary'], 20);
        add_filter('aeg_organization_dictionary', [$this, 'mergeOrganizationDictionary'], 20);
        add_filter('aeg_person_dictionary', [$this, 'mergePersonDictionary'], 20);
        add_filter('aeg_thing_dictionary', [$this, 'mergeThingDictionary'], 20); // alpha28: tab "Things"
        add_filter('aeg_term_dictionary', [$this, 'mergeTermDictionary'], 20); // alpha28: tab "Terms"
    }

    public function mergePlaceDictionary(array $dictionary): array
    {
        return $this->mergeDictionary($dictionary, 'Place');
    }

    public function mergeOrganizationDictionary(array $dictionary): array
    {
        return $this->mergeDictionary($dictionary, 'Organization');
    }

    public function mergePersonDictionary(array $dictionary): array
    {
        return $this->mergeDictionary($dictionary, 'Person');
    }

    public function mergeThingDictionary(array $dictionary): array
    {
        return $this->mergeDictionary($dictionary, 'Thing');
    }

    public function mergeTermDictionary(array $dictionary): array
    {
        return $this->mergeDictionary($dictionary, 'DefinedTerm');
    }

    /**
     * Site Dictionary entries first, then the built-in ones.
     *
     * alpha23 field-level merge: a site entry whose canonical name matches a
     * built-in entry (same identity key as EntityCollection::deduplicate())
     * supplements it instead of replacing it — every field the site entry
     * fills wins, every empty field keeps the built-in value, variants of
     * both are matched; the built-in entry itself is then dropped (the
     * merged entry stands for it).
     *
     * @param array<int|string, mixed> $dictionary Built-in dictionary (after earlier filters).
     * @param string                   $entityType Place | Organization | Person.
     *
     * @return array<int|string, mixed>
     */
    private function mergeDictionary(array $dictionary, string $entityType): array
    {
        $userEntries = $this->repository->findAllByType($entityType);

        if (empty($userEntries)) {
            return $dictionary;
        }

        $builtInIndex = [];
        foreach ($dictionary as $position => $builtIn) {
            if (! is_array($builtIn)) {
                continue;
            }
            $key = self::identityKey((string) ($builtIn['canonical'] ?? ''));
            if ($key !== '' && ! isset($builtInIndex[$key])) {
                $builtInIndex[$key] = $position;
            }
        }

        $formattedEntries = [];
        foreach ($userEntries as $entry) {
            $formatted = self::formatEntry($entry);
            $key       = self::identityKey($formatted['canonical']);

            if ($key !== '' && isset($builtInIndex[$key]) && array_key_exists($builtInIndex[$key], $dictionary)) {
                $formatted = self::supplementWithBuiltIn($formatted, $dictionary[$builtInIndex[$key]]);
                unset($dictionary[$builtInIndex[$key]]);
            }

            $formattedEntries[] = $formatted;
        }

        return array_merge($formattedEntries, $dictionary);
    }

    /**
     * Built-in entry of a detector with the same canonical name (identity
     * key), or null. Used by the Dictionary screen to show what an empty
     * field falls back to.
     *
     * @param string $entityType Place | Organization | Person.
     * @param string $canonical  Canonical name.
     *
     * @return array<string, mixed>|null
     */
    public static function builtInEntry(string $entityType, string $canonical): ?array
    {
        $key = self::identityKey($canonical);
        if ($key === '') {
            return null;
        }

        foreach (self::builtInEntries($entityType) as $entry) {
            if (is_array($entry) && self::identityKey((string) ($entry['canonical'] ?? '')) === $key) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Built-in dictionary of the detector for an entity type.
     *
     * @param string $entityType Place | Organization | Person.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function builtInEntries(string $entityType): array
    {
        $detectors = [
            'Place'        => \AEG\Entity\Detectors\PlaceDetector::class,
            'Organization' => \AEG\Entity\Detectors\OrganizationDetector::class,
            'Person'       => \AEG\Entity\Detectors\PersonDetector::class,
            'Thing'        => \AEG\Entity\Detectors\ThingDetector::class,
            'DefinedTerm'  => \AEG\Entity\Detectors\DefinedTermDetector::class,
        ];
        $detector = $detectors[$entityType] ?? '';

        if ($detector === '' || ! class_exists($detector) || ! method_exists($detector, 'builtInDictionary')) {
            return [];
        }

        $entries = $detector::builtInDictionary();

        return is_array($entries) ? $entries : [];
    }

    /**
     * Site entry supplemented by the built-in entry: filled site fields win,
     * empty ones (null, blank string, empty list) keep the built-in value;
     * variants are the site variants followed by the built-in ones not yet
     * listed; the canonical spelling is the site one.
     *
     * @param array<string, mixed> $site    Formatted site entry.
     * @param array<string, mixed> $builtIn Built-in entry.
     *
     * @return array<string, mixed>
     */
    private static function supplementWithBuiltIn(array $site, array $builtIn): array
    {
        $merged = $builtIn;

        foreach ($site as $key => $value) {
            if (! is_string($key) || 'variants' === $key || self::isEmptyValue($value)) {
                continue;
            }
            $merged[$key] = $value;
        }

        $merged['canonical'] = $site['canonical'];

        $variants = (array) ($site['variants'] ?? []);
        $seen     = [];
        foreach ($variants as $variant) {
            $seen[mb_strtolower((string) $variant, 'UTF-8')] = true;
        }
        foreach ((array) ($builtIn['variants'] ?? []) as $variant) {
            $variant = trim((string) $variant);
            $lower   = mb_strtolower($variant, 'UTF-8');
            if ($variant !== '' && ! isset($seen[$lower])) {
                $variants[]   = $variant;
                $seen[$lower] = true;
            }
        }
        $merged['variants'] = $variants;

        return $merged;
    }

    /**
     * Whether a site entry field counts as empty (falls back to built-in).
     *
     * @param mixed $value Field value.
     *
     * @return bool
     */
    private static function isEmptyValue(mixed $value): bool
    {
        return null === $value
            || (is_string($value) && trim($value) === '')
            || (is_array($value) && [] === $value);
    }

    /**
     * Identity key of a canonical name — the same normalization as
     * Entity::getNormalizedName() (EntityCollection::deduplicate() key):
     * trim, lower case, collapsed whitespace, no invisible characters, no
     * edge punctuation.
     *
     * @param string $name Canonical name.
     *
     * @return string
     */
    private static function identityKey(string $name): string
    {
        $key = mb_strtolower(trim($name), 'UTF-8');
        $key = (string) preg_replace('/\s+/', ' ', $key);
        $key = (string) preg_replace('/[\x{200B}\x{00A0}\x{FEFF}]/u', '', $key);

        return (string) preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $key);
    }

    /**
     * Site Dictionary row → detector dictionary entry.
     *
     * @param array<string, mixed> $entry Repository row.
     *
     * @return array<string, mixed>
     */
    private static function formatEntry(array $entry): array
    {
        $canonical  = (string) ($entry['canonical'] ?? '');
        $properties = (array) ($entry['properties'] ?? []);

        $formatted = [
            'canonical'   => $canonical,
            'variants'    => self::normalizeVariantList($entry['variants'] ?? [], $canonical),
            'description' => $entry['description'] ?? null,
            'same_as'     => (array) ($entry['same_as'] ?? []),
            'properties'  => $properties,
        ];

        /*
         * Detectors read entry-specific keys at the top level, as in
         * their built-in dictionaries (PlaceDetector: place_kind,
         * latitude…; PersonDetector: job_title; OrganizationDetector:
         * org_kind). User properties are therefore lifted to the top
         * level too; a property never overrides a core key.
         */
        foreach ($properties as $key => $value) {
            if (is_string($key) && ! array_key_exists($key, $formatted)) {
                $formatted[$key] = $value;
            }
        }

        return $formatted;
    }

    /**
     * Normalizes stored variants into atomic matchable strings.
     *
     * Decodes JSON strings, drops empty values and guarantees that the
     * canonical name is always present as a matchable variant.
     * M10.6 hardening: the Dictionary UI may store a single comma- or
     * space-joined string instead of atomic variants (matching defect).
     *
     * @param mixed  $variants  Raw variants value (array|string|null).
     * @param string $canonical Canonical name of the entry.
     *
     * @return string[]
     */
    private static function normalizeVariantList(mixed $variants, string $canonical): array
    {
        if (is_string($variants)) {
            $decoded  = json_decode($variants, true);
            $variants = is_array($decoded) ? $decoded : [$variants];
        }

        $list = [];
        foreach ((array) $variants as $variant) {
            $variant = trim((string) $variant);
            if ($variant !== '') {
                $list[] = $variant;
            }
        }

        if (! in_array($canonical, $list, true)) {
            array_unshift($list, $canonical);
        }

        return $list;
    }
}