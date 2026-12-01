<?php
/**
 * FAQ content-node detector (DETECTOR-CONTRACT v1.1 §9, R4 / v1.2 §5.3).
 *
 * Deterministic parser of AFES FAQ sections:
 *   <section data-ai-block="faq"> … <h3>question</h3> <p>answer</p> …
 * Produces Question content-nodes (GraphNode, category CONTENT,
 * type NodeType::QUESTION, node_id faq:{post_id}:{ordinal}) for the
 * Publication Graph via the `aeg_graph_content_nodes` filter
 * (GRAPH-BUILDER-DESIGN v1.2 rev. 2, §6.1).
 *
 * Boundaries (DETECTOR-CONTRACT §9.5):
 * - does NOT return EntityCollection and does NOT persist anything;
 * - does NOT create edges (v1: standalone nodes, no inbound edges);
 * - does NOT touch entity dictionaries or aeg_entity_detectors;
 * - Graph Builder stays text-agnostic (§1): parsing lives here only.
 *
 * Active: registered on `aeg_graph_content_nodes` in Hooks.php and
 * loaded by legacy-autoload.php.
 *
 * alpha28 (owner's sites): the classic editor stores answers without
 * <p> (WordPress adds them only when the page is shown), so the section
 * is paragraphed with wpautop() first, as WordPress does for content
 * without blocks; list items (<li>) are part of an answer; an FAQ
 * without the AFES section anchor is found by its <h2> heading
 * ("Часто задаваемые вопросы", "Частые вопросы", "Вопросы и ответы",
 * "FAQ", "Frequently asked questions"), questions = <h3> up to the
 * next <h2>.
 *
 * @package AEG\Entity\Detectors
 * @since   1.0.0-alpha18
 */
declare(strict_types=1);

namespace AEG\Entity\Detectors;

use AEG\Graph\GraphNode;
use AEG\Graph\NodeCategory;
use AEG\Graph\NodeType;
use AEG\Graph\Provenance;
use AEG\Support\Logger;

final class FaqDetector
{
	/** AFES section anchor value. */
	private const ANCHOR = 'faq';

	/** Max question name length in chars; longer names are truncated. */
	private const NAME_MAX = 512;

	/**
	 * Filter callback for `aeg_graph_content_nodes` (GRAPH-BUILDER-DESIGN §6.1).
	 *
	 * Builds the normalized context (raw post_content, NOT the_content:
	 * parse-source must equal editorial-source) and appends detected
	 * Question nodes to the contributed list.
	 *
	 * @param array<int, GraphNode> $contributed Nodes contributed so far.
	 * @param int                   $postId      Post ID.
	 *
	 * @return array<int, GraphNode>
	 */
	public static function provideContentNodes(array $contributed, int $postId): array
	{
		$post = get_post($postId);
		if (null === $post) {
			return $contributed;
		}
		$context = [
			'post_id' => $postId,
			'content' => (string) $post->post_content,
		];
		$questions = self::detectContentNodes($context);
		if ([] === $questions) {
			return $contributed;
		}
		Logger::debug(
			sprintf('FaqDetector: %d question node(s) contributed', count($questions)),
			[
				'context' => 'detection',
				'post_id' => $postId,
			]
		);
		return array_merge($contributed, $questions);
	}

	/**
	 * Parse the first AFES FAQ section into Question content-nodes.
	 *
	 * Deterministic algorithm (v1; multi-section support is out of
	 * scope per GRAPH-BUILDER-DESIGN §3.4 node_id note):
	 *   1. first <section … data-ai-block="faq" …> up to its matching
	 *      </section> (nested sections counted, beta2);
	 *   2. ordered scan of <h3>…</h3> (question) and <p>…</p> (answer)
	 *      tokens; consecutive <p> tokens merge into one answer ("\n");
	 *   3. pairs with empty question or empty answer are dropped;
	 *   4. ordinal = 1..N in emission order → node_id faq:{post_id}:{ordinal}.
	 *
	 * Returns GraphNode[] with status/confidence null (content-node
	 * contract, GraphNode M7.1) and provenance source 'FaqDetector'
	 * (GRAPH-BUILDER-DESIGN §5.1, {DetectorName}).
	 *
	 * @param array<string, mixed> $context Normalized post context
	 *                                      (keys: post_id, content).
	 *
	 * @return array<int, GraphNode>
	 */
	public static function detectContentNodes(array $context): array
	{
		$content = (string) ($context['content'] ?? '');
		$postId  = (int) ($context['post_id'] ?? 0);
		if ('' === $content || $postId <= 0) {
			return [];
		}
		$section = self::firstFaqSection($content) ?? self::faqUnderHeading($content);
		if (null === $section) {
			return [];
		}
		$pairs = self::extractPairs(self::paragraphed($section, $content));
		if ([] === $pairs) {
			return [];
		}
		$provenance = new Provenance('FaqDetector', 'FaqDetector');
		$nodes      = [];
		$ordinal    = 0;
		foreach ($pairs as $pair) {
			$ordinal++;
			$nodes[] = new GraphNode(
				'faq:' . $postId . ':' . $ordinal,
				NodeCategory::CONTENT,
				NodeType::QUESTION,
				self::truncate($pair['name']),
				$provenance,
				null,
				null,
				[
					'accepted_answer_text' => $pair['answer'],
					'ordinal'              => $ordinal,
					'detected_by'          => 'FaqDetector',
				]
			);
		}
		return $nodes;
	}

	/**
	 * Extract the body of the first FAQ section anchor.
	 *
	 * beta2: the body ends at the MATCHING </section>, so questions in
	 * nested <section> elements (one section per question) are all kept;
	 * before, the body ended at the first </section> — the end of the
	 * first question — and FAQPage had one Question only.
	 *
	 * @param string $content Raw post content.
	 *
	 * @return string|null Section inner HTML or null when absent or unclosed.
	 */
	private static function firstFaqSection(string $content): ?string
	{
		$pattern = '#<section\b[^>]*data-ai-block\s*=\s*["\']'
			. self::ANCHOR
			. '["\'][^>]*>#i';
		if (1 !== preg_match($pattern, $content, $open, PREG_OFFSET_CAPTURE)) {
			return null;
		}
		$start = (int) $open[0][1] + strlen($open[0][0]);
		$end   = self::matchingSectionEnd($content, $start);
		if (null === $end) {
			return null;
		}
		return substr($content, $start, $end - $start);
	}

	/**
	 * Offset of the first </section> after $offset that is not matched by
	 * a <section> opened after $offset — the end of the section that
	 * encloses $offset, with nested sections counted.
	 *
	 * @param string $content Raw post content.
	 * @param int    $offset  Byte offset to scan from.
	 *
	 * @return int|null Byte offset of that </section>, null when there is none.
	 */
	private static function matchingSectionEnd(string $content, int $offset): ?int
	{
		$depth = 1;
		while (1 === preg_match('#<(/?)section\b[^>]*>#i', $content, $tag, PREG_OFFSET_CAPTURE, $offset)) {
			$depth += ('/' === $tag[1][0]) ? -1 : 1;
			if (0 === $depth) {
				return (int) $tag[0][1];
			}
			$offset = (int) $tag[0][1] + strlen($tag[0][0]);
		}
		return null;
	}

	/**
	 * FAQ without the AFES section anchor (alpha28): the part after the
	 * first <h2> whose text starts with an FAQ heading, up to the next
	 * <h2>, <footer> or the </section> that closes the section around the
	 * heading (beta2: closing tags of nested per-question sections no
	 * longer end the FAQ).
	 *
	 * @param string $content Raw post content.
	 *
	 * @return string|null FAQ HTML or null when there is no such heading.
	 */
	private static function faqUnderHeading(string $content): ?string
	{
		if (! preg_match_all('#<h2\b[^>]*>(.*?)</h2>#is', $content, $headings, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
			return null;
		}

		foreach ($headings as $heading) {
			$text = trim(self::cleanText($heading[1][0]));
			// "Вопросы и ответы", "Вопросы-ответы", "Вопрос — ответ" (topseo.by) are all accepted.
			if (1 !== preg_match('/^[^\p{L}\p{N}]*(?:часто\s+задаваемые\s+вопросы|частые\s+вопросы|вопросы?\s*(?:и|[-‐‑–—])\s*ответы?|frequently\s+asked\s+questions|faq)(?![\p{L}\p{N}])/iu', $text)) {
				continue;
			}

			$start = (int) $heading[0][1] + strlen($heading[0][0]);
			$rest  = substr($content, $start);
			if (1 === preg_match('#<h2\b|<footer\b#i', $rest, $stop, PREG_OFFSET_CAPTURE)) {
				$rest = substr($rest, 0, (int) $stop[0][1]);
			}
			$sectionEnd = self::matchingSectionEnd($rest, 0);
			if (null !== $sectionEnd) {
				$rest = substr($rest, 0, $sectionEnd);
			}

			return $rest;
		}

		return null;
	}

	/**
	 * Section HTML with paragraphs, as the page shows it (alpha28): the
	 * classic editor stores text without <p> and WordPress adds them with
	 * wpautop() only for content without blocks; block content already
	 * has them.
	 *
	 * @param string $section Section HTML.
	 * @param string $content Whole raw post content (block check).
	 *
	 * @return string
	 */
	private static function paragraphed(string $section, string $content): string
	{
		$hasBlocks = function_exists('has_blocks') ? has_blocks($content) : str_contains($content, '<!-- wp:');
		if ($hasBlocks || ! function_exists('wpautop')) {
			return $section;
		}

		return wpautop($section);
	}

	/**
	 * Walk ordered h3/p tokens into question→answer pairs.
	 *
	 * A new <h3> closes the previous pair; consecutive <p> tokens
	 * append to the open pair's answer separated by "\n". Incomplete
	 * pairs (empty name or empty answer) are dropped.
	 *
	 * @param string $section Section inner HTML.
	 *
	 * @return array<int, array{name: string, answer: string}>
	 */
	private static function extractPairs(string $section): array
	{
		// alpha28: list items (<li>) are part of the answer too.
		$pattern = '#<h3\b[^>]*>.*?</h3>|<p\b[^>]*>.*?</p>|<li\b[^>]*>.*?</li>#is';
		if (false === preg_match_all($pattern, $section, $matches)) {
			return [];
		}
		$pairs   = [];
		$current = null;
		foreach ($matches[0] as $token) {
			if (0 === stripos($token, '<h3')) {
				if (null !== $current && self::isComplete($current)) {
					$pairs[] = $current;
				}
				$current = [
					'name'   => self::cleanText($token),
					'answer' => '',
				];
				continue;
			}
			if (null === $current) {
				continue; // answer paragraph before any question: ignore
			}
			$text = self::cleanText($token);
			if ('' === $text) {
				continue;
			}
			$current['answer'] = ('' === $current['answer'])
				? $text
				: $current['answer'] . "\n" . $text;
		}
		if (null !== $current && self::isComplete($current)) {
			$pairs[] = $current;
		}
		return $pairs;
	}

	/**
	 * Strip tags, decode basic entities and trim a token's inner text.
	 *
	 * @param string $token Raw h3/p token.
	 *
	 * @return string
	 */
	private static function cleanText(string $token): string
	{
		// alpha28: a line break inside an answer (wpautop turns single newlines into <br />).
		$token = (string) preg_replace('#<br\s*/?>#i', "\n", $token);
		$text  = wp_strip_all_tags($token);
		$text = wp_specialchars_decode($text, ENT_QUOTES);
		return trim((string) $text);
	}

	/**
	 * Whether a pair has both non-empty question and answer.
	 *
	 * @param array{name: string, answer: string} $pair Pair.
	 *
	 * @return bool
	 */
	private static function isComplete(array $pair): bool
	{
		return '' !== $pair['name'] && '' !== $pair['answer'];
	}

	/**
	 * Truncate a question name to NAME_MAX chars (UTF-8 safe).
	 *
	 * @param string $name Question name.
	 *
	 * @return string
	 */
	private static function truncate(string $name): string
	{
		if (function_exists('mb_strlen') && mb_strlen($name, 'UTF-8') > self::NAME_MAX) {
			return mb_substr($name, 0, self::NAME_MAX - 3, 'UTF-8') . '...';
		}
		return $name;
	}
}