<?php
/**
 * Site Mapper (SCHEMA-ENGINE-DESIGN §3.3, §5.6, §5.7, M8.4/M8.5).
 *
 * Maps system nodes to Schema nodes:
 * - `site:{host}`      → SchemaWebSite (§5.6);
 * - `publisher:{host}` → SchemaOrganization (§5.7);
 * - `user:{id}`        → SchemaPerson (Author; M8.5 clarification: the
 *                        author reference is a blocking field of Article
 *                        (AEG-SCHEMA-008), therefore its target node must
 *                        exist in @graph (AEG-SCHEMA-004)).
 *
 * Names come from GraphNode.name; the home URL comes from
 * SchemaUriBuilder (SSOT: site node); logo is emitted only when
 * properties.logo_url is present and passes URL validation (§4.4),
 * otherwise omitted (§2.5). get_bloginfo()/get_option() are never
 * called (§2.1).
 *
 * Site identity (alpha23): GraphBuilder fills the publisher / site nodes
 * from AEG\Support\SiteIdentity (AEG settings → Yoast SEO → WordPress);
 * mapped here: Organization url, alternateName, logo with its size,
 * sameAs (links failing the §4.4 policy are dropped, never output —
 * an invalid sameAs is an AEG-SCHEMA-005 ERROR that would suppress the
 * whole JSON-LD); WebSite alternateName and url.
 *
 * M8.8 hotfix: the Author node's `url` is mapped from
 * GraphNode.properties['author_url'] (collected by GraphBuilder via
 * get_author_posts_url); when absent the property is omitted (§2.5).
 * Per the Appendix A terminology rule, the §4.4 sameAs policy does NOT
 * apply to internal `url` values, so no URL-policy check is performed
 * here.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

use AEG\Graph\GraphNode;
use AEG\Graph\NodeCategory;
use AEG\Graph\PublicationGraph;

final class SiteMapper
{
	/**
	 * Map site system nodes (WebSite + Publisher) to Schema nodes.
	 *
	 * @param PublicationGraph $graph Guarded Publication Graph.
	 *
	 * @return array<int, SchemaNode>
	 */
	public function mapSiteNodes(PublicationGraph $graph): array
	{
		$uri           = SchemaUriBuilder::fromGraph($graph);
		$siteNode      = $this->systemNode($graph, 'site:');
		$publisherNode = $this->systemNode($graph, 'publisher:');
		$nodes         = [];

		if (null !== $publisherNode) {
			$publisher = new SchemaOrganization(
				$uri->organizationId(),
				$publisherNode->name
			);
			$props = $publisherNode->properties;

			$alternateName = trim((string) ($props['alternate_name'] ?? ''));
			if ($alternateName !== '') {
				$publisher->properties['alternateName'] = $alternateName;
			}
			$url = (string) ($props['url'] ?? '');
			if ($url !== '') {
				$publisher->properties['url'] = $url;
			}
			$logo = (string) ($props['logo_url'] ?? '');
			if ($logo !== '' && $uri->isValidExternalUrl($logo)) {
				$width  = (int) ($props['logo_width'] ?? 0);
				$height = (int) ($props['logo_height'] ?? 0);
				$publisher->properties['logo'] = new SchemaImageObject(
					$logo,
					$width > 0 ? $width : null,
					$height > 0 ? $height : null
				);
			}
			$sameAs = [];
			foreach ((array) ($props['same_as'] ?? []) as $link) {
				if (is_string($link) && $link !== '' && $uri->isValidExternalUrl($link)) {
					$sameAs[] = $link;
				}
			}
			if ($sameAs !== []) {
				$publisher->properties['sameAs'] = array_values(array_unique($sameAs));
			}
			$nodes[] = $publisher;
		}

		if (null !== $siteNode) {
			$webSite = new SchemaWebSite($uri->webSiteId(), $siteNode->name);

			$siteAlternateName = trim((string) ($siteNode->properties['alternate_name'] ?? ''));
			if ($siteAlternateName !== '') {
				$webSite->properties['alternateName'] = $siteAlternateName;
			}
			$home = (string) ($siteNode->properties['url'] ?? '');
			if ($home === '') {
				$home = $uri->homeUrl();
			}
			if ($home !== '') {
				$webSite->properties['url'] = $home;
			}
			if (null !== $publisherNode) {
				$webSite->properties['publisher'] = new SchemaReference($uri->organizationId());
			}
			$nodes[] = $webSite;
		}

		return $nodes;
	}

	/**
	 * Map the Author system node (`user:{id}`) to a SchemaPerson node
	 * with @id {home_url}/#person-{user_id} (M8.5 clarification).
	 *
	 * M8.8 hotfix: `url` is mapped from properties['author_url']
	 * (GraphBuilder collects it via get_author_posts_url); omitted
	 * when absent (§2.5).
	 *
	 * @param PublicationGraph $graph Guarded Publication Graph.
	 *
	 * @return SchemaPerson|null Null when the author node is absent.
	 */
	public function mapAuthorNode(PublicationGraph $graph): ?SchemaPerson
	{
		$authorNode = $this->systemNode($graph, 'user:');
		if (null === $authorNode) {
			return null;
		}
		$id = SchemaUriBuilder::fromGraph($graph)->personIdFromNodeId($authorNode->node_id);
		if ($id === '') {
			return null;
		}

		$person = new SchemaPerson($id, $authorNode->name !== '' ? $authorNode->name : null);

		// author.url (M8.8 hotfix).
		$authorUrl = (string) ($authorNode->properties['author_url'] ?? '');
		if ($authorUrl !== '') {
			$person->properties['url'] = $authorUrl;
		}

		// author.description (M10.7.1, RICH-ARTICLE-DESIGN §3.4.2):
		// profile bio, then filter aeg_person_description_fallback
		// (default empty → omission).
		$description = (string) ($authorNode->properties['author_description'] ?? '');
		if ($description === '') {
			$fallback    = apply_filters('aeg_person_description_fallback', '', $authorNode, $graph);
			$description = is_string($fallback) ? trim($fallback) : '';
		}
		if ($description !== '') {
			$person->properties['description'] = $description;
		}

		return $person;
	}

	/**
	 * First system node with the given node_id prefix.
	 *
	 * @param PublicationGraph $graph  Graph.
	 * @param string           $prefix Node id prefix ('site:' / 'publisher:' / 'user:').
	 *
	 * @return GraphNode|null
	 */
	private function systemNode(PublicationGraph $graph, string $prefix): ?GraphNode
	{
		foreach ($graph->nodes as $node) {
			if ($node->category === NodeCategory::SYSTEM
				&& str_starts_with($node->node_id, $prefix)
			) {
				return $node;
			}
		}
		return null;
	}
} 