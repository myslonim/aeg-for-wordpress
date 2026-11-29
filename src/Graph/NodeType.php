<?php
/**
 * Controlled dictionary of node types (GRAPH-BUILDER-DESIGN §3.4).
 *
 * v1 subsets:
 *   entity:  Person, Organization, Place, Event
 *   content: Category, Tag, Question
 *   system:  Article, Author, Site, Publisher
 *
 * Dictionary extension is allowed ONLY via update of the normative
 * document GRAPH-BUILDER-DESIGN.md.
 *
 * rev 2 (v1.2 / R4 milestone, 2026-10-26): QUESTION added to the
 * CONTENT category per GRAPH-BUILDER-DESIGN v1.2 (§3.1 table row,
 * §3.4 bullet list, Appendix A entry 1.2). Question nodes are
 * auto-detected structural elements derived deterministically from
 * editorial markup (<section data-ai-block="faq">); they carry no
 * lifecycle status and bypass MapperContractGuard gating (the guard
 * filters ENTITY-category nodes only). node_id format:
 * faq:{post_id}:{ordinal} (GRAPH-BUILDER-DESIGN §3.4).
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */
declare(strict_types=1);

namespace AEG\Graph;

final class NodeType
{
	// Entity nodes
	public const PERSON       = 'Person';
	public const ORGANIZATION = 'Organization';
	public const PLACE        = 'Place';
	public const EVENT        = 'Event';
	public const THING        = 'Thing'; // alpha28: objects and models (GRAPH-BUILDER-DESIGN v1.3)
	public const DEFINED_TERM = 'DefinedTerm'; // alpha28: terms (GRAPH-BUILDER-DESIGN v1.4)

	// Content nodes
	public const CATEGORY = 'Category';
	public const TAG      = 'Tag';
	public const QUESTION = 'Question';

	// System nodes
	public const ARTICLE   = 'Article';
	public const AUTHOR    = 'Author';
	public const SITE      = 'Site';
	public const PUBLISHER = 'Publisher';

	/**
	 * @var array<string, string[]>
	 */
	private const BY_CATEGORY = [
		NodeCategory::ENTITY  => [
			self::PERSON,
			self::ORGANIZATION,
			self::PLACE,
			self::EVENT,
			self::THING,
			self::DEFINED_TERM,
		],
		NodeCategory::CONTENT => [
			self::CATEGORY,
			self::TAG,
			self::QUESTION,
		],
		NodeCategory::SYSTEM  => [
			self::ARTICLE,
			self::AUTHOR,
			self::SITE,
			self::PUBLISHER,
		],
	];

	private function __construct() {}

	public static function isValid(string $type): bool
	{
		return self::categoryOf($type) !== null;
	}

	/**
	 * Returns category of a given node type, or null if the type
	 * is not in the controlled dictionary.
	 */
	public static function categoryOf(string $type): ?string
	{
		foreach (self::BY_CATEGORY as $category => $types) {
			if (in_array($type, $types, true)) {
				return $category;
			}
		}
		return null;
	}

	/**
	 * @return string[]
	 */
	public static function all(): array
	{
		$all = [];
		foreach (self::BY_CATEGORY as $types) {
			foreach ($types as $type) {
				$all[] = $type;
			}
		}
		return $all;
	}

	/**
	 * @return string[]
	 */
	public static function forCategory(string $category): array
	{
		return self::BY_CATEGORY[$category] ?? [];
	}
}