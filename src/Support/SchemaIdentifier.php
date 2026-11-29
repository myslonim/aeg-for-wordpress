<?php
/**
 * Stable Schema.org identifier of an entity (alpha27, "variant Г").
 *
 * The JSON-LD @id of an entity is a hash URI at the site root:
 *   https://{domain}/#entity-{category}-{slug}
 * (Schema.org and AI-blocks instruction v2.3.9, step 6; AFES 27.6). The
 * part after "#entity-" — the schema id, e.g. "person-kravchenko-andrej-
 * vladimirovich" — is stored once in the entity metadata (META_KEY) and
 * is not changed by a rename: an identifier must survive the entity's
 * life cycle and must not depend on the storage (the numeric row id of
 * the former {home}/entity/{id} changed on a reinstall, and that URL
 * answered 404). The editor may change it on the entity card, e.g. to
 * match a hand-written Entity Graph ("country-ukraine").
 *
 * Slug: the site's own transliteration first — sanitize_title(), which a
 * transliteration plugin (Cyrlitera, Cyr-To-Lat…) hooks, so the slug
 * matches the permalinks of the site ("kravchenko-andrej-vladimirovich");
 * without such a plugin WordPress keeps the Cyrillic (percent-encoded),
 * and the built-in table below is used instead.
 *
 * @package AEG\Support
 * @since   1.0.0-alpha27
 */

declare(strict_types=1);

namespace AEG\Support;

final class SchemaIdentifier
{
	/** Entity metadata key holding the schema id. */
	public const META_KEY = 'schema_id';

	/** Categories of the instruction v2.3.9 (closed list), by entity type. */
	private const CATEGORIES = [
		'Person'       => 'person',
		'Organization' => 'organization',
		'Place'        => 'place',
		'Event'        => 'event',
		'Thing'        => 'thing',
		'DefinedTerm'  => 'definedterm',
	];

	/** Every category accepted in a schema id (country: a Place of kind country). */
	private const ALLOWED = [ 'person', 'organization', 'place', 'country', 'event', 'thing', 'definedterm' ];

	/** Longest slug part, cut at a hyphen. */
	private const MAX_SLUG = 90;

	/** Built-in transliteration (Russian, Belarusian, Ukrainian letters). */
	private const TABLE = [
		'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'yo',
		'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'j', 'к' => 'k', 'л' => 'l', 'м' => 'm',
		'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
		'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shch', 'ъ' => '',
		'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
		'і' => 'i', 'ў' => 'u', 'є' => 'ye', 'ї' => 'yi', 'ґ' => 'g',
	];

	/** Upper-case Cyrillic to lower case (only without mbstring). */
	private const UPPER = [
		'А' => 'а', 'Б' => 'б', 'В' => 'в', 'Г' => 'г', 'Д' => 'д', 'Е' => 'е', 'Ё' => 'ё',
		'Ж' => 'ж', 'З' => 'з', 'И' => 'и', 'Й' => 'й', 'К' => 'к', 'Л' => 'л', 'М' => 'м',
		'Н' => 'н', 'О' => 'о', 'П' => 'п', 'Р' => 'р', 'С' => 'с', 'Т' => 'т', 'У' => 'у',
		'Ф' => 'ф', 'Х' => 'х', 'Ц' => 'ц', 'Ч' => 'ч', 'Ш' => 'ш', 'Щ' => 'щ', 'Ъ' => 'ъ',
		'Ы' => 'ы', 'Ь' => 'ь', 'Э' => 'э', 'Ю' => 'ю', 'Я' => 'я',
		'І' => 'і', 'Ў' => 'ў', 'Є' => 'є', 'Ї' => 'ї', 'Ґ' => 'ґ',
	];

	/**
	 * Category of an entity for its schema id.
	 *
	 * @param string               $type       Entity type (Person, Organization, Place…).
	 * @param array<string, mixed> $properties Entity metadata (place_kind).
	 *
	 * @return string
	 */
	public static function category(string $type, array $properties = []): string
	{
		if ('Place' === $type && 'country' === (string) ($properties['place_kind'] ?? '')) {
			return 'country';
		}

		if (isset(self::CATEGORIES[$type])) {
			return self::CATEGORIES[$type];
		}

		$lower = strtolower((string) preg_replace('/[^A-Za-z]/', '', $type));

		// Closed list (instruction v2.3.9): any other type is a Thing.
		return in_array($lower, self::ALLOWED, true) ? $lower : 'thing';
	}

	/**
	 * Proposed schema id for a new entity: {category}-{slug of the name}.
	 *
	 * @param string               $type       Entity type.
	 * @param string               $name       Canonical name.
	 * @param array<string, mixed> $properties Entity metadata.
	 *
	 * @return string
	 */
	public static function propose(string $type, string $name, array $properties = []): string
	{
		$slug = self::slug($name);
		if ($slug === '') {
			$slug = 'n' . substr(md5($name), 0, 8);
		}

		return self::category($type, $properties) . '-' . $slug;
	}

	/**
	 * First free variant of a schema id: the id itself, then -2, -3…
	 *
	 * @param string   $schemaId Proposed id.
	 * @param callable $isTaken  fn(string $id): bool.
	 *
	 * @return string
	 */
	public static function unique(string $schemaId, callable $isTaken): string
	{
		$candidate = $schemaId;
		for ($n = 2; $isTaken($candidate) && $n < 1000; $n++) {
			$candidate = $schemaId . '-' . $n;
		}

		return $candidate;
	}

	/**
	 * Whether a value is a well-formed schema id ({allowed category}-{slug}).
	 *
	 * @param string $schemaId Value.
	 *
	 * @return bool
	 */
	public static function isValid(string $schemaId): bool
	{
		if (strlen($schemaId) > 120 || 1 !== preg_match('/^([a-z]+)-[a-z0-9]+(?:-[a-z0-9]+)*$/', $schemaId, $m)) {
			return false;
		}

		return in_array($m[1], self::ALLOWED, true);
	}

	/**
	 * Clean an edited value: lower case, spaces and underscores to hyphens.
	 *
	 * @param string $value Raw value.
	 *
	 * @return string
	 */
	public static function clean(string $value): string
	{
		$value = strtolower(trim($value));
		$value = (string) preg_replace('/[\s_]+/', '-', $value);
		$value = (string) preg_replace('/-+/', '-', $value);

		return trim($value, '-');
	}

	/**
	 * Latin slug of a name (see the class comment).
	 *
	 * @param string $name Name.
	 *
	 * @return string Lower case a-z, 0-9 and single hyphens; '' when nothing is left.
	 */
	public static function slug(string $name): string
	{
		$slug = '';

		if (function_exists('sanitize_title')) {
			$candidate = (string) sanitize_title($name);
			if (1 === preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $candidate)) {
				$slug = $candidate;
			}
		}

		if ($slug === '') {
			$lower = function_exists('mb_strtolower')
				? mb_strtolower($name, 'UTF-8')
				: strtr(strtolower($name), self::UPPER);
			$lower = strtr($lower, self::TABLE);
			if (function_exists('remove_accents')) {
				$lower = remove_accents($lower);
			}
			$slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($lower)), '-');
		}

		if (strlen($slug) > self::MAX_SLUG) {
			$cut  = substr($slug, 0, self::MAX_SLUG);
			$dash = strrpos($cut, '-');
			$slug = rtrim(false !== $dash && $dash > 20 ? substr($cut, 0, $dash) : $cut, '-');
		}

		return $slug;
	}
}
