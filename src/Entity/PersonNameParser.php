<?php
/**
 * Person name from a post title (alpha24, Dictionary → People from post
 * titles).
 *
 * Many sites keep a post about each person whose title is the full name:
 * "Благодаров Егор Михайлович", also after a rank or a word like "Умер"
 * ("Капитан Вихров Анатолий Николаевич", "Умер Галезник Виталий
 * Петрович") or in the order first name, patronymic, surname
 * ("Подполковник Юрий Иванович Кизенков"). parse() finds such a name and
 * returns it as a Dictionary entry: canonical "Surname First Patronymic"
 * (the order PersonDetector::parseNameParts() expects) and the usual
 * spellings as variants ("Егор Благодаров", "Егор Михайлович Благодаров",
 * "Благодаров Е. М.", "Е. М. Благодаров", "Благодаров Е.М.", "Е.М.
 * Благодаров"); case forms come from WordForms.
 *
 * Only a name with a patronymic in the nominative is recognized (the
 * patronymic marks where the name is): titles like "Алексей Харламов:
 * «…»", "Памяти Сергея Андреевича Грекова" or "Мальков Д.К." return null
 * — such people are added by hand.
 *
 * @package AEG\Entity
 * @since   1.0.0-alpha24
 */

declare(strict_types=1);

namespace AEG\Entity;

final class PersonNameParser
{
	/**
	 * Words before a name that are not part of it (lower case): ranks,
	 * "умер", "памяти"…
	 */
	private const SKIP_WORDS = [
		'умер', 'умерла', 'погиб', 'погибла', 'ушел', 'ушёл', 'ушла', 'скончался', 'скончалась',
		'памяти', 'вспоминаем', 'поздравляем', 'прощание', 'награжден', 'награждён', 'назначен',
		'генерал', 'генерал-майор', 'генерал-лейтенант', 'генерал-полковник', 'маршал',
		'адмирал', 'вице-адмирал', 'контр-адмирал', 'полковник', 'подполковник', 'майор',
		'капитан', 'старший', 'лейтенант', 'прапорщик', 'сержант', 'старшина', 'рядовой',
		'курсант', 'суворовец', 'первосуворовец', 'кадет', 'выпускник', 'выпускница', 'герой',
		'профессор', 'доктор', 'академик', 'депутат', 'посол', 'министр', 'ветеран',
		'командир', 'начальник', 'заместитель', 'преподаватель', 'учитель', 'воспитатель',
	];

	/**
	 * Comparison key of the name in a post title per post ID (one request).
	 *
	 * @var array<int, string>
	 */
	private static array $titleKeys = [];

	/**
	 * Filter `aeg_entity_link_default_context` (alpha24): the person named in
	 * the post title is its main topic — "Ефремов Виктор Кириллович", "Умер
	 * Леонид Владимирович Крюков" → about instead of mentions. The title name
	 * is compared with the entity name and its aliases (Dictionary variants),
	 * in any letter case, е = ё. A choice made in the AEG box of the post
	 * still wins (Hooks::persistEntities()).
	 *
	 * @param mixed $context Default link context.
	 * @param mixed $entity  Detected entity.
	 * @param mixed $postId  Post ID.
	 *
	 * @return mixed
	 */
	public static function titleLinkContext(mixed $context, mixed $entity, mixed $postId): mixed
	{
		if ('mentions' !== $context || ! $entity instanceof Entity || 'Person' !== $entity->getType()) {
			return $context;
		}

		$key = self::titleKey((int) $postId);

		if ($key === '') {
			return $context;
		}

		$names      = [ $entity->getName() ];
		$properties = $entity->getProperties();

		if (isset($properties['aliases']) && is_array($properties['aliases'])) {
			foreach ($properties['aliases'] as $alias) {
				if (is_string($alias)) {
					$names[] = $alias;
				}
			}
		}

		foreach ($names as $name) {
			if (self::key($name) === $key) {
				return 'about';
			}
		}

		return $context;
	}

	/**
	 * Key of the name in the title of a post, '' when the title names nobody.
	 *
	 * @param int $postId Post ID.
	 *
	 * @return string
	 */
	private static function titleKey(int $postId): string
	{
		if ($postId < 1 || ! function_exists('get_post_field')) {
			return '';
		}

		if (! array_key_exists($postId, self::$titleKeys)) {
			$title = (string) get_post_field('post_title', $postId, 'raw');
			$name  = $title !== '' ? self::parse($title) : null;

			self::$titleKeys[ $postId ] = null === $name ? '' : self::key($name['canonical']);
		}

		return self::$titleKeys[ $postId ];
	}

	/**
	 * Comparison key of a name: lower case, е = ё, collapsed whitespace.
	 *
	 * @param string $name Name.
	 *
	 * @return string
	 */
	private static function key(string $name): string
	{
		$key = str_replace('ё', 'е', mb_strtolower(trim($name), 'UTF-8'));

		return trim((string) preg_replace('/\s+/u', ' ', $key));
	}

	/**
	 * Dictionary entry for the person named in a title, or null.
	 *
	 * @param string $title Post title (plain text or with HTML entities).
	 *
	 * @return array{canonical: string, variants: string[]}|null
	 */
	public static function parse(string $title): ?array
	{
		$title = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$title = (string) preg_replace('/<[^>]*>/u', ' ', $title);

		// "Гуща (Анисимов) Игорь Михайлович" → "Гуща Игорь Михайлович".
		$title = (string) preg_replace('/\s*\([^)]*\)/u', ' ', $title);

		// A spaced hyphen is a dash.
		$title = (string) preg_replace('/\s[-‐-―]\s/u', ' — ', $title);

		$segments = preg_split('/[:;,.!?«»"„“”—–]+/u', $title) ?: [];

		foreach ($segments as $segment) {
			$words = preg_split('/\s+/u', trim($segment), -1, PREG_SPLIT_NO_EMPTY) ?: [];
			$name  = self::nameIn($words);

			if (null !== $name) {
				return $name;
			}
		}

		return null;
	}

	/**
	 * Name in the words of one title segment, or null.
	 *
	 * @param string[] $words Words.
	 *
	 * @return array{canonical: string, variants: string[]}|null
	 */
	private static function nameIn(array $words): ?array
	{
		$count = count($words);
		$p     = -1;

		// The last patronymic-like word (index ≥ 1): "Умер Гришкевич Валерий
		// Григорьевич" — the surname Гришкевич also looks like one.
		for ($i = $count - 1; $i >= 1; $i--) {
			if (self::isNameWord($words[ $i ]) && self::isPatronymic($words[ $i ])) {
				$p = $i;
				break;
			}
		}

		if ($p < 1) {
			return null;
		}

		$surname = '';
		$first   = '';
		$middle  = '';

		if (
			$p >= 2
			&& self::isNameWord($words[ $p - 1 ])
			&& self::isPatronymic($words[ $p - 1 ])
			&& self::isName($words[ $p - 2 ])
		) {
			// "Сергей Петрович Карпович": the surname looks like a patronymic.
			[ $first, $middle, $surname ] = [ $words[ $p - 2 ], $words[ $p - 1 ], $words[ $p ] ];
		} elseif ($p + 1 < $count && self::isName($words[ $p + 1 ]) && self::isName($words[ $p - 1 ])) {
			// "Подполковник Юрий Иванович Кизенков".
			[ $first, $middle, $surname ] = [ $words[ $p - 1 ], $words[ $p ], $words[ $p + 1 ] ];
		} elseif ($p >= 2 && self::isName($words[ $p - 2 ]) && self::isName($words[ $p - 1 ])) {
			// "Благодаров Егор Михайлович", "Капитан Вихров Анатолий Николаевич".
			[ $surname, $first, $middle ] = [ $words[ $p - 2 ], $words[ $p - 1 ], $words[ $p ] ];
		} else {
			return null;
		}

		if (self::isPatronymic($first)) {
			return null;
		}

		$i1 = mb_substr($first, 0, 1, 'UTF-8') . '.';
		$i2 = mb_substr($middle, 0, 1, 'UTF-8') . '.';

		return [
			'canonical' => $surname . ' ' . $first . ' ' . $middle,
			'variants'  => [
				$first . ' ' . $surname,
				$first . ' ' . $middle . ' ' . $surname,
				$surname . ' ' . $i1 . ' ' . $i2,
				$i1 . ' ' . $i2 . ' ' . $surname,
				$surname . ' ' . $i1 . $i2,
				$i1 . $i2 . ' ' . $surname,
			],
		];
	}

	/**
	 * A capitalized Cyrillic word (hyphenated parts too): Иванов,
	 * Римский-Корсаков.
	 *
	 * @param string $word Word.
	 *
	 * @return bool
	 */
	private static function isNameWord(string $word): bool
	{
		return preg_match('/^[А-ЯЁІЇЄЎҐ][а-яёіїєўґ]+(?:-[А-ЯЁІЇЄЎҐ][а-яёіїєўґ]+)?$/u', $word) === 1;
	}

	/**
	 * A name word that is not a rank or another skipped word.
	 *
	 * @param string $word Word.
	 *
	 * @return bool
	 */
	private static function isName(string $word): bool
	{
		return self::isNameWord($word)
			&& ! in_array(mb_strtolower($word, 'UTF-8'), self::SKIP_WORDS, true);
	}

	/**
	 * Patronymic in the nominative: -ович / -евич / -ич, -овна / -евна,
	 * -ична (at least 5 letters).
	 *
	 * @param string $word Word.
	 *
	 * @return bool
	 */
	private static function isPatronymic(string $word): bool
	{
		$lower = mb_strtolower($word, 'UTF-8');

		return mb_strlen($lower, 'UTF-8') >= 5
			&& preg_match('/(?:ич|вна|ична)$/u', $lower) === 1;
	}
}
