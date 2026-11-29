<?php
/**
 * Schema URI builder (SCHEMA-ENGINE-DESIGN §4.3, §11.4, M8.2).
 *
 * Single point of @id / URL construction and normalization.
 * Manual string concatenation of identifiers in Mappers is forbidden.
 * The base (home) URL is read from the Publication Graph site node
 * (Single Source of Truth, §2.1); WordPress settings are never read.
 *
 * Fragment identifiers (#person-{id}, #organization, #website) are
 * always placed at the site root path: normalized home URL (no
 * trailing slash) + '/' + '#fragment' — per the normative examples
 * in §2.2 / §8.1 (https://svu.by/#person-1).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

use AEG\Graph\NodeCategory;
use AEG\Graph\PublicationGraph;
use AEG\Support\SchemaIdentifier;

final class SchemaUriBuilder
{
	/** @var string Normalized home URL (no trailing slash, host lowercased). */
	private string $homeUrl;

	/** @var array<string, string> Schema id by entity node id (alpha27). */
	private array $schemaIds;

	/**
	 * Constructor (private; use fromGraph()).
	 *
	 * @param string                $homeUrl   Normalized home URL.
	 * @param array<string, string> $schemaIds Schema id by entity node id.
	 */
	private function __construct(string $homeUrl, array $schemaIds = [])
	{
		$this->homeUrl   = $homeUrl;
		$this->schemaIds = $schemaIds;
	}

	/**
	 * Create the builder from a Publication Graph (site node).
	 *
	 * Home URL source priority (SSOT, §2.1):
	 * 1. site node properties['home_url'];
	 * 2. site node properties['url'];
	 * 3. fallback: 'https://' + host extracted from node_id (site:{host}).
	 *
	 * @param PublicationGraph $graph Graph.
	 *
	 * @return self
	 */
	public static function fromGraph(PublicationGraph $graph): self
	{
		$home      = '';
		$schemaIds = [];
		$helper    = class_exists(SchemaIdentifier::class);

		foreach ($graph->nodes as $node) {
			if ($home === ''
				&& $node->category === NodeCategory::SYSTEM
				&& str_starts_with($node->node_id, 'site:')
			) {
				$home = (string) ($node->properties['home_url']
					?? $node->properties['url']
					?? '');
				if ($home === '') {
					$home = 'https://' . substr($node->node_id, 5);
				}
				$home = self::normalizeBase($home);
				continue;
			}

			/* alpha27: the stable schema id stored with the entity (variant Г). */
			if ($node->category === NodeCategory::ENTITY && str_starts_with($node->node_id, 'entity:')) {
				$schemaId = (string) ($node->properties['schema_id'] ?? '');
				if ($helper && $schemaId !== '' && SchemaIdentifier::isValid($schemaId)
					&& ! in_array($schemaId, $schemaIds, true)
				) {
					$schemaIds[$node->node_id] = $schemaId;
					continue;
				}
				// Not migrated yet (or the same id twice in one graph — a duplicate
				// @id would block the document, AEG-SCHEMA-003): category + storage
				// id, never the old /entity/ URL.
				$category = $helper
					? SchemaIdentifier::category((string) $node->type, (array) $node->properties)
					: strtolower((string) preg_replace('/[^A-Za-z]/', '', (string) $node->type));
				$schemaIds[$node->node_id] = ($category !== '' ? $category : 'thing')
					. '-' . substr($node->node_id, 7);
			}
		}

		return new self($home, $schemaIds);
	}

	/**
	 * Normalized home URL.
	 *
	 * @return string
	 */
	public function homeUrl(): string
	{
		return $this->homeUrl;
	}

	/**
	 * Article @id: {canonical_url}#article-{post_id} (§4.3).
	 *
	 * @param string $canonicalUrl Canonical permalink.
	 * @param int    $postId       Post ID.
	 *
	 * @return string Empty string when inputs are unusable.
	 */
	public function articleId(string $canonicalUrl, int $postId): string
	{
		if ($canonicalUrl === '' || $postId <= 0) {
			return '';
		}
		return $canonicalUrl . '#article-' . $postId;
	}

	/**
	 * Entity @id from node_id (§4.3; alpha27, variant Г):
	 * {home_url}/#entity-{schema id}, e.g.
	 * https://svu.by/#entity-person-kravchenko-andrej-vladimirovich.
	 * The former {home_url}/entity/{entity_id} answered 404 and changed
	 * on a reinstall (Schema.org instruction v2.3.9, step 6).
	 *
	 * @param string $nodeId Node id (entity:{id}).
	 *
	 * @return string Empty string for foreign node ids and entities outside the graph.
	 */
	public function entityIdFromNodeId(string $nodeId): string
	{
		if (! str_starts_with($nodeId, 'entity:')) {
			return '';
		}
		$id = substr($nodeId, 7);
		if (! ctype_digit($id) || ! isset($this->schemaIds[$nodeId])) {
			return '';
		}
		return $this->fragmentId('#entity-' . $this->schemaIds[$nodeId]);
	}

	/**
	 * Whether an @id is an AEG entity identifier ({home}/#entity-…).
	 *
	 * @param string $id @id value.
	 *
	 * @return bool
	 */
	public static function isEntityId(string $id): bool
	{
		return 1 === preg_match('~/#entity-[a-z0-9]+(?:-[a-z0-9]+)*$~', $id);
	}

	/**
	 * Author @id from node_id: {home_url}/#person-{user_id} (§4.3, §8.1).
	 *
	 * @param string $nodeId Node id (user:{id}).
	 *
	 * @return string Empty string for foreign node ids.
	 */
	public function personIdFromNodeId(string $nodeId): string
	{
		if (! str_starts_with($nodeId, 'user:')) {
			return '';
		}
		$id = substr($nodeId, 5);
		if (! ctype_digit($id)) {
			return '';
		}
		return $this->fragmentId('#person-' . $id);
	}

	/**
	 * Publisher @id: {home_url}/#organization (§4.3, §8.1).
	 *
	 * @return string
	 */
	public function organizationId(): string
	{
		return $this->fragmentId('#organization');
	}

	/**
	 * WebSite @id: {home_url}/#website (§4.3, §8.1).
	 *
	 * @return string
	 */
	public function webSiteId(): string
	{
		return $this->fragmentId('#website');
	}

	/**
	 * BreadcrumbList @id: {canonical_url}#breadcrumb (§4.3).
	 *
	 * @param string $canonicalUrl Canonical permalink.
	 *
	 * @return string
	 */
	public function breadcrumbId(string $canonicalUrl): string
	{
		if ($canonicalUrl === '') {
			return '';
		}
		return $canonicalUrl . '#breadcrumb';
	}

	/**
	 * Validate an external URL per §4.4 (sameAs policy).
	 *
	 * Steps: wp_parse_url; scheme allowlist (https always, http only
	 * when the aeg_schema_allow_http_urls filter resolves true);
	 * host required; javascript/data/vbscript and relative URLs forbidden.
	 *
	 * @param string $url URL.
	 *
	 * @return bool
	 */
	public function isValidExternalUrl(string $url): bool
	{
		$parts = is_string($url) && $url !== '' ? wp_parse_url($url) : false;
		if (! is_array($parts) || ! isset($parts['host']) || $parts['host'] === '') {
			return false;
		}
		$scheme = strtolower((string) ($parts['scheme'] ?? ''));
		if ($scheme === 'https') {
			return true;
		}
		if ($scheme !== 'http') {
			return false;
		}
		return apply_filters('aeg_schema_allow_http_urls', $this->httpAllowedByDefault());
	}

	/**
	 * Deduplication key for sameAs (§4.4):
	 * scheme + host(lower) + path(case-sensitive) + query.
	 *
	 * @param string $url Valid URL.
	 *
	 * @return string Empty string for invalid URLs.
	 */
	public function externalUrlKey(string $url): string
	{
		if (! $this->isValidExternalUrl($url)) {
			return '';
		}
		$parts = (array) wp_parse_url($url);
		$scheme = strtolower((string) ($parts['scheme'] ?? ''));
		$host   = strtolower((string) ($parts['host'] ?? ''));
		$path   = (string) ($parts['path'] ?? '');
		$query  = (string) ($parts['query'] ?? '');
		return $scheme . '://' . $host . $path . ($query !== '' ? '?' . $query : '');
	}

	/**
	 * Stateless instance for URL policy checks (AEG-SCHEMA-005,
	 * M8.6 additive extension). The §4.4 policy does not depend on
	 * the home URL, so an empty base is safe for validation-only use.
	 *
	 * @return self
	 */
	public static function forPolicyChecks(): self
	{
		return new self('');
	}

	/**
	 * Fragment identifier at the site root path (§4.3, §8.1):
	 * normalized home URL (no trailing slash) + '/' + '#fragment'.
	 *
	 * @param string $fragment Fragment including '#'.
	 *
	 * @return string Empty string when home URL is unknown.
	 */
	private function fragmentId(string $fragment): string
	{
		if ($this->homeUrl === '') {
			return '';
		}
		return $this->homeUrl . '/' . $fragment;
	}

	/**
	 * Default for the aeg_schema_allow_http_urls filter:
	 * http is tolerated only outside production.
	 *
	 * @return bool
	 */
	private function httpAllowedByDefault(): bool
	{
		return function_exists('wp_get_environment_type')
			? wp_get_environment_type() !== 'production'
			: false;
	}

	/**
	 * Normalize a base URL: scheme/host lowercased, duplicate slashes
	 * collapsed, trailing slash removed (§4.3).
	 *
	 * @param string $url Raw base URL.
	 *
	 * @return string Empty string when unparsable.
	 */
	private static function normalizeBase(string $url): string
	{
		$parts = wp_parse_url($url);
		if (! is_array($parts) || ! isset($parts['host']) || $parts['host'] === '') {
			return '';
		}
		$scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
		$host   = strtolower($parts['host']);
		$path   = (string) ($parts['path'] ?? '');
		$path   = rtrim(preg_replace('#/+#', '/', $path) ?? '', '/');
		return $scheme . '://' . $host . $path;
	}
} 