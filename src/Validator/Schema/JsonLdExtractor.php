<?php
/**
 * JSON-LD extraction helpers for raw-markup validators (TECH-006/007).
 *
 * Parses rendered HTML for application/ld+json script blocks, decodes
 * them and flattens top-level nodes (including @graph members) so rule
 * validators can inspect third-party (non-AEG) markup as well as the
 * AEG-generated block. Pure helper: no logging, no storage, no rules.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha11
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

final class JsonLdExtractor
{
	/**
	 * Decode all ld+json script blocks of a rendered document.
	 *
	 * Scope note: this helper is intentionally tied to the rendered
	 * document, because ld+json lives in head/wp_head and never in
	 * post_content. The parameter name $html reflects that contract.
	 *
	 * @param string $html Rendered HTML.
	 *
	 * @return array<int, mixed> Decoded JSON values (arrays only).
	 */
	public static function decodeBlocks(string $html): array
	{
		$blocks = [];
		if (! preg_match_all('#<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $matches)) {
			return $blocks;
		}
		foreach ($matches[1] as $raw) {
			$decoded = json_decode(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
			if (is_array($decoded)) {
				$blocks[] = $decoded;
			}
		}
		return $blocks;
	}

	/**
	 * Flatten blocks into a list of typed nodes (expands @graph and
	 * top-level JSON arrays).
	 *
	 * @param array<int, mixed> $blocks Decoded blocks.
	 *
	 * @return array<int, array<string, mixed>> Nodes.
	 */
	public static function flattenNodes(array $blocks): array
	{
		$nodes = [];
		foreach ($blocks as $block) {
			if (array_is_list($block)) {
				foreach ($block as $item) {
					if (is_array($item)) {
						$nodes[] = $item;
					}
				}
				continue;
			}
			$nodes[] = $block;
			if (isset($block['@graph']) && is_array($block['@graph'])) {
				foreach ($block['@graph'] as $item) {
					if (is_array($item)) {
						$nodes[] = $item;
					}
				}
			}
		}
		return $nodes;
	}

	/**
	 * Nodes whose @type intersects the given type list.
	 *
	 * @param array<int, array<string, mixed>> $nodes Nodes.
	 * @param string[]                         $types Schema.org types.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function findByTypes(array $nodes, array $types): array
	{
		$out = [];
		foreach ($nodes as $node) {
			foreach (self::typesOf($node) as $type) {
				if (in_array($type, $types, true)) {
					$out[] = $node;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Normalized @type list of a node (string or array form).
	 *
	 * @param array<string, mixed> $node Node.
	 *
	 * @return string[]
	 */
	public static function typesOf(array $node): array
	{
		$type = $node['@type'] ?? null;
		if (is_string($type)) {
			return [ $type ];
		}
		if (is_array($type)) {
			return array_values(array_filter($type, 'is_string'));
		}
		return [];
	}

	/**
	 * Visible FAQ content heuristic (v1): a heading (h2-h4) whose text
	 * mentions FAQ / "frequently asked questions" / the Russian
	 * equivalent. Deliberately conservative: better NOT_APPLICABLE
	 * than a false FAIL.
	 *
	 * Area-agnostic helper (SRP): it scans whatever markup it is given.
	 * The CALLER chooses the scope. Since rev 2 of FaqSchemaValidator
	 * the presence-of-FAQ gate is fed post_content (article body), not
	 * the full page render, so theme/widget/third-party FAQ headings
	 * (e.g. Rank Math / AIOS blocks rendered outside the article body)
	 * no longer produce false positives (ARCHITECTURE sec.2.3 / sec.1.7).
	 * The SSOT-correct gate would be "graph contains Question nodes";
	 * that is roadmap (sec.1.3, v1.2 / v3.0), not this helper's job.
	 *
	 * NOTE: the Cyrillic literals inside the regex below are EXECUTABLE
	 * code (they match Russian FAQ headings), not comments. Do not
	 * "clean" them out of the file.
	 *
	 * @param string $markup Markup to scan for FAQ headings (post_content
	 *                       or rendered HTML; the caller decides).
	 *
	 * @return bool
	 */
	public static function hasVisibleFaqContent(string $markup): bool
	{
		if (! preg_match_all('#<h[2-4][^>]*>(.*?)</h[2-4]>#is', $markup, $matches)) {
			return false;
		}
		foreach ($matches[1] as $inner) {
			$text = trim(wp_strip_all_tags($inner));
			if (1 === preg_match('/часто\s+задаваемые\s+вопросы|часто\s+задаваемых\s+вопросов|frequently\s+asked\s+questions|\bfaq\b/iu', $text)) {
				return true;
			}
		}
		return false;
	}
}