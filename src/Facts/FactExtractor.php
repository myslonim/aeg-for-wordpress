<?php
/**
 * Fact units of a post text (alpha29-dev, AEO/GEO stage 4 step 1;
 * AEG-RULES v1.15, «Критерии этапа 4 — реестр фактов»). Reads the HTML of
 * the post, changes nothing.
 *
 * - sections (refined 2026-11-15): data-ai-block="facts" on a container
 *   (section, div, article…) — each container is a section of its own; on
 *   paragraphs / lists themselves (p, ul, ol, li) — adjacent ones form one
 *   section; a facts element inside a facts element stays in the outer
 *   section; sections are numbered in order;
 * - a unit is a <p> or <li> of a section (also the <p> / <li> with the
 *   attribute itself; of a list with it — its items) and an element with
 *   data-fact outside the sections;
 * - containers are not units: a list / block around units passes its
 *   data-fact and data-source on to them;
 * - not units: headings, captions (figcaption, caption), empty and service
 *   elements (data-ai-block="empty", data-placeholder);
 * - a nested list gives its own items, their text is not in the parent item;
 * - nested data-fact: when a <p> / <li> holds elements with data-fact, they
 *   are the units (each one, in text order) and the parent is not a unit —
 *   its text is their context; a data-fact inside a data-fact is a unit of
 *   its own and its text is not in the outer one;
 * - a list caption is skipped only when it only introduces the list: ends
 *   with a colon, the next element is <ul> / <ol>, at most 15 words and no
 *   own data-fact (an own data-fact is the editor's decision: a fact);
 * - status: own data-fact of the unit, else of the nearest ancestor
 *   (status_inherited); confirmed, estimated, disputed, none — "none",
 *   another value — "other"; AEG assigns no status;
 * - sources: every non-empty <a href> and data-source inside the unit (nested
 *   units excluded); without a data-source inside — the one of the nearest
 *   ancestor (inherited, independent of the status); each kept apart, kind
 *   url / uri / id; "#anchor", javascript:, mailto:, tel: are not sources.
 *   Nothing is checked.
 *
 * Needs the PHP DOM extension; no WordPress function is used, so the class
 * can be tested on its own.
 *
 * @package AEG\Facts
 * @since   1.0.0-alpha29
 */

declare(strict_types=1);

namespace AEG\Facts;

final class FactExtractor
{
	/** Statuses of data-fact (Technical standard v4.6.3 §3.4). */
	public const STATUSES = [ 'confirmed', 'estimated', 'disputed' ];

	/** Longest text kept per unit / context (characters). */
	private const TEXT_MAX    = 1000;
	private const CONTEXT_MAX = 500;

	/** A list caption has at most this many words. */
	private const CAPTION_WORDS = 15;

	/**
	 * Fact units of an HTML text.
	 *
	 * @param string $html Post text.
	 *
	 * @return array{units: array<int, array<string, mixed>>, sections: int, error: string|null}
	 */
	public static function extract(string $html): array
	{
		if (! class_exists('\DOMDocument')) {
			return [ 'units' => [], 'sections' => 0, 'error' => 'php-dom-missing' ];
		}
		if (false === stripos($html, 'data-ai-block') && false === stripos($html, 'data-fact')) {
			return [ 'units' => [], 'sections' => 0, 'error' => null ];
		}

		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$loaded   = $dom->loadHTML('<?xml encoding="UTF-8"?><html><body><div id="aeg-facts-root">' . $html . '</div></body></html>', LIBXML_NONET | LIBXML_COMPACT);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if (! $loaded) {
			return [ 'units' => [], 'sections' => 0, 'error' => 'html-not-parsed' ];
		}

		$xpath         = new \DOMXPath($dom);
		$units         = [];
		$sections      = 0;
		$previousFacts  = null;
		$previousInline = false;

		// 1. Sections data-ai-block="facts".
		// Marks are attributes of this parsed copy (PHP object ids of DOM nodes are not stable).
		foreach ($xpath->query('//*[@data-ai-block]') ?: [] as $node) {
			if (! $node instanceof \DOMElement || 'facts' !== strtolower(trim($node->getAttribute('data-ai-block')))) {
				continue;
			}
			if (self::hasAncestorSection($node)) {
				continue; // a facts section inside a facts section: its units are taken with the outer one
			}
			// Logical section: a container (section, div, article…) is always a section of its own;
			// adjacent paragraphs / lists with the attribute (p, ul, ol, li) form one section.
			$inline = in_array(strtolower($node->tagName), [ 'p', 'ul', 'ol', 'li' ], true);
			if (null === $previousFacts || ! $inline || ! $previousInline || ! self::adjacent($previousFacts, $node)) {
				$sections++;
			}
			$previousFacts  = $node;
			$previousInline = $inline;
			$node->setAttribute('data-aeg-section', (string) $sections);
			foreach ($node->getElementsByTagName('*') as $inner) {
				$inner->setAttribute('data-aeg-section', (string) $sections);
			}
			foreach (self::sectionUnits($node) as $element) {
				$element->setAttribute('data-aeg-covered', '1');
				foreach ($element->getElementsByTagName('*') as $inner) {
					$inner->setAttribute('data-aeg-covered', '1');
				}
				// Elements around a unit (a list or block, the section) are containers, never units themselves.
				$parent = $element->parentNode;
				while ($parent instanceof \DOMElement && $element !== $node && 'aeg-facts-root' !== $parent->getAttribute('id')) {
					$parent->setAttribute('data-aeg-container', '1');
					if ($parent === $node) {
						break;
					}
					$parent = $parent->parentNode;
				}
				foreach (self::unitsOf($element, $sections) as $unit) {
					$units[] = $unit;
				}
			}
		}

		// 2. Elements with data-fact not taken with a unit of a section (outside the sections, or in a
		//    section but not in a <p> / <li>); outermost first, nested ones are split by factUnits().
		foreach ($xpath->query('//*[@data-fact]') ?: [] as $node) {
			if (! $node instanceof \DOMElement || $node->hasAttribute('data-aeg-covered') || $node->hasAttribute('data-aeg-container') || self::hasAncestorFact($node)) {
				continue;
			}
			foreach (self::factUnits($node, (int) $node->getAttribute('data-aeg-section'), null) as $unit) {
				$units[] = $unit;
			}
		}

		return [ 'units' => $units, 'sections' => $sections, 'error' => null ];
	}

	/**
	 * <p> and <li> elements of a section that are units (not captions, not
	 * service elements, not a <p> inside an <li>).
	 *
	 * @param \DOMElement $section Section.
	 *
	 * @return \DOMElement[]
	 */
	private static function sectionUnits(\DOMElement $section): array
	{
		$out      = [];
		$elements = [];
		$own      = strtolower($section->tagName);
		if ('p' === $own || 'li' === $own) {
			$elements[] = $section; // data-ai-block="facts" on the paragraph / list item itself
		}
		foreach ($section->getElementsByTagName('*') as $element) {
			$elements[] = $element;
		}
		foreach ($elements as $element) {
			if (! $element instanceof \DOMElement) {
				continue;
			}
			$tag = strtolower($element->tagName);
			if ('p' !== $tag && 'li' !== $tag) {
				continue;
			}
			if (self::isService($element) || ($element !== $section && self::insideTag($element, [ 'figcaption', 'caption', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ], $section))) {
				continue;
			}
			if ('p' === $tag && $element !== $section && self::insideTag($element, [ 'li' ], $section)) {
				continue; // part of the list item
			}
			if ('p' === $tag && self::isListCaption($element)) {
				continue;
			}
			$out[] = $element;
		}
		return $out;
	}

	/**
	 * Units of a <p> / <li> of a section: its nested data-fact elements, or the
	 * element itself.
	 *
	 * @param \DOMElement $element Element.
	 * @param int         $section Section number.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function unitsOf(\DOMElement $element, int $section): array
	{
		$nested = self::nestedFacts($element);
		if ($nested === []) {
			$unit = self::unit($element, $section, null);
			return null === $unit ? [] : [ $unit ];
		}
		$context = self::text($element, true, false);
		$out     = [];
		foreach ($nested as $fact) {
			foreach (self::factUnits($fact, $section, $context) as $unit) {
				$out[] = $unit;
			}
		}
		return $out;
	}

	/**
	 * Units of an element with data-fact: itself (without nested data-fact
	 * text) and each nested data-fact.
	 *
	 * @param \DOMElement $fact    Element with data-fact.
	 * @param int         $section Section number (0 — outside sections).
	 * @param string|null $context Text of the parent unit.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function factUnits(\DOMElement $fact, int $section, ?string $context): array
	{
		$out  = [];
		$unit = self::unit($fact, $section, $context);
		if (null !== $unit) {
			$out[] = $unit;
		}
		foreach (self::nestedFacts($fact) as $inner) {
			foreach (self::factUnits($inner, $section, $context ?? self::text($fact, false, false)) as $innerUnit) {
				$out[] = $innerUnit;
			}
		}
		return $out;
	}

	/**
	 * One unit, or null when it has no text.
	 *
	 * @param \DOMElement $element Element.
	 * @param int         $section Section number (0 — outside sections).
	 * @param string|null $context Text of the parent unit.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function unit(\DOMElement $element, int $section, ?string $context): ?array
	{
		$text = self::text($element, true, true);
		if ('' === $text) {
			return null;
		}
		// Status: own data-fact, else of the nearest ancestor (independent of the source).
		$status    = 'none';
		$inherited = false;
		if ($element->hasAttribute('data-fact')) {
			$value = $element->getAttribute('data-fact');
		} else {
			$value     = self::ancestorAttribute($element, 'data-fact');
			$inherited = null !== $value;
		}
		if (null !== $value) {
			$value  = strtolower(trim($value));
			$status = in_array($value, self::STATUSES, true) ? $value : 'other';
		}
		return [
			'section'          => $section,
			'text'             => self::cut($text, self::TEXT_MAX),
			'context'          => null !== $context && $context !== $text ? self::cut($context, self::CONTEXT_MAX) : null,
			'status'           => $status,
			'status_inherited' => $inherited,
			'sources'          => self::sources($element),
		];
	}

	/**
	 * Text of an element: nested lists (of an <li>) and nested data-fact
	 * elements left out on request; spaces normalized.
	 *
	 * @param \DOMElement $element     Element.
	 * @param bool        $skipLists   Leave out nested <ul> / <ol>.
	 * @param bool        $skipFacts   Leave out nested data-fact elements.
	 *
	 * @return string
	 */
	private static function text(\DOMElement $element, bool $skipLists, bool $skipFacts): string
	{
		$clone = $element->cloneNode(true);
		if (! $clone instanceof \DOMElement) {
			return '';
		}
		self::strip($clone, $skipLists && 'li' === strtolower($element->tagName), $skipFacts);
		return trim((string) preg_replace('/\s+/u', ' ', (string) $clone->textContent));
	}

	/**
	 * Remove nested lists / data-fact elements from a clone.
	 *
	 * @param \DOMElement $node      Clone.
	 * @param bool        $lists     Remove <ul> / <ol>.
	 * @param bool        $facts     Remove elements with data-fact.
	 *
	 * @return void
	 */
	private static function strip(\DOMElement $node, bool $lists, bool $facts): void
	{
		$remove = [];
		foreach ($node->getElementsByTagName('*') as $child) {
			if (! $child instanceof \DOMElement) {
				continue;
			}
			$tag = strtolower($child->tagName);
			if (($lists && ('ul' === $tag || 'ol' === $tag)) || ($facts && $child->hasAttribute('data-fact')) || 'script' === $tag || 'style' === $tag) {
				$remove[] = $child;
			}
		}
		foreach ($remove as $child) {
			if (null !== $child->parentNode) {
				$child->parentNode->removeChild($child);
			}
		}
	}

	/**
	 * Sources inside a unit (nested lists of an <li> and nested data-fact
	 * units left out): data-source and <a href>, each with its kind.
	 *
	 * @param \DOMElement $element Element.
	 *
	 * @return array<int, array{value: string, kind: string, from: string}>
	 */
	public static function sources(\DOMElement $element): array
	{
		$clone = $element->cloneNode(true);
		if (! $clone instanceof \DOMElement) {
			return [];
		}
		self::strip($clone, 'li' === strtolower($element->tagName), true);

		$out       = [];
		$seen      = [];
		$inherited = false;
		$add       = static function (string $value, string $from) use (&$out, &$seen, &$inherited): void {
			$value = trim($value);
			$kind  = self::sourceKind($value, $from);
			if ('' === $kind || isset($seen[$from . '|' . $value])) {
				return;
			}
			$seen[$from . '|' . $value] = true;
			$out[] = [ 'value' => mb_substr($value, 0, 300, 'UTF-8'), 'kind' => $kind, 'from' => $from, 'inherited' => $inherited ];
		};

		$nodes = [ $clone ];
		foreach ($clone->getElementsByTagName('*') as $child) {
			$nodes[] = $child;
		}
		foreach ($nodes as $node) {
			if (! $node instanceof \DOMElement) {
				continue;
			}
			if ($node->hasAttribute('data-source')) {
				$add($node->getAttribute('data-source'), 'data-source');
			}
			if ('a' === strtolower($node->tagName) && $node->hasAttribute('href')) {
				$add($node->getAttribute('href'), 'link');
			}
		}
		// No data-source inside the unit: the one of the nearest ancestor (links stay as they are).
		$hasOwn = false;
		foreach ($out as $source) {
			$hasOwn = $hasOwn || 'data-source' === $source['from'];
		}
		if (! $hasOwn) {
			$value = self::ancestorAttribute($element, 'data-source', true);
			if (null !== $value) {
				$inherited = true;
				$add($value, 'data-source');
			}
		}
		return $out;
	}

	/**
	 * Kind of a source: url | uri | id, or '' when it is not a source.
	 *
	 * @param string $value Value.
	 * @param string $from  link | data-source.
	 *
	 * @return string
	 */
	public static function sourceKind(string $value, string $from): string
	{
		$value = trim($value);
		if ('' === $value || '#' === $value[0]) {
			return '';
		}
		if (1 === preg_match('#^(?:https?:)?//#i', $value) || '/' === $value[0] || 1 === preg_match('#^\.{1,2}/#', $value)) {
			return 'url';
		}
		if (1 === preg_match('/^([a-z][a-z0-9+.\-]*):/i', $value, $match)) {
			$scheme = strtolower($match[1]);
			if (in_array($scheme, [ 'javascript', 'mailto', 'tel', 'data' ], true)) {
				return '';
			}
			return in_array($scheme, [ 'http', 'https' ], true) ? 'url' : 'uri';
		}
		// A link without a scheme ("page.html") is a relative URL; data-source without one is an internal id.
		return 'link' === $from ? 'url' : 'id';
	}

	/**
	 * Nested data-fact elements of an element (outermost ones only).
	 *
	 * @param \DOMElement $element Element.
	 *
	 * @return \DOMElement[]
	 */
	private static function nestedFacts(\DOMElement $element): array
	{
		$out = [];
		foreach ($element->getElementsByTagName('*') as $child) {
			if (! $child instanceof \DOMElement || ! $child->hasAttribute('data-fact')) {
				continue;
			}
			// Outermost below $element only; deeper ones come through factUnits().
			$parent = $child->parentNode;
			$nested = false;
			while ($parent instanceof \DOMElement && $parent !== $element) {
				if ($parent->hasAttribute('data-fact')) {
					$nested = true;
					break;
				}
				$parent = $parent->parentNode;
			}
			if (! $nested && ! self::insideNestedList($child, $element)) {
				$out[] = $child;
			}
		}
		return $out;
	}

	/**
	 * Whether a node is inside a list nested in an <li> (those items are units of their own).
	 *
	 * @param \DOMElement $node    Node.
	 * @param \DOMElement $element The unit.
	 *
	 * @return bool
	 */
	private static function insideNestedList(\DOMElement $node, \DOMElement $element): bool
	{
		if ('li' !== strtolower($element->tagName)) {
			return false;
		}
		$parent = $node->parentNode;
		while ($parent instanceof \DOMElement && $parent !== $element) {
			$tag = strtolower($parent->tagName);
			if ('ul' === $tag || 'ol' === $tag) {
				return true;
			}
			$parent = $parent->parentNode;
		}
		return false;
	}

	/**
	 * A paragraph that only introduces the list after it.
	 *
	 * @param \DOMElement $p Paragraph.
	 *
	 * @return bool
	 */
	private static function isListCaption(\DOMElement $p): bool
	{
		$text = self::text($p, false, false);
		if ('' === $text || ':' !== mb_substr($text, -1, 1, 'UTF-8')) {
			return false;
		}
		$next = $p->nextSibling;
		while (null !== $next && ! $next instanceof \DOMElement) {
			if ('' !== trim((string) $next->textContent)) {
				return false;
			}
			$next = $next->nextSibling;
		}
		if (! $next instanceof \DOMElement || ! in_array(strtolower($next->tagName), [ 'ul', 'ol' ], true)) {
			return false;
		}
		$words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
		// An own data-fact is the editor's decision: then it stays a fact. A source does not matter.
		return count($words) <= self::CAPTION_WORDS && ! $p->hasAttribute('data-fact');
	}

	/**
	 * Service element: data-ai-block="empty", data-placeholder.
	 *
	 * @param \DOMElement $element Element.
	 *
	 * @return bool
	 */
	private static function isService(\DOMElement $element): bool
	{
		return $element->hasAttribute('data-placeholder')
			|| 'empty' === strtolower(trim($element->getAttribute('data-ai-block')));
	}

	/**
	 * Whether an element is inside one of the tags (below $stop).
	 *
	 * @param \DOMElement $element Element.
	 * @param string[]    $tags    Tags.
	 * @param \DOMElement $stop    Where to stop.
	 *
	 * @return bool
	 */
	private static function insideTag(\DOMElement $element, array $tags, \DOMElement $stop): bool
	{
		$parent = $element->parentNode;
		while ($parent instanceof \DOMElement && $parent !== $stop) {
			if (in_array(strtolower($parent->tagName), $tags, true)) {
				return true;
			}
			$parent = $parent->parentNode;
		}
		return false;
	}

	/**
	 * @param \DOMElement $node Node.
	 *
	 * @return bool
	 */
	private static function hasAncestorSection(\DOMElement $node): bool
	{
		$parent = $node->parentNode;
		while ($parent instanceof \DOMElement) {
			if ('facts' === strtolower(trim($parent->getAttribute('data-ai-block')))) {
				return true;
			}
			$parent = $parent->parentNode;
		}
		return false;
	}

	/**
	 * @param \DOMElement $node Node.
	 *
	 * @return bool
	 */
	private static function hasAncestorFact(\DOMElement $node): bool
	{
		$parent = $node->parentNode;
		while ($parent instanceof \DOMElement) {
			if ($parent->hasAttribute('data-fact') && ! $parent->hasAttribute('data-aeg-container')) {
				return true;
			}
			$parent = $parent->parentNode;
		}
		return false;
	}

	/**
	 * Value of an attribute on the nearest ancestor that has it (non-empty
	 * when $nonEmpty), or null.
	 *
	 * @param \DOMElement $element   Element.
	 * @param string      $attribute Attribute.
	 * @param bool        $nonEmpty  Skip empty values.
	 *
	 * @return string|null
	 */
	private static function ancestorAttribute(\DOMElement $element, string $attribute, bool $nonEmpty = false): ?string
	{
		$parent = $element->parentNode;
		while ($parent instanceof \DOMElement && 'aeg-facts-root' !== $parent->getAttribute('id')) {
			if ($parent->hasAttribute($attribute) && (! $nonEmpty || '' !== trim($parent->getAttribute($attribute)))) {
				return $parent->getAttribute($attribute);
			}
			$parent = $parent->parentNode;
		}
		return null;
	}

	/**
	 * Whether $next follows $previous directly (only spaces or comments between).
	 *
	 * @param \DOMElement $previous Element.
	 * @param \DOMElement $next     Element.
	 *
	 * @return bool
	 */
	private static function adjacent(\DOMElement $previous, \DOMElement $next): bool
	{
		$node = $previous->nextSibling;
		while (null !== $node) {
			if ($node === $next) {
				return true;
			}
			if ($node instanceof \DOMElement || ($node instanceof \DOMText && '' !== trim($node->textContent))) {
				return false;
			}
			$node = $node->nextSibling;
		}
		return false;
	}

	/**
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 *
	 * @return string
	 */
	private static function cut(string $text, int $max): string
	{
		return mb_strlen($text, 'UTF-8') > $max ? mb_substr($text, 0, $max, 'UTF-8') . '…' : $text;
	}
}
