<?php
/**
 * AEG-TECH-020 speakable selectors resolve validator (M10.7.2 step 4, alpha25).
 *
 * Every cssSelector of the speakable specification in the page JSON-LD
 * must find an element in the rendered HTML (RICH-ARTICLE-DESIGN §4.2.4):
 * a selector without a match points voice assistants at nothing. AEG
 * itself adds a section selector only when the section is in the post
 * (ArticleMapper::speakableSelectors()); the check catches a theme that
 * drops the attribute, or selectors added by the `aeg_speakable_selectors`
 * filter or by other markup.
 *
 * Simple selectors are checked: tag, .class, #id, [attr], [attr="value"]
 * and their combinations (h1, h1.entry-title, [data-ai-block="lead"]).
 * A selector with combinators or pseudo-classes is not evaluated (never a
 * FAIL; listed in the evidence). NOT_APPLICABLE without speakable or
 * without the rendered HTML.
 *
 * Severity WARNING (registry); repair: manual.
 *
 * @package AEG\Validator\Html
 * @since   1.0.0-alpha25
 */

declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\Schema\JsonLdExtractor;
use AEG\Validator\ValidatorInterface;

final class SpeakableSelectorValidator implements ValidatorInterface
{
	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-020';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (html, content, json-ld).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$html = (string) ($asset['html'] ?? '');

		if ($html === '' || ! class_exists(JsonLdExtractor::class)) {
			return self::result('NOT_APPLICABLE', __('rendered HTML not available', 'aeg-ai-entity-graph'));
		}

		$selectors = self::selectors(JsonLdExtractor::flattenNodes(JsonLdExtractor::decodeBlocks($html)));

		if ($selectors === []) {
			return self::result('NOT_APPLICABLE', __('no speakable cssSelector in JSON-LD', 'aeg-ai-entity-graph'));
		}

		$tags      = self::startTags($html);
		$missing   = [];
		$unchecked = [];
		$resolved  = [];

		foreach ($selectors as $selector) {
			$parsed = self::parse($selector);

			if (null === $parsed) {
				$unchecked[] = $selector;
				continue;
			}

			if (self::matches($tags, $parsed)) {
				$resolved[] = $selector;
			} else {
				$missing[] = $selector;
			}
		}

		$note = $unchecked !== [] ? sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('; not checked (complex selectors): %s', 'aeg-ai-entity-graph'), implode(', ', $unchecked)) : '';

		if ($missing !== []) {
			return self::result(
				'FAIL',
				sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('speakable selectors without a match on the page: %1$s%2$s', 'aeg-ai-entity-graph'), implode(', ', $missing), $note)
			);
		}

		if ($resolved === []) {
			return self::result('NOT_APPLICABLE', sprintf(/* translators: %s: list of selectors. */ __('speakable selectors not evaluated: %s', 'aeg-ai-entity-graph'), implode(', ', $unchecked)));
		}

		return self::result(
			'PASS',
			sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('Every speakable selector finds an element on the page: %1$s%2$s', 'aeg-ai-entity-graph'), implode(', ', $resolved), $note)
		);
	}

	/**
	 * cssSelector values of every speakable in the nodes (unique).
	 *
	 * @param array<int, array<string, mixed>> $nodes JSON-LD nodes.
	 *
	 * @return string[]
	 */
	private static function selectors(array $nodes): array
	{
		$selectors = [];

		foreach ($nodes as $node) {
			$speakable = $node['speakable'] ?? null;

			if (! is_array($speakable)) {
				continue;
			}

			$specs = array_is_list($speakable) ? $speakable : [ $speakable ];

			foreach ($specs as $spec) {
				if (! is_array($spec) || ! isset($spec['cssSelector'])) {
					continue;
				}

				foreach ((array) $spec['cssSelector'] as $selector) {
					if (is_string($selector) && trim($selector) !== '') {
						$selectors[] = trim($selector);
					}
				}
			}
		}

		return array_values(array_unique($selectors));
	}

	/**
	 * Simple selector → [tag, id, classes, attr, value], or null when not
	 * supported (combinators, pseudo-classes, several selectors).
	 *
	 * @param string $selector CSS selector.
	 *
	 * @return array{tag: string, id: string, classes: string[], attr: string, value: string|null}|null
	 */
	private static function parse(string $selector): ?array
	{
		$pattern = '/^([a-z][a-z0-9]*)?((?:[.#][a-z0-9_-]+)*)(?:\[\s*([a-z][a-z0-9_:-]*)\s*(?:=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\]\s]+))\s*)?\])?$/i';

		if (preg_match($pattern, $selector, $match) !== 1 || $selector === '') {
			return null;
		}

		$id      = '';
		$classes = [];

		if (($match[2] ?? '') !== '' && preg_match_all('/([.#])([a-z0-9_-]+)/i', $match[2], $parts, PREG_SET_ORDER)) {
			foreach ($parts as $part) {
				if ('#' === $part[1]) {
					$id = $part[2];
				} else {
					$classes[] = $part[2];
				}
			}
		}

		$value = null;

		foreach ([ 4, 5, 6 ] as $group) {
			if (isset($match[ $group ]) && $match[ $group ] !== '') {
				$value = $match[ $group ];
				break;
			}
		}

		if (null === $value && isset($match[3]) && $match[3] !== '' && preg_match('/=\s*(?:""|\'\')\s*\]$/', $selector) === 1) {
			$value = '';
		}

		return [
			'tag'     => strtolower((string) ($match[1] ?? '')),
			'id'      => $id,
			'classes' => $classes,
			'attr'    => strtolower((string) ($match[3] ?? '')),
			'value'   => $value,
		];
	}

	/**
	 * Start tags of the document: [name, attributes].
	 *
	 * @param string $html Rendered HTML.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function startTags(string $html): array
	{
		$html = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $html);

		if (! preg_match_all('/<([a-z][a-z0-9]*)\b([^>]*)>/i', $html, $matches, PREG_SET_ORDER)) {
			return [];
		}

		$tags = [];

		foreach ($matches as $match) {
			$tags[] = [ strtolower($match[1]), $match[2] ];
		}

		return $tags;
	}

	/**
	 * Whether a start tag matches the parsed selector.
	 *
	 * @param array<int, array{0: string, 1: string}>                                                  $tags   Start tags.
	 * @param array{tag: string, id: string, classes: string[], attr: string, value: string|null} $parsed Selector.
	 *
	 * @return bool
	 */
	private static function matches(array $tags, array $parsed): bool
	{
		foreach ($tags as [ $name, $attributes ]) {
			if ($parsed['tag'] !== '' && $parsed['tag'] !== $name) {
				continue;
			}

			if ($parsed['id'] !== '' && self::attribute($attributes, 'id') !== $parsed['id']) {
				continue;
			}

			if ($parsed['classes'] !== []) {
				$classes = preg_split('/\s+/', trim((string) self::attribute($attributes, 'class'))) ?: [];

				if (array_diff($parsed['classes'], $classes) !== []) {
					continue;
				}
			}

			if ($parsed['attr'] !== '') {
				$value = self::attribute($attributes, $parsed['attr']);

				if (null === $value || (null !== $parsed['value'] && $value !== $parsed['value'])) {
					continue;
				}
			}

			return true;
		}

		return false;
	}

	/**
	 * Value of an attribute in a start tag's attribute string, or null.
	 *
	 * @param string $attributes Attribute string.
	 * @param string $name       Attribute name.
	 *
	 * @return string|null
	 */
	private static function attribute(string $attributes, string $name): ?string
	{
		$quoted = preg_quote($name, '/');

		if (preg_match('/(?:^|\s)' . $quoted . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $attributes, $match) === 1) {
			foreach ([ 1, 2, 3 ] as $group) {
				if (isset($match[ $group ]) && $match[ $group ] !== '') {
					return html_entity_decode($match[ $group ], ENT_QUOTES | ENT_HTML5, 'UTF-8');
				}
			}

			return '';
		}

		return preg_match('/(?:^|\s)' . $quoted . '(?=\s|$|\/)/i', $attributes) === 1 ? '' : null;
	}

	/**
	 * @param string $result   PASS | FAIL | NOT_APPLICABLE.
	 * @param string $evidence Evidence.
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	private static function result(string $result, string $evidence): array
	{
		return [
			'result'   => $result,
			'target'   => 'json-ld',
			'evidence' => $evidence,
		];
	}
}
