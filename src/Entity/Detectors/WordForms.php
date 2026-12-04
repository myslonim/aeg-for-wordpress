<?php
/**
 * Russian case forms for dictionary matching (alpha24).
 *
 * The detectors used to find a dictionary variant only in its exact
 * spelling: "в Москве", "Минска" or "Вооружённых сил Республики
 * Беларусь" never matched "Москва", "Минск", "Вооружённые Силы
 * Республики Беларусь". WordForms builds the case forms (genitive,
 * dative, accusative, instrumental, prepositional) of a Cyrillic variant
 * by ending rules and matches the variant together with its forms:
 *
 * - places and organizations: the leading adjectives and the first noun
 *   decline, the rest of the name stays ("Министерства обороны
 *   Российской Федерации", "Республики Беларусь", "Минской области");
 * - persons: every word of the name declines, initials stay
 *   ("Хренина Виктора Геннадьевича", "В. Г. Хренину");
 * - abbreviations (ООН, ВС РФ), Latin words, words with digits or dots,
 *   words shorter than 3 letters and words that do not decline
 *   (Лукашенко, Гродно, Минобороны) keep their spelling;
 * - a form of a one-word variant must keep the variant's capital first
 *   letter ("Мире" for "Мир", never "в мире"); the variant itself still
 *   matches in any letter case, as before;
 * - 1.0.0-beta4: a variant written in capitals only (UN, ООН, ВС РФ) is
 *   found in capitals only, for every kind ("UN" is not the word "un");
 *   add a spelling in another case as a variant of its own ("Нато");
 * - е and ё are interchangeable (Вооружённые = Вооруженные), a space also
 *   matches a non-breaking space;
 * - alpha26, hyphen: a name is not found as the second half of a compound
 *   ("Западное оперативное командование" inside "Северо-Западного…",
 *   "Восточная Азия" inside "Юго-Восточная Азия": after a first part from
 *   COMPOUND_PREFIXES and a hyphen) nor as the first half of a word
 *   continued in lower case ("Москва" in "Москва-река", "Трамп" in
 *   "Трамп-младший"). Names joined by a hyphen as a route or a pair stay
 *   found ("Минск-Москва", "Гродно-Минск"), as does "Петербург" in
 *   "Санкт-Петербург" (the same city). Dashes (–, —) are not hyphens.
 *
 * Rules, not a dictionary: a form that does not exist in Russian may be
 * generated (it never occurs in a text, so it matches nothing). Fleeting
 * vowels (Орёл → Орла) and adjectives made from a name (Минское) are not
 * produced — add such spellings as variants. Filter
 * `aeg_entity_variant_forms` adjusts the forms of a variant (return [] to
 * match the exact spelling only).
 *
 * Quick check (alpha24, for Dictionaries with hundreds of people): before
 * the regular expression of a variant runs, the lower-cased text must
 * contain a piece of at least one of its spellings (mayOccur()); absent
 * names cost a substring search instead of a regular expression.
 *
 * @package AEG\Entity\Detectors
 * @since   1.0.0-alpha24
 */

declare(strict_types=1);

namespace AEG\Entity\Detectors;

final class WordForms
{
	/** Kind of a person name: every word declines. */
	public const PERSON = 'person';

	/** Kind of a place or organization name: adjectives + first noun decline. */
	public const NAME = 'name';

	/**
	 * alpha28: kind of a term (Site Dictionary tab "Terms", DefinedTerm):
	 * declines like NAME, but a form keeps no capital ("граф знаний",
	 * "графа знаний" — terms are common words); a variant written in
	 * capitals only (RAG, ООН, JSON-LD) matches in capitals only.
	 */
	public const TERM = 'term';

	/** alpha28: a term with "exact spelling only": no case forms, letter case kept. */
	public const TERM_EXACT = 'term-exact';

	/** Cases generated, in this order. */
	private const CASES = [ 'gen', 'dat', 'acc', 'ins', 'prep' ];

	/** Words shorter than this (in letters) keep their spelling. */
	private const MIN_LETTERS = 3;

	/** Forms of one variant at most. */
	private const MAX_FORMS = 60;

	/** Word combinations of one case at most. */
	private const MAX_PER_CASE = 12;

	/** Letters г к х. */
	private const VELAR = [ 'г', 'к', 'х' ];

	/** Letters ж ш ч щ. */
	private const HUSH = [ 'ж', 'ш', 'ч', 'щ' ];

	/** Russian vowels. */
	private const VOWELS = [ 'а', 'е', 'ё', 'и', 'о', 'у', 'ы', 'э', 'ю', 'я' ];

	/**
	 * alpha26: first parts of hyphenated compound names (lower case; matched
	 * in any case). A closed list on purpose: a place name ending in -о
	 * ("Гродно-Минск") must not block the name after it.
	 */
	private const COMPOUND_PREFIXES = [
		'северо', 'юго', 'западно', 'восточно', 'южно', 'северно',
		'центрально', 'средне', 'ближне', 'дальне', 'нижне', 'верхне',
	];

	/** alpha26: hyphen characters — hyphen-minus, U+2010, U+2011 (not dashes). */
	private const HYPHENS = [ '-', "\u{2010}", "\u{2011}" ];

	/** alpha26: lookbehind built from COMPOUND_PREFIXES × HYPHENS (one request). */
	private static string $compoundGuard = '';

	/**
	 * Forms per kind and variant (one request).
	 *
	 * @var array<string, string[]>
	 */
	private static array $forms = [];

	/**
	 * Regular expressions per kind and variant (one request).
	 *
	 * @var array<string, string>
	 */
	private static array $patterns = [];

	/**
	 * Quick-check fragments per kind and variant (one request), see mayOccur().
	 *
	 * @var array<string, string[]>
	 */
	private static array $anchors = [];

	/** Text of the last match() call and its folded copy (see haystack()). */
	private static string $haystackSource = '';

	private static string $haystack = '';

	/**
	 * Variants found in the text in any case form, in the order of $variants.
	 *
	 * @param string  $text     Source text.
	 * @param mixed[] $variants Dictionary variants.
	 * @param string  $kind     self::PERSON or self::NAME.
	 *
	 * @return string[] Matched variants (as given).
	 */
	public static function match(string $text, array $variants, string $kind = self::NAME): array
	{
		$matched = [];

		if ($text === '') {
			return $matched;
		}

		$haystack = self::haystack($text);

		foreach ($variants as $variant) {
			if (! is_scalar($variant)) {
				continue;
			}

			$variant = (string) $variant;

			if ($variant === '' || in_array($variant, $matched, true)) {
				continue;
			}

			// alpha24: skip the regular expression when no spelling can occur.
			if (! self::mayOccur($haystack, $variant, $kind)) {
				continue;
			}

			$pattern = self::pattern($variant, $kind);

			if ($pattern !== '' && preg_match($pattern, $text) === 1) {
				$matched[] = $variant;
			}
		}

		return $matched;
	}

	/**
	 * Case forms of a variant, without the variant itself.
	 *
	 * @param string $variant Dictionary variant.
	 * @param string $kind    self::PERSON or self::NAME.
	 *
	 * @return string[]
	 */
	public static function forms(string $variant, string $kind = self::NAME): array
	{
		$variant = self::clean($variant);

		// alpha28: exact spelling and capital-only variants of a term have no forms.
		if (self::TERM_EXACT === $kind || (self::TERM === $kind && self::isCapitalsOnly($variant))) {
			return [];
		}

		$kind    = self::PERSON === $kind ? self::PERSON : self::NAME;
		$key     = $kind . '|' . $variant;

		if (isset(self::$forms[$key])) {
			return self::$forms[$key];
		}

		$forms = [];

		if ($variant !== '' && preg_match('/\p{Cyrillic}/u', $variant) === 1) {
			$words = explode(' ', $variant);
			$forms = self::PERSON === $kind ? self::personForms($words) : self::nameForms($words);
		}

		$forms = array_slice(array_values(array_diff(array_unique($forms), [ $variant ])), 0, self::MAX_FORMS);

		/**
		 * Filters the case forms AEG matches for a dictionary variant (the
		 * variant itself always matches).
		 *
		 * @param string[] $forms   Generated forms.
		 * @param string   $variant Dictionary variant.
		 * @param string   $kind    'person' or 'name' (place, organization).
		 */
		$filtered = function_exists('apply_filters')
			? apply_filters('aeg_entity_variant_forms', $forms, $variant, $kind)
			: $forms;

		$clean    = [];
		$filtered = is_array($filtered) ? $filtered : [];

		foreach ($filtered as $form) {
			if (! is_string($form)) {
				continue;
			}

			$form = self::clean($form);

			if ($form !== '' && $form !== $variant && ! in_array($form, $clean, true)) {
				$clean[] = $form;
			}
		}

		self::$forms[$key] = $clean;

		return $clean;
	}

	/**
	 * Regular expression of a variant and its forms (Unicode word
	 * boundaries, as the detectors used before), or '' for an empty one.
	 *
	 * @param string $variant Dictionary variant.
	 * @param string $kind    self::PERSON or self::NAME.
	 *
	 * @return string
	 */
	private static function pattern(string $variant, string $kind): string
	{
		$key = $kind . '|' . $variant;

		if (isset(self::$patterns[$key])) {
			return self::$patterns[$key];
		}

		$clean   = self::clean($variant);
		$pattern = '';

		if ($clean !== '') {
			$isTerm       = self::TERM === $kind || self::TERM_EXACT === $kind;
			$oneWord      = ! str_contains($clean, ' ');
			$alternatives = [ self::fragment($clean, false) ];

			foreach (self::forms($clean, $kind) as $form) {
				// alpha28: a term form keeps no capital (terms are common words).
				$alternatives[] = self::fragment($form, $oneWord && ! $isTerm);
			}

			$body = implode('|', array_values(array_unique($alternatives)));

			// alpha28: exact spelling / capitals only — the letter case is kept.
			// 1.0.0-beta4: capitals only for every kind, not terms alone — the
			// built-in "UN" matched the word "un", a "ГАЗ" entry matched "газ".
			if (self::TERM_EXACT === $kind || self::isCapitalsOnly($clean)) {
				$body = '(?-i:' . $body . ')';
			}

			// alpha26: not the second half of a compound, not the first half of
			// a word continued in lower case after a hyphen (class comment).
			// alpha28: a term is found before a hyphen too ("RAG-системы",
			// "SEO-оптимизация" are about the term), except with exact spelling.
			$hyphenGuard = self::TERM === $kind ? '' : '(?!(?-i:[\x{2D}\x{2010}\x{2011}]\p{Ll}))';
			$pattern     = '/(?<![\p{L}\p{N}])' . self::compoundGuard() . '(?:'
				. $body
				. ')(?![\p{L}\p{N}])' . $hyphenGuard . '/ui';
		}

		self::$patterns[$key] = $pattern;

		return $pattern;
	}

	/**
	 * Folded copy of the text (lower case, ё → е), kept for the next call:
	 * a detector calls match() once per dictionary entry with the same text.
	 *
	 * @param string $text Source text.
	 *
	 * @return string
	 */
	private static function haystack(string $text): string
	{
		if ($text !== self::$haystackSource || self::$haystack === '') {
			self::$haystackSource = $text;
			self::$haystack       = self::fold($text);
		}

		return self::$haystack;
	}

	/**
	 * Lower case, ё → е.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function fold(string $text): string
	{
		return str_replace('ё', 'е', mb_strtolower($text, 'UTF-8'));
	}

	/**
	 * Quick check before the regular expression: whether the folded text
	 * contains the anchor of at least one spelling (the variant or one of
	 * its forms). The anchor of a spelling is a piece of the spelling
	 * itself (its longest word part, see anchor()), so a text where the
	 * expression finds that spelling always contains it: the check never
	 * hides a match, it only skips names that are absent (hundreds of
	 * people in a Dictionary). A spelling whose anchor has other letters
	 * than Cyrillic and Latin ones disables the check for its variant.
	 *
	 * @param string $haystack Folded text.
	 * @param string $variant  Dictionary variant.
	 * @param string $kind     self::PERSON or self::NAME.
	 *
	 * @return bool
	 */
	private static function mayOccur(string $haystack, string $variant, string $kind): bool
	{
		$key = $kind . '|' . $variant;

		if (! isset(self::$anchors[ $key ])) {
			$clean   = self::clean($variant);
			$anchors = [];

			if ($clean !== '') {
				foreach (array_merge([ $clean ], self::forms($clean, $kind)) as $spelling) {
					$anchor = self::anchor($spelling);

					if ($anchor === '') {
						$anchors = [];
						break;
					}

					$anchors[ $anchor ] = true;
				}
			}

			self::$anchors[ $key ] = array_keys($anchors);
		}

		if (self::$anchors[ $key ] === []) {
			return true;
		}

		foreach (self::$anchors[ $key ] as $anchor) {
			if (str_contains($haystack, (string) $anchor)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Anchor of a spelling: its longest part between spaces and hyphens,
	 * folded, without the last two letters when longer than 4 (the forms of
	 * a word then share one anchor); '' when the part has other letters than
	 * Cyrillic, Latin and digits.
	 *
	 * @param string $spelling Spelling.
	 *
	 * @return string
	 */
	private static function anchor(string $spelling): string
	{
		$best  = '';
		$parts = preg_split('/[\s\-]+/u', self::fold($spelling));
		$parts = is_array($parts) ? $parts : [];

		foreach ($parts as $part) {
			if (mb_strlen($part, 'UTF-8') > mb_strlen($best, 'UTF-8')) {
				$best = $part;
			}
		}

		if ($best === '' || preg_match('/^[\p{Cyrillic}a-z0-9]+$/u', $best) !== 1) {
			return '';
		}

		$length = mb_strlen($best, 'UTF-8');

		return $length > 4 ? mb_substr($best, 0, $length - 2, 'UTF-8') : $best;
	}

	/**
	 * alpha26: negative lookbehind "not right after a compound first part
	 * and a hyphen" ("Северо-", "Юго-", …), in any letter case (/i).
	 *
	 * @return string
	 */
	private static function compoundGuard(): string
	{
		if (self::$compoundGuard === '') {
			$alternatives = [];

			foreach (self::COMPOUND_PREFIXES as $prefix) {
				foreach (self::HYPHENS as $hyphen) {
					// Each alternative has a fixed length, as a lookbehind requires.
					$alternatives[] = preg_quote($prefix . $hyphen, '/');
				}
			}

			// Checked only right after a hyphen (conditional group): elsewhere it costs nothing.
			self::$compoundGuard = '(?(?<=[\x{2D}\x{2010}\x{2011}])(?<!' . implode('|', $alternatives) . '))';
		}

		return self::$compoundGuard;
	}

	/**
	 * Regular expression fragment of one spelling.
	 *
	 * @param string $form         Spelling.
	 * @param bool   $exactCapital Whether a capital first letter must stay capital.
	 *
	 * @return string
	 */
	private static function fragment(string $form, bool $exactCapital): string
	{
		$first = mb_substr($form, 0, 1, 'UTF-8');
		$rest  = self::quote(mb_substr($form, 1, null, 'UTF-8'));

		if ($exactCapital && $first !== mb_strtolower($first, 'UTF-8')) {
			return '(?-i:' . self::quote($first) . ')' . $rest;
		}

		return self::quote($first) . $rest;
	}

	/**
	 * Escape text for the expression; е/ё interchangeable, a space matches
	 * any run of spaces (also non-breaking).
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function quote(string $text): string
	{
		return strtr(
			preg_quote($text, '/'),
			[
				' ' => '(?:\s|\x{00A0}|&nbsp;|&#160;)+',
				'е' => '[её]',
				'ё' => '[её]',
				'Е' => '[ЕЁ]',
				'Ё' => '[ЕЁ]',
			]
		);
	}

	/**
	 * alpha28: a spelling written in capitals only (at least two letters, no
	 * lower-case letter): RAG, ООН, JSON-LD, ВС РФ.
	 *
	 * @param string $text Spelling.
	 *
	 * @return bool
	 */
	private static function isCapitalsOnly(string $text): bool
	{
		return preg_match_all('/\p{Lu}/u', $text) >= 2 && preg_match('/\p{Ll}/u', $text) !== 1;
	}

	/**
	 * Trim and collapse whitespace ('' for invalid UTF-8).
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function clean(string $text): string
	{
		return trim((string) preg_replace('/\s+/u', ' ', $text));
	}

	/**
	 * Forms of a place or organization name: leading adjectives and the
	 * first noun decline, the words after it stay.
	 *
	 * @param string[] $words Words of the name.
	 *
	 * @return string[]
	 */
	private static function nameForms(array $words): array
	{
		$count  = count($words);
		$roles  = [];
		$plural = false;

		foreach ($words as $index => $word) {
			$isLast = $index === $count - 1;

			if (! $isLast && self::isAdjective($word)) {
				$roles[ $index ] = 'adj';
				$plural          = self::isPluralAdjective($word);
				continue;
			}

			if ($plural) {
				$roles[ $index ] = 'plural';
			} else {
				$roles[ $index ] = $count > 1 ? 'noun' : 'single';
			}

			break;
		}

		return self::combine($words, $roles, false);
	}

	/**
	 * Forms of a person name: every word declines (initials stay).
	 *
	 * @param string[] $words Words of the name.
	 *
	 * @return string[]
	 */
	private static function personForms(array $words): array
	{
		$roles = [];

		foreach (array_keys($words) as $index) {
			$roles[ $index ] = 'person';
		}

		return self::combine($words, $roles, true);
	}

	/**
	 * Combine the declined words case by case (all words of a form in the
	 * same case).
	 *
	 * @param string[]              $words  Words of the name.
	 * @param array<int, string>    $roles  Role per declining word.
	 * @param bool                  $person Whether the name is a person's.
	 *
	 * @return string[]
	 */
	private static function combine(array $words, array $roles, bool $person): array
	{
		$forms = [];

		foreach (self::CASES as $case) {
			$options = [];
			$changed = false;

			foreach ($words as $index => $word) {
				$declined = isset($roles[ $index ])
					? self::declineWord($word, $roles[ $index ], $case, $person)
					: [];

				if ($declined === []) {
					$options[] = [ $word ];
				} else {
					$options[] = $declined;
					$changed   = true;
				}
			}

			if (! $changed) {
				continue;
			}

			foreach (self::product($options) as $form) {
				$forms[] = $form;
			}
		}

		return $forms;
	}

	/**
	 * All word combinations (at most MAX_PER_CASE).
	 *
	 * @param array<int, string[]> $options Choices per word.
	 *
	 * @return string[]
	 */
	private static function product(array $options): array
	{
		$results = [ '' ];
		$first   = true;

		foreach ($options as $choices) {
			$next = [];

			foreach ($results as $prefix) {
				foreach ($choices as $choice) {
					$next[] = $first ? $choice : $prefix . ' ' . $choice;

					if (count($next) >= self::MAX_PER_CASE) {
						break 2;
					}
				}
			}

			$results = $next;
			$first   = false;
		}

		return $results;
	}

	/**
	 * Forms of one word in one case ([] when it keeps its spelling). In a
	 * hyphenated word one part declines: the last one (Санкт-Петербург →
	 * Санкт-Петербурга), or the first one before a lowercase middle part
	 * (Ростов-на-Дону → Ростова-на-Дону).
	 *
	 * @param string $word   Word.
	 * @param string $role   adj | noun | single | plural | person.
	 * @param string $case   gen | dat | acc | ins | prep.
	 * @param bool   $person Whether the name is a person's.
	 *
	 * @return string[]
	 */
	private static function declineWord(string $word, string $role, string $case, bool $person): array
	{
		if (str_contains($word, '-')) {
			$parts  = explode('-', $word);
			$lastId = count($parts) - 1;
			$target = $lastId;

			foreach ($parts as $index => $part) {
				if ($index > 0 && $index < $lastId && $part !== '' && $part === mb_strtolower($part, 'UTF-8')) {
					$target = 0;
					break;
				}
			}

			$result = [];

			foreach (self::declineWord($parts[ $target ], $role, $case, $person) as $form) {
				$copy            = $parts;
				$copy[ $target ] = $form;
				$result[]        = implode('-', $copy);
			}

			return $result;
		}

		if (! self::declinable($word)) {
			return [];
		}

		$lower = mb_strtolower($word, 'UTF-8');
		$tail  = mb_substr($lower, -2, 2, 'UTF-8');

		if ('adj' === $role) {
			return self::adjective($word, $lower, $case, $person);
		}

		if ('plural' === $role) {
			return self::plural($word, $lower, $case);
		}

		if (in_array($tail, [ 'ый', 'ой', 'ая', 'яя', 'ое', 'ее', 'ые' ], true)) {
			return self::adjective($word, $lower, $case, $person);
		}

		return self::noun($word, $lower, $role, $case, $person);
	}

	/**
	 * Whether a word may decline: Cyrillic letters only, at least
	 * MIN_LETTERS, not an abbreviation in capitals.
	 *
	 * @param string $word Word.
	 *
	 * @return bool
	 */
	private static function declinable(string $word): bool
	{
		return mb_strlen($word, 'UTF-8') >= self::MIN_LETTERS
			&& preg_match('/^\p{Cyrillic}+$/u', $word) === 1
			&& mb_strtoupper($word, 'UTF-8') !== $word;
	}

	/**
	 * Whether a word (not the last one of a name) is an adjective by its
	 * ending: Российская, Вооружённые, Великий, Северо-Западный. A word in
	 * -ние / -тие after a vowel is a noun (Управление, Развитие).
	 *
	 * @param string $word Word.
	 *
	 * @return bool
	 */
	private static function isAdjective(string $word): bool
	{
		$parts = explode('-', $word);
		$part  = (string) end($parts);
		$lower = mb_strtolower($part, 'UTF-8');

		if (mb_strlen($lower, 'UTF-8') < 4 || ! self::declinable($part)) {
			return false;
		}

		$tail = mb_substr($lower, -2, 2, 'UTF-8');

		if (in_array($tail, [ 'ый', 'ий', 'ой', 'ая', 'яя', 'ое', 'ее', 'ые' ], true)) {
			return true;
		}

		if ('ие' !== $tail) {
			return false;
		}

		$consonant = mb_substr($lower, -3, 1, 'UTF-8');
		$before    = mb_substr($lower, -4, 1, 'UTF-8');

		return ! (in_array($consonant, [ 'н', 'т' ], true) && in_array($before, self::VOWELS, true));
	}

	/**
	 * Whether an adjective is plural (-ые / -ие).
	 *
	 * @param string $word Word.
	 *
	 * @return bool
	 */
	private static function isPluralAdjective(string $word): bool
	{
		$tail = mb_substr(mb_strtolower($word, 'UTF-8'), -2, 2, 'UTF-8');

		return 'ые' === $tail || 'ие' === $tail;
	}

	/**
	 * Adjective forms (also adjectival names: Грозный, Толстой, Минская).
	 *
	 * @param string $word   Word.
	 * @param string $lower  Word in lowercase.
	 * @param string $case   Case.
	 * @param bool   $person Accusative of a person = genitive.
	 *
	 * @return string[]
	 */
	private static function adjective(string $word, string $lower, string $case, bool $person): array
	{
		$tail   = mb_substr($lower, -2, 2, 'UTF-8');
		$before = mb_substr($lower, -3, 1, 'UTF-8');
		$hard   = in_array($before, self::VELAR, true);
		$hushed = in_array($before, self::HUSH, true);

		switch ($tail) {
			case 'ый':
			case 'ой':
				$map = [
					'gen'  => [ 'ого' ],
					'dat'  => [ 'ому' ],
					'acc'  => $person ? [ 'ого' ] : [],
					'ins'  => ( $hard || $hushed ) ? [ 'им', 'ым' ] : [ 'ым' ],
					'prep' => [ 'ом' ],
				];
				break;
			case 'ий':
				$map = $hard
					? [ 'gen' => [ 'ого' ], 'dat' => [ 'ому' ], 'acc' => $person ? [ 'ого' ] : [], 'ins' => [ 'им' ], 'prep' => [ 'ом' ] ]
					: [ 'gen' => [ 'его' ], 'dat' => [ 'ему' ], 'acc' => $person ? [ 'его' ] : [], 'ins' => [ 'им' ], 'prep' => [ 'ем' ] ];
				break;
			case 'ая':
				$map = [ 'gen' => [ 'ой' ], 'dat' => [ 'ой' ], 'acc' => [ 'ую' ], 'ins' => [ 'ой', 'ою' ], 'prep' => [ 'ой' ] ];
				break;
			case 'яя':
				$map = [ 'gen' => [ 'ей' ], 'dat' => [ 'ей' ], 'acc' => [ 'юю' ], 'ins' => [ 'ей', 'ею' ], 'prep' => [ 'ей' ] ];
				break;
			case 'ое':
				$map = [ 'gen' => [ 'ого' ], 'dat' => [ 'ому' ], 'acc' => [], 'ins' => [ 'ым' ], 'prep' => [ 'ом' ] ];
				break;
			case 'ее':
				$map = [ 'gen' => [ 'его' ], 'dat' => [ 'ему' ], 'acc' => [], 'ins' => [ 'им' ], 'prep' => [ 'ем' ] ];
				break;
			case 'ые':
				$map = [ 'gen' => [ 'ых' ], 'dat' => [ 'ым' ], 'acc' => $person ? [ 'ых' ] : [], 'ins' => [ 'ыми' ], 'prep' => [ 'ых' ] ];
				break;
			case 'ие':
				$map = [ 'gen' => [ 'их' ], 'dat' => [ 'им' ], 'acc' => $person ? [ 'их' ] : [], 'ins' => [ 'ими' ], 'prep' => [ 'их' ] ];
				break;
			default:
				return [];
		}

		return self::attach(self::stem($word, 2), $map[ $case ] ?? []);
	}

	/**
	 * Plural noun after a plural adjective (Силы, Эмираты, войска).
	 *
	 * @param string $word  Word.
	 * @param string $lower Word in lowercase.
	 * @param string $case  Case.
	 *
	 * @return string[]
	 */
	private static function plural(string $word, string $lower, string $case): array
	{
		$last = mb_substr($lower, -1, 1, 'UTF-8');
		$stem = self::stem($word, 1);

		if ('ы' === $last || 'а' === $last) {
			$map = [ 'gen' => [ '', 'ов' ], 'dat' => [ 'ам' ], 'acc' => [], 'ins' => [ 'ами' ], 'prep' => [ 'ах' ] ];
		} elseif ('и' === $last) {
			$map = [ 'gen' => [ '', 'ей', 'ов' ], 'dat' => [ 'ам', 'ям' ], 'acc' => [], 'ins' => [ 'ами', 'ями' ], 'prep' => [ 'ах', 'ях' ] ];
		} else {
			return [];
		}

		return self::attach($stem, $map[ $case ] ?? []);
	}

	/**
	 * Noun forms by ending (singular).
	 *
	 * @param string $word   Word.
	 * @param string $lower  Word in lowercase.
	 * @param string $role   noun (head of a several-word name) | single | person.
	 * @param string $case   Case.
	 * @param bool   $person Accusative of a person = genitive.
	 *
	 * @return string[]
	 */
	private static function noun(string $word, string $lower, string $role, string $case, bool $person): array
	{
		$last   = mb_substr($lower, -1, 1, 'UTF-8');
		$before = mb_substr($lower, -2, 1, 'UTF-8');
		$tail   = mb_substr($lower, -2, 2, 'UTF-8');
		$tail3  = mb_substr($lower, -3, 3, 'UTF-8');

		// Василий, Геннадий; Достоевский, Горький, Георгий also as adjectives.
		if ('ий' === $tail) {
			$map   = [ 'gen' => [ 'ия' ], 'dat' => [ 'ию' ], 'acc' => $person ? [ 'ия' ] : [], 'ins' => [ 'ием' ], 'prep' => [ 'ии' ] ];
			$forms = self::attach(self::stem($word, 2), $map[ $case ] ?? []);

			if (in_array(mb_substr($lower, -3, 1, 'UTF-8'), self::VELAR, true)) {
				$forms = array_merge($forms, self::adjective($word, $lower, $case, $person));
			}

			return $forms;
		}

		// Управление, Развитие.
		if ('ие' === $tail) {
			$map = [ 'gen' => [ 'ия' ], 'dat' => [ 'ию' ], 'acc' => [], 'ins' => [ 'ием' ], 'prep' => [ 'ии' ] ];
			return self::attach(self::stem($word, 2), $map[ $case ] ?? []);
		}

		// Приморье, Полесье.
		if ('ье' === $tail) {
			$map = [ 'gen' => [ 'ья' ], 'dat' => [ 'ью' ], 'acc' => [], 'ins' => [ 'ьем' ], 'prep' => [] ];
			return self::attach(self::stem($word, 2), $map[ $case ] ?? []);
		}

		// Россия, Германия, Федерация.
		if ('ия' === $tail) {
			$map = [ 'gen' => [ 'ии' ], 'dat' => [ 'ии' ], 'acc' => [ 'ию' ], 'ins' => [ 'ией' ], 'prep' => [ 'ии' ] ];
			return self::attach(self::stem($word, 2), $map[ $case ] ?? []);
		}

		switch ($last) {
			// Москва, Украина, Республика; surnames Иванова, Ахматова.
			case 'а':
				$soft = in_array($before, self::VELAR, true) || in_array($before, self::HUSH, true);
				$map  = [
					'gen'  => [ $soft ? 'и' : 'ы' ],
					'dat'  => [ 'е' ],
					'acc'  => [ 'у' ],
					'ins'  => ( in_array($before, self::HUSH, true) || 'ц' === $before ) ? [ 'ей', 'ой' ] : [ 'ой', 'ою' ],
					'prep' => [ 'е' ],
				];

				if ($person && in_array($tail3, [ 'ова', 'ева', 'ёва', 'ина', 'ына' ], true)) {
					$map['gen'][]  = 'ой';
					$map['dat'][]  = 'ой';
					$map['prep'][] = 'ой';
				}

				return self::attach(self::stem($word, 1), $map[ $case ] ?? []);

			// Илья, Каналья.
			case 'я':
				$map = [ 'gen' => [ 'и' ], 'dat' => [ 'е' ], 'acc' => [ 'ю' ], 'ins' => [ 'ей', 'ею' ], 'prep' => [ 'е' ] ];
				return self::attach(self::stem($word, 1), $map[ $case ] ?? []);

			// Гомель, Кремль (masculine); Беларусь, область (feminine).
			case 'ь':
				$map = [
					'gen'  => [ 'я', 'и' ],
					'dat'  => [ 'ю', 'и' ],
					'acc'  => $person ? [ 'я' ] : [],
					'ins'  => [ 'ем', 'ью' ],
					'prep' => [ 'е', 'и' ],
				];
				return self::attach(self::stem($word, 1), $map[ $case ] ?? []);

			// Китай, Сергей, Николай.
			case 'й':
				$map = [ 'gen' => [ 'я' ], 'dat' => [ 'ю' ], 'acc' => $person ? [ 'я' ] : [], 'ins' => [ 'ем' ], 'prep' => [ 'е' ] ];
				return self::attach(self::stem($word, 1), $map[ $case ] ?? []);

			// Министерство (head of a several-word name only: Лукашенко, Гродно stay).
			case 'о':
				if ('noun' !== $role) {
					return [];
				}
				$map = [ 'gen' => [ 'а' ], 'dat' => [ 'у' ], 'acc' => [], 'ins' => [ 'ом' ], 'prep' => [ 'е' ] ];
				return self::attach(self::stem($word, 1), $map[ $case ] ?? []);

			// Училище (head of a several-word name only).
			case 'е':
				if ('noun' !== $role || ! ( in_array($before, self::HUSH, true) || 'ц' === $before )) {
					return [];
				}
				$map = [ 'gen' => [ 'а' ], 'dat' => [ 'у' ], 'acc' => [], 'ins' => [ 'ем' ], 'prep' => [ 'е' ] ];
				return self::attach(self::stem($word, 1), $map[ $case ] ?? []);
		}

		// Минск, Киев, Газпром, Виктор, Геннадьевич; surnames Суворов, Хренин.
		if (in_array($last, self::VOWELS, true) || 'ъ' === $last) {
			return [];
		}

		$ins = ( in_array($last, self::HUSH, true) || 'ц' === $last ) ? [ 'ем', 'ом' ] : [ 'ом' ];

		if ($person && in_array($tail, [ 'ов', 'ев', 'ёв', 'ин', 'ын' ], true)) {
			$ins[] = 'ым';
		}

		$map = [
			'gen'  => [ 'а' ],
			'dat'  => [ 'у' ],
			'acc'  => $person ? [ 'а' ] : [],
			'ins'  => $ins,
			'prep' => [ 'е' ],
		];

		return self::attach($word, $map[ $case ] ?? []);
	}

	/**
	 * Word without its last letters.
	 *
	 * @param string $word Word.
	 * @param int    $cut  Letters to remove.
	 *
	 * @return string
	 */
	private static function stem(string $word, int $cut): string
	{
		return mb_substr($word, 0, max(0, mb_strlen($word, 'UTF-8') - $cut), 'UTF-8');
	}

	/**
	 * Stem + each ending.
	 *
	 * @param string   $stem     Stem.
	 * @param string[] $endings  Endings.
	 *
	 * @return string[]
	 */
	private static function attach(string $stem, array $endings): array
	{
		if ($stem === '') {
			return [];
		}

		$forms = [];

		foreach ($endings as $ending) {
			$forms[] = $stem . $ending;
		}

		return $forms;
	}
}
