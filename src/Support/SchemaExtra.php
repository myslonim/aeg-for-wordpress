<?php
/**
 * "Additional markup" of a Site Dictionary entry (alpha28, AEO/GEO item 4
 * step 2): Schema.org properties without their own field — the address and
 * telephone of an organization, the birth date of a person, the
 * characteristics and manufacturer of a vehicle, the creator and medium of
 * a work of art…
 *
 * One policy for the Dictionary form (parse(): errors for the editor) and
 * for the markup (filter(): silently drops what is not allowed, e.g. after
 * the type of the entry was changed):
 * - a JSON object of properties allowed for the Schema.org type of the
 *   entity (closed lists below; SCHEMA-ENGINE-DESIGN §5.10);
 * - never the properties AEG fills itself (name, description, sameAs, url,
 *   additionalType, the fields of the form, graph-driven relations);
 * - never price, rating or reviews (offers, aggregateRating, review):
 *   Google would then expect a product page (Search Console errors);
 * - no @id / @context: a related object is named, not referenced
 *   ({"@type": "Person", "name": "…"}); nested @type from a short list;
 * - plain text only (tags removed), up to 4 levels and 8000 characters.
 * Shown only for the main topic of a publication (about / mainEntity),
 * like every property that comes from the dictionary, not from the page.
 *
 * @package AEG\Support
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Support;

final class SchemaExtra
{
	/** Key in the dictionary entry properties and in the entity metadata. */
	public const META_KEY = 'schema_extra';

	/** Longest JSON accepted, in characters. */
	public const MAX_LENGTH = 8000;

	/** Deepest nesting accepted (1 = top-level values). */
	private const MAX_DEPTH = 4;

	/** Longest text value. */
	private const MAX_STRING = 2000;

	/** Filled by AEG from its own fields and the graph. */
	private const MANAGED = [
		'name', 'description', 'sameAs', 'url', 'additionalType', 'mainEntityOfPage',
		'givenName', 'familyName', 'additionalName', 'jobTitle', 'affiliation',
		'logo', 'geo', 'containedInPlace',
	];

	/** Commerce properties: never here (Google product requirements). */
	private const COMMERCE = [ 'offers', 'aggregateRating', 'review' ];

	/** Properties of every type. */
	private const COMMON = [ 'alternateName', 'disambiguatingDescription', 'identifier', 'image' ];

	/** Allowed properties per Schema.org type (in addition to COMMON). */
	private const BY_TYPE = [
		'Person'        => [
			'birthDate', 'deathDate', 'birthPlace', 'deathPlace', 'nationality', 'alumniOf', 'award',
			'honorificPrefix', 'honorificSuffix', 'gender', 'knowsAbout', 'knowsLanguage', 'hasOccupation',
			'worksFor', 'memberOf', 'email', 'telephone', 'address',
		],
		'Organization'  => [
			'address', 'telephone', 'email', 'faxNumber', 'foundingDate', 'dissolutionDate', 'founder',
			'foundingLocation', 'legalName', 'taxID', 'vatID', 'numberOfEmployees', 'parentOrganization',
			'subOrganization', 'department', 'memberOf', 'contactPoint', 'areaServed', 'award', 'knowsAbout',
			'slogan', 'duns', 'leiCode', 'naics', 'isicV4',
		],
		'Place'         => [
			'address', 'telephone', 'faxNumber', 'containsPlace', 'hasMap', 'maximumAttendeeCapacity',
			'openingHoursSpecification', 'isAccessibleForFree', 'publicAccess', 'photo', 'globalLocationNumber',
			'branchCode',
		],
		'Thing'         => [],
		'Vehicle'       => [
			'manufacturer', 'brand', 'model', 'productionDate', 'vehicleModelDate', 'modelDate', 'color',
			'material', 'weight', 'height', 'width', 'depth', 'additionalProperty', 'vehicleEngine', 'fuelType',
			'speed', 'seatingCapacity', 'numberOfDoors', 'bodyType', 'countryOfOrigin', 'category',
			'cargoVolume', 'numberOfAxles', 'vehicleConfiguration', 'driveWheelConfiguration',
			'vehicleTransmission', 'fuelCapacity', 'fuelConsumption', 'payload', 'accelerationTime',
		],
		'CreativeWork'  => [
			'creator', 'author', 'contributor', 'dateCreated', 'datePublished', 'genre', 'inLanguage',
			'publisher', 'award', 'copyrightHolder', 'copyrightYear', 'keywords', 'material',
			'locationCreated', 'contentLocation', 'temporalCoverage',
		],
		'VisualArtwork' => [ 'artform', 'artMedium', 'artworkSurface', 'artEdition', 'width', 'height', 'depth' ],
		'Book'          => [ 'isbn', 'numberOfPages', 'bookFormat', 'bookEdition', 'illustrator' ],
		'DefinedTerm'   => [ 'termCode' ], // alpha28 (item 6); no additionalProperty (Technical standard v4.6.3)
	];

	/** Types that also take the properties of a parent type. */
	private const PARENT = [
		'Country'       => 'Place',
		'VisualArtwork' => 'CreativeWork',
		'Book'          => 'CreativeWork',
	];

	/** Explicit editor data that replaces what AEG derived (Place address from the country code). */
	private const OVERRIDES = [ 'address' ];

	/** @type of nested objects. */
	private const NESTED_TYPES = [
		'PostalAddress', 'ContactPoint', 'PropertyValue', 'QuantitativeValue', 'Distance', 'Mass', 'Duration',
		'Person', 'Organization', 'EducationalOrganization', 'CollegeOrUniversity', 'GovernmentOrganization',
		'Corporation', 'NGO', 'Place', 'Country', 'City', 'State', 'AdministrativeArea', 'Brand',
		'EngineSpecification', 'OpeningHoursSpecification', 'GeoCoordinates', 'ImageObject', 'Occupation',
		'DefinedTerm', 'Language', 'Thing', 'CreativeWork', 'Book', 'VisualArtwork', 'Vehicle',
	];

	/**
	 * Schema.org type of an entity for this policy.
	 *
	 * @param string               $entityType Entity type (Person, Organization, Place, Thing).
	 * @param array<string, mixed> $properties Dictionary or entity properties (place_kind, thing_type).
	 *
	 * @return string
	 */
	public static function schemaType(string $entityType, array $properties): string
	{
		if ('Place' === $entityType) {
			return 'country' === (string) ($properties['place_kind'] ?? '') ? 'Country' : 'Place';
		}
		if ('Thing' === $entityType) {
			$type = (string) ($properties['thing_type'] ?? '');
			return isset(self::BY_TYPE[$type]) ? $type : 'Thing';
		}
		return isset(self::BY_TYPE[$entityType]) ? $entityType : 'Thing';
	}

	/**
	 * Properties allowed for a Schema.org type.
	 *
	 * @param string $schemaType Schema.org type.
	 *
	 * @return string[]
	 */
	public static function allowedKeys(string $schemaType): array
	{
		$keys = self::COMMON;
		$type = $schemaType;
		while ('' !== $type) {
			$keys = array_merge($keys, self::BY_TYPE[$type] ?? []);
			$type = self::PARENT[$type] ?? '';
		}
		return array_values(array_unique($keys));
	}

	/**
	 * Whether an AEG value of the key may be replaced by the editor's one.
	 *
	 * @param string $key Property.
	 *
	 * @return bool
	 */
	public static function overrides(string $key): bool
	{
		return in_array($key, self::OVERRIDES, true);
	}

	/**
	 * Parse the form field: the cleaned properties, errors for the editor.
	 *
	 * @param string   $json       Field value.
	 * @param string   $schemaType Schema.org type of the entry.
	 * @param string[] $errors     Collected error messages.
	 *
	 * @return array<string, mixed>
	 */
	public static function parse(string $json, string $schemaType, array &$errors): array
	{
		$json = trim($json);
		if ('' === $json) {
			return [];
		}
		if (mb_strlen($json, 'UTF-8') > self::MAX_LENGTH) {
			$errors[] = sprintf(
				/* translators: %d: maximum number of characters. */
				__('Additional markup: too long (up to %d characters).', 'aeg-for-wordpress'),
				self::MAX_LENGTH
			);
			return [];
		}

		$data = json_decode($json, true);
		if (! is_array($data) || ($data !== [] && array_is_list($data))) {
			$errors[] = JSON_ERROR_NONE !== json_last_error()
				? sprintf(
					/* translators: %s: technical reason from the JSON parser. */
					__('Additional markup: the JSON is not valid (%s). Check the quotes, commas and braces.', 'aeg-for-wordpress'),
					json_last_error_msg()
				)
				: __('Additional markup: an object in curly braces {…} is expected.', 'aeg-for-wordpress');
			return [];
		}

		$allowed = self::allowedKeys($schemaType);
		$clean   = [];
		foreach ($data as $key => $value) {
			$key = (string) $key;
			if (in_array($key, self::COMMERCE, true)) {
				$errors[] = sprintf(
					/* translators: %s: property name. */
					__('Additional markup: "%s" is not used here — price, rating and reviews belong to the product page of a shop (WooCommerce, the SEO plugin).', 'aeg-for-wordpress'),
					$key
				);
				continue;
			}
			if ('' === $key || '@' === $key[0]) {
				$errors[] = __('Additional markup: "@id", "@type" and "@context" are set by AEG. Name a related object instead: {"@type": "Person", "name": "…"}.', 'aeg-for-wordpress');
				continue;
			}
			if (in_array($key, self::MANAGED, true)) {
				$errors[] = sprintf(
					/* translators: %s: property name. */
					__('Additional markup: "%s" is filled by its own field or by AEG — use that field.', 'aeg-for-wordpress'),
					$key
				);
				continue;
			}
			if (! in_array($key, $allowed, true)) {
				$errors[] = sprintf(
					/* translators: 1: property name, 2: Schema.org type, 3: allowed properties. */
					__('Additional markup: "%1$s" does not fit the type %2$s. Allowed: %3$s.', 'aeg-for-wordpress'),
					$key,
					$schemaType,
					implode(', ', $allowed)
				);
				continue;
			}
			$value = self::cleanValue($value, 1, $errors);
			if (null !== $value) {
				$clean[$key] = $value;
			}
		}

		// The same mistake in several places is named once.
		$errors = array_values(array_unique($errors));

		return $clean;
	}

	/**
	 * Properties for the markup: what parse() would keep for the type now,
	 * without messages (the type of the entry may have changed since).
	 *
	 * @param mixed  $data       Stored properties.
	 * @param string $schemaType Schema.org type of the node.
	 *
	 * @return array<string, mixed>
	 */
	public static function filter(mixed $data, string $schemaType): array
	{
		if (! is_array($data) || [] === $data || array_is_list($data)) {
			return [];
		}
		$allowed = self::allowedKeys($schemaType);
		$ignored = [];
		$clean   = [];
		foreach ($data as $key => $value) {
			$key = (string) $key;
			if (! in_array($key, $allowed, true) || in_array($key, self::MANAGED, true) || in_array($key, self::COMMERCE, true)) {
				continue;
			}
			$value = self::cleanValue($value, 1, $ignored);
			if (null !== $value) {
				$clean[$key] = $value;
			}
		}
		return $clean;
	}

	/**
	 * Clean one value: text without tags, numbers, true/false, lists and
	 * nested objects (allowed @type, no @id / @context), limited depth.
	 *
	 * @param mixed    $value  Value.
	 * @param int      $depth  Current depth.
	 * @param string[] $errors Collected error messages.
	 *
	 * @return mixed|null Null = dropped.
	 */
	private static function cleanValue(mixed $value, int $depth, array &$errors): mixed
	{
		if (is_string($value)) {
			$text = trim(function_exists('wp_strip_all_tags') ? wp_strip_all_tags($value) : strip_tags($value));
			return '' === $text ? null : mb_substr($text, 0, self::MAX_STRING, 'UTF-8');
		}
		if (is_int($value) || is_float($value) || is_bool($value)) {
			return $value;
		}
		if (! is_array($value) || [] === $value) {
			return null;
		}
		if ($depth >= self::MAX_DEPTH) {
			$errors[] = sprintf(
				/* translators: %d: maximum nesting. */
				__('Additional markup: nesting deeper than %d levels is not kept.', 'aeg-for-wordpress'),
				self::MAX_DEPTH
			);
			return null;
		}

		$out = [];
		if (array_is_list($value)) {
			foreach ($value as $item) {
				$item = self::cleanValue($item, $depth + 1, $errors);
				if (null !== $item) {
					$out[] = $item;
				}
			}
			return [] === $out ? null : $out;
		}

		foreach ($value as $key => $item) {
			$key = (string) $key;
			if ('@type' === $key) {
				if (! is_string($item) || ! in_array($item, self::NESTED_TYPES, true)) {
					$errors[] = sprintf(
						/* translators: 1: nested type, 2: allowed types. */
						__('Additional markup: nested type "%1$s" is not supported. Allowed: %2$s.', 'aeg-for-wordpress'),
						is_string($item) ? $item : '?',
						implode(', ', self::NESTED_TYPES)
					);
					return null;
				}
				$out['@type'] = $item;
				continue;
			}
			if ('' === $key || '@' === $key[0]) {
				$errors[] = __('Additional markup: "@id", "@type" and "@context" are set by AEG. Name a related object instead: {"@type": "Person", "name": "…"}.', 'aeg-for-wordpress');
				continue;
			}
			$item = self::cleanValue($item, $depth + 1, $errors);
			if (null !== $item) {
				$out[$key] = $item;
			}
		}

		return ([] === $out || ['@type'] === array_keys($out)) ? null : $out;
	}

	/**
	 * Example for the form, per Schema.org type (pretty JSON).
	 *
	 * @param string $schemaType Schema.org type.
	 *
	 * @return string
	 */
	public static function example(string $schemaType): string
	{
		$examples = [
			'Person'        => [
				'birthDate' => '1965-04-12',
				'alumniOf'  => [ '@type' => 'EducationalOrganization', 'name' => 'Минское суворовское военное училище' ],
			],
			'Organization'  => [
				'address'     => [ '@type' => 'PostalAddress', 'streetAddress' => 'ул. Примерная, 1', 'addressLocality' => 'Минск', 'addressCountry' => 'BY' ],
				'telephone'   => '+375 17 000-00-00',
				'foundingDate' => '1953',
			],
			'Place'         => [
				'address' => [ '@type' => 'PostalAddress', 'streetAddress' => 'ул. Примерная, 1', 'addressLocality' => 'Минск' ],
			],
			'Country'       => [ 'alternateName' => 'Беларусь' ],
			'Thing'         => [ 'alternateName' => 'Другое название', 'identifier' => 'Код модели' ],
			'DefinedTerm'   => [ 'alternateName' => 'Knowledge Graph' ],
			'Vehicle'       => [
				'manufacturer'       => [ '@type' => 'Organization', 'name' => 'Название завода' ],
				'additionalProperty' => [ [ '@type' => 'PropertyValue', 'name' => 'Масса', 'value' => 46, 'unitText' => 'т' ] ],
			],
			'VisualArtwork' => [
				'creator'        => [ '@type' => 'Person', 'name' => 'Иван Шишкин' ],
				'dateCreated'    => '1889',
				'artMedium'      => 'масло',
				'artworkSurface' => 'холст',
			],
			'Book'          => [
				'author'        => [ '@type' => 'Person', 'name' => 'Лев Толстой' ],
				'numberOfPages' => 1300,
			],
			'CreativeWork'  => [
				'creator'     => [ '@type' => 'Person', 'name' => 'Имя автора' ],
				'dateCreated' => '2020',
			],
		];
		$example = $examples[$schemaType] ?? $examples['Thing'];
		return (string) wp_json_encode($example, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
	}
}
