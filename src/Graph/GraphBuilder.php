<?php
/**
 * Graph Builder core (GRAPH-BUILDER-DESIGN §3–§6, M7.3).
 *
 * Builds the per-post Publication Graph from:
 *   - Entity Storage (wp_aeg_entities via EntityRepository);
 *   - attribution links (wp_aeg_entity_links via EntityLinkRepository);
 *   - semantic relations (wp_aeg_relations via RelationRepository);
 *   - WordPress core (post, author, terms, site).
 *
 * Resolve strategy (§4): merged → resolveCanonical() (canonical wins,
 * confidence is NOT used to pick the winner); proposed/deprecated are
 * excluded; inclusion set v1 = {verified, detected}.
 *
 * Boundaries (§1): does not analyse text, does not generate Schema.org,
 * does not perform probabilistic inference (inference v1 is wired in
 * M7.4 via setInference()).
 *
 * M8.2 contract alignment: the Article system node carries the WP post
 * context required by SCHEMA-ENGINE-DESIGN §5.1 (permalink,
 * date_published, date_modified, language in BCP-47 form) via
 * PostContextBuilder (GRAPH-BUILDER-DESIGN §6.1). Full content is NOT
 * stored (parity with the Hooks logging rule).
 *
 * M8.8 hotfix: the Article node additionally carries featured-image
 * metrics (image_url / image_width / image_height) and the Author node
 * carries author_url (get_author_posts_url), so the Schema Engine can
 * emit Article.image and author.url without touching WordPress (§2.1).
 * alpha23 (RICH-ARTICLE-DESIGN v1.5 §3.4.1): without a featured image the
 * image is the first content image of at least 50K pixels from the Media
 * Library; no site-logo fallback (filter `aeg_article_image`).
 * System nodes carry context via properties ONLY: status/confidence
 * remain null per the GraphNode contract (M7.1) — lifecycle status is
 * an entity-only attribute.
 *
 * v1.2 rev. 2 (R4): step 2b merges content nodes contributed via the
 * `aeg_graph_content_nodes` filter (DETECTOR-CONTRACT v1.1 §9). The
 * builder itself remains text-agnostic (§1): parsing of AFES markup
 * anchors lives in the provider (FaqDetector), Graph Builder only
 * merges contributed GraphNode[] with a node_id collision guard
 * (existing node_id wins). No edges are created for contributed
 * nodes in v1 (standalone content nodes, §3.4 v1.2).
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */
declare(strict_types=1);

namespace AEG\Graph;

use AEG\Context\PostContextBuilder;
use AEG\Entity\Entity;
use AEG\Repository\EntityLinkRepository;
use AEG\Repository\EntityRepository;
use AEG\Repository\RelationRepository;
use AEG\Support\Logger;

final class GraphBuilder
{
	/** @var string[] */
	private const STATUS_INCLUSION = [
		GraphNode::STATUS_VERIFIED,
		GraphNode::STATUS_DETECTED,
	];

	/**
	 * Smallest area (width × height, full size) of a content image used as
	 * the Article image: Google's minimum for an article image, 50K pixels.
	 */
	private const MIN_CONTENT_IMAGE_PIXELS = 50000;

	/** Content <img> tags examined at most (bounds the attachment lookups). */
	private const MAX_CONTENT_IMAGES = 10;

	private EntityRepository $entityRepository;
	private EntityLinkRepository $linkRepository;
	private RelationRepository $relationRepository;

	/**
	 * Optional inference callback (M7.4 Inference Engine).
	 *
	 * Signature:
	 *   fn(
	 *     array<string, GraphNode> $nodes,
	 *     array<int, GraphEdge> $edges,
	 *     int $postId
	 *   ): array{edges: array<int, GraphEdge>, applied: array<int, string>}
	 *
	 * @var callable|null
	 */
	private $inference = null;

	public function __construct(
		?EntityRepository $entityRepository = null,
		?EntityLinkRepository $linkRepository = null,
		?RelationRepository $relationRepository = null
	) {
		$this->entityRepository   = $entityRepository ?? new EntityRepository();
		$this->linkRepository     = $linkRepository ?? new EntityLinkRepository();
		$this->relationRepository = $relationRepository ?? new RelationRepository();
	}

	/**
	 * Wire the inference engine (M7.4). Null disables inference.
	 *
	 * @param callable|null $inference Inference callback.
	 * @return void
	 */
	public function setInference(?callable $inference): void
	{
		$this->inference = $inference;
	}

	/**
	 * Read the cached projection or build lazily (§6.3, §6.5).
	 *
	 * @param int $postId Post ID.
	 * @return PublicationGraph
	 */
	public function get(int $postId): PublicationGraph
	{
		$cached = GraphProjectionCache::get($postId);
		if (null !== $cached) {
			return $cached;
		}
		$graph = $this->build($postId);
		GraphProjectionCache::put($postId, $graph);
		return $graph;
	}

	/**
	 * Explicit rebuild: invalidate + build + put (§6.5).
	 *
	 * @param int $postId Post ID.
	 * @return PublicationGraph
	 */
	public function rebuild(int $postId): PublicationGraph
	{
		GraphProjectionCache::invalidate($postId);
		$graph = $this->build($postId);
		GraphProjectionCache::put($postId, $graph);
		return $graph;
	}

	/**
	 * Build the Publication Graph for a post (§3–§6).
	 *
	 * @param int $postId Post ID.
	 * @return PublicationGraph
	 * @throws \InvalidArgumentException When the post does not exist.
	 */
	public function build(int $postId): PublicationGraph
	{
		$post = get_post($postId);
		if (null === $post) {
			throw new \InvalidArgumentException(
				sprintf('GraphBuilder: post %d does not exist.', $postId) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
			);
		}

		/** @var array<string, GraphNode> $nodes */
		$nodes = [];
		/** @var array<int, GraphEdge> $edges */
		$edges = [];

		$resolvedMergedIds = [];
		$excludedIds       = [];

		$wpCoreProvenance   = new Provenance(Provenance::SOURCE_WORDPRESS_CORE);
		$siteConfigProvenance = new Provenance(Provenance::SOURCE_SITE_CONFIG);

		// -----------------------------------------------------------------
		// 1. System nodes: Article, Author, Site, Publisher (§3.1).
		//    Status/confidence stay null: they are entity-only per the
		//    GraphNode contract (M7.1); context lives in properties.
		// -----------------------------------------------------------------
		$articleNodeId = 'post:' . $postId;
		$articleName   = get_the_title($post);
		if ('' === trim($articleName)) {
			$articleName = 'Post #' . $postId;
		}

		/**
		 * WP post context (SCHEMA-ENGINE-DESIGN §5.1): PostContextBuilder
		 * already normalizes language to BCP-47 (e.g. ru-RU) and dates
		 * to 'Y-m-d H:i:s' (site local). Full content is NOT stored.
		 */
		$articleContext    = PostContextBuilder::build($post);
		$articleProperties = [
			'date_published' => (string) ($articleContext['date_published'] ?? ''),
			'date_modified'  => (string) ($articleContext['date_modified'] ?? ''),
			// alpha27 (variant Г step 4): UTC dates (post_date_gmt / post_modified_gmt).
			'date_published_gmt' => (string) ($articleContext['date_published_gmt'] ?? ''),
			'date_modified_gmt'  => (string) ($articleContext['date_modified_gmt'] ?? ''),
			'permalink'      => (string) ($articleContext['permalink'] ?? ''),
			'language'       => (string) ($articleContext['language'] ?? ''),
		];

		// Article.image (M8.8 hotfix; RICH-ARTICLE-DESIGN v1.5 §3.4.1):
		// featured image → first sizeable Media Library image of the content.
		$articleImage = $this->articleImage($post);
		if (null !== $articleImage) {
			$articleProperties['image_url']    = $articleImage['url'];
			$articleProperties['image_width']  = $articleImage['width'];
			$articleProperties['image_height'] = $articleImage['height'];
		}

		$nodes[$articleNodeId] = new GraphNode(
			$articleNodeId,
			NodeCategory::SYSTEM,
			NodeType::ARTICLE,
			$articleName,
			$wpCoreProvenance,
			null,
			null,
			$articleProperties
		);

		$authorId = (int) $post->post_author;
		if ($authorId > 0) {
			$authorNodeId = 'user:' . $authorId;
			$authorName   = get_the_author_meta('display_name', $authorId);
			if ('' === trim((string) $authorName)) {
				$authorName = 'user:' . $authorId;
			}
			$authorProperties = [];

			// Author URL (M8.8 hotfix: author.url).
			$authorUrl = get_author_posts_url($authorId);
			if ($authorUrl !== '') {
				$authorProperties['author_url'] = (string) $authorUrl;
			}

			// Author bio (M10.7.1, RICH-ARTICLE-DESIGN §3.4.2): the
			// profile's "Biographical Info"; omitted when empty.
			$authorBio = trim(wp_strip_all_tags((string) get_the_author_meta('description', $authorId)));
			if ($authorBio !== '') {
				$authorProperties['author_description'] = $authorBio;
			}

			$nodes[$authorNodeId] = new GraphNode(
				$authorNodeId,
				NodeCategory::SYSTEM,
				NodeType::AUTHOR,
				(string) $authorName,
				$wpCoreProvenance,
				null,
				null,
				$authorProperties
			);
			$edges[] = new GraphEdge(
				$articleNodeId,
				$authorNodeId,
				EdgeType::AUTHOR,
				1.0,
				$wpCoreProvenance
			);
		}

		$host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
		if ('' !== $host) {
			/*
			 * Site identity (AEG settings → Yoast SEO → WordPress): names,
			 * address, logo and profile links of the publisher and the
			 * site. Plain properties: SiteMapper maps them, the Schema
			 * layer reads no WordPress options (SCHEMA-ENGINE-DESIGN §2.1).
			 */
			[$siteName, $siteProperties, $publisherName, $publisherProperties] = $this->siteIdentity($host);

			$siteNodeId = 'site:' . $host;
			$nodes[$siteNodeId] = new GraphNode(
				$siteNodeId,
				NodeCategory::SYSTEM,
				NodeType::SITE,
				$siteName,
				$siteConfigProvenance,
				null,
				null,
				$siteProperties
			);
			$publisherNodeId = 'publisher:' . $host;
			$nodes[$publisherNodeId] = new GraphNode(
				$publisherNodeId,
				NodeCategory::SYSTEM,
				NodeType::PUBLISHER,
				$publisherName,
				$siteConfigProvenance,
				null,
				null,
				$publisherProperties
			);
			$edges[] = new GraphEdge(
				$articleNodeId,
				$siteNodeId,
				EdgeType::IS_PART_OF,
				1.0,
				$siteConfigProvenance
			);
			$edges[] = new GraphEdge(
				$articleNodeId,
				$publisherNodeId,
				EdgeType::PUBLISHER,
				1.0,
				$siteConfigProvenance
			);
		}

		// -----------------------------------------------------------------
		// 2. Content nodes: Category, Tag (§3.1, §3.5).
		// -----------------------------------------------------------------
		$taxonomyMap = [
			'category' => [NodeType::CATEGORY, EdgeType::CATEGORY],
			'post_tag' => [NodeType::TAG, EdgeType::TAG],
		];
		foreach ($taxonomyMap as $taxonomy => $map) {
			$terms = get_the_terms($post, $taxonomy);
			if (!is_array($terms)) {
				continue;
			}
			foreach ($terms as $term) {
				$termNodeId = 'term:' . $taxonomy . ':' . (int) $term->term_id;
				if (isset($nodes[$termNodeId])) {
					continue;
				}
				$nodes[$termNodeId] = new GraphNode(
					$termNodeId,
					NodeCategory::CONTENT,
					$map[0],
					(string) $term->name,
					$wpCoreProvenance
				);
				$edges[] = new GraphEdge(
					$articleNodeId,
					$termNodeId,
					$map[1],
					1.0,
					$wpCoreProvenance
				);
			}
		}

		// -----------------------------------------------------------------
		// 2b. Content nodes from upstream providers (v1.2 rev. 2, §6.1):
		//     deterministic content-node detectors (DETECTOR-CONTRACT
		//     v1.1 §9) contribute GraphNode[] via `aeg_graph_content_nodes`.
		//     Graph Builder stays text-agnostic (§1): parsing lives in
		//     the detector; here we only merge with a collision guard.
		// -----------------------------------------------------------------
		/**
		 * Filters additional content nodes contributed by upstream
		 * content-node detectors (DETECTOR-CONTRACT v1.1 §9).
		 *
		 * @param array<int, GraphNode> $contentNodes Contributed nodes (default []).
		 * @param int                   $postId       Post ID.
		 */
		$contributed = apply_filters('aeg_graph_content_nodes', [], $postId);
		if (is_array($contributed)) {
			foreach ($contributed as $extraNode) {
				if ($extraNode instanceof GraphNode && ! isset($nodes[$extraNode->node_id])) {
					$nodes[$extraNode->node_id] = $extraNode;
				}
			}
		}

		// -----------------------------------------------------------------
		// 3. Entity nodes + attribution edges (§3.5, §4).
		// -----------------------------------------------------------------
		$links = $this->linkRepository->findByPost($postId);
		/** @var array<int, array<int, array<string, mixed>>> $linksByEntity */
		$linksByEntity = [];
		foreach ($links as $link) {
			$linksByEntity[(int) $link['entity_id']][] = $link;
		}

		/** @var array<int, string> $entityNodeIds resolved entity id → node_id */
		$entityNodeIds = [];
		/**
		 * 1.0.0-beta1: attribution edge key (source|type|target) → index in
		 * $edges. A merged entity and its canonical one can both be linked to
		 * the post (links saved before the merge fix, or a partial merge
		 * transfer); both resolve to the canonical node, so the edge is kept
		 * once — the one with the higher confidence, manual on a tie
		 * (AEG-GRAPH-008).
		 *
		 * @var array<string, int> $attributionEdgeIndex
		 */
		$attributionEdgeIndex = [];
		foreach ($linksByEntity as $entityId => $entityLinks) {
			$entity = $this->entityRepository->findById($entityId);
			if (null === $entity) {
				continue;
			}

			// Resolve strategy, step 1: merged → resolveCanonical().
			if ('merged' === $entity->getStatus()) {
				$resolvedMergedIds[$entityId] = true;
				$canonical = $this->entityRepository->resolveCanonical($entityId);
				if (null === $canonical) {
					$excludedIds[$entityId] = true;
					continue;
				}
				$entity = $canonical;
			}

			// Resolve strategy, steps 2–3: status inclusion set v1.
			if (!in_array($entity->getStatus(), self::STATUS_INCLUSION, true)) {
				$excludedIds[$entityId] = true;
				continue;
			}

			$nodeId = 'entity:' . (int) $entity->getId();
			$entityNodeIds[(int) $entity->getId()] = $nodeId;
			if (!isset($nodes[$nodeId])) {
				$nodes[$nodeId] = $this->buildEntityNode($entity);
			}

			// Attribution edges: one per link row (about / mentions).
			foreach ($entityLinks as $link) {
				$context = (string) $link['context'];
				if ('about' === $context) {
					$edgeType = EdgeType::ABOUT;
				} elseif ('mentions' === $context) {
					$edgeType = EdgeType::MENTIONS;
				} else {
					continue;
				}
				$edge = new GraphEdge(
					$articleNodeId,
					$nodeId,
					$edgeType,
					$this->clampConfidence((float) ($link['confidence'] ?? 1.0)),
					$this->storageProvenance((string) ($link['source'] ?? 'manual'), $entity)
				);
				$edgeKey = $articleNodeId . '|' . $edgeType . '|' . $nodeId;
				if (! isset($attributionEdgeIndex[$edgeKey])) {
					$attributionEdgeIndex[$edgeKey] = count($edges);
					$edges[]                        = $edge;
					continue;
				}
				$kept = $edges[$attributionEdgeIndex[$edgeKey]];
				if ($edge->confidence > $kept->confidence
					|| ($edge->confidence === $kept->confidence
						&& Provenance::SOURCE_MANUAL === $edge->provenance->source
						&& Provenance::SOURCE_MANUAL !== $kept->provenance->source)
				) {
					$edges[$attributionEdgeIndex[$edgeKey]] = $edge;
				}
			}
		}

		// -----------------------------------------------------------------
		// 4. Semantic edges from wp_aeg_relations (§3.5):
		//    only when BOTH endpoints are present in the graph;
		//    v1 subset: worksFor, relatedTo, locatedIn.
		// -----------------------------------------------------------------
		$seenRelationIds = [];
		foreach ($entityNodeIds as $entityId => $nodeId) {
			$relations = $this->relationRepository->findByEntity($entityId);
			foreach ($relations as $relation) {
				$relationId = (int) $relation['id'];
				if (isset($seenRelationIds[$relationId])) {
					continue;
				}
				$seenRelationIds[$relationId] = true;

				$relationType = (string) $relation['relation_type'];
				if (!EdgeType::isSemantic($relationType)) {
					continue;
				}
				$sourceId = (int) $relation['source_entity_id'];
				$targetId = (int) $relation['target_entity_id'];

				// Resolve merged endpoints the same way as nodes.
				$sourceNode = $this->resolveEndpointNodeId($sourceId, $entityNodeIds, $resolvedMergedIds, $excludedIds);
				$targetNode = $this->resolveEndpointNodeId($targetId, $entityNodeIds, $resolvedMergedIds, $excludedIds);
				if (null === $sourceNode || null === $targetNode) {
					continue;
				}

				$sourceEntity = $this->entityRepository->findById($sourceId);
				$edges[] = new GraphEdge(
					$sourceNode,
					$targetNode,
					$relationType,
					$this->clampConfidence((float) ($relation['confidence'] ?? 1.0)),
					$this->storageProvenance((string) ($relation['source'] ?? 'detected'), $sourceEntity)
				);
			}
		}

		// -----------------------------------------------------------------
		// 5. Inference v1 (M7.4 wires a callback; none in M7.3).
		// -----------------------------------------------------------------
		$inferenceApplied = [];
		if (null !== $this->inference) {
			$result   = ($this->inference)($nodes, $edges, $postId);
			$edges    = array_merge($edges, $result['edges'] ?? []);
			$inferenceApplied = $result['applied'] ?? [];
		}

		// -----------------------------------------------------------------
		// 6. Metadata + DTO (§6.2).
		// -----------------------------------------------------------------
		$graph = new PublicationGraph(
			$postId,
			function_exists('wp_date') ? (string) wp_date('c') : gmdate('Y-m-d\TH:i:s\Z'),
			defined('AEG_VERSION') ? (string) AEG_VERSION : 'dev',
			array_values($nodes),
			$edges,
			$this->buildMetadata($nodes, $edges, count($resolvedMergedIds), count($excludedIds), $inferenceApplied)
		);

		Logger::debug('Publication graph built', [
			'context'            => 'graph_builder',
			'post_id'            => $postId,
			'node_count'         => count($nodes),
			'edge_count'         => count($edges),
			'resolved_merged'    => count($resolvedMergedIds),
			'excluded_by_status' => count($excludedIds),
		]);

		/**
		 * Fires after a Publication Graph has been built.
		 *
		 * @param PublicationGraph $graph Built graph.
		 */
		do_action('aeg_graph_built', $graph);

		return $graph;
	}

	/**
	 * Names and properties of the site and publisher system nodes from the
	 * site identity (AEG settings → Yoast SEO → WordPress). Without the
	 * SiteIdentity class (partial deploy) the site title is used, as before.
	 *
	 * @param string $host Site host (fallback name).
	 *
	 * @return array{0: string, 1: array<string, mixed>, 2: string, 3: array<string, mixed>}
	 *               [site name, site properties, publisher name, publisher properties]
	 */
	private function siteIdentity(string $host): array
	{
		if (! class_exists('\AEG\Support\SiteIdentity')) {
			$name = trim((string) get_bloginfo('name'));
			$name = '' !== $name ? $name : $host;
			return [ $name, [], $name, [] ];
		}

		$website      = \AEG\Support\SiteIdentity::website();
		$organization = \AEG\Support\SiteIdentity::organization();

		$siteProperties = [ 'url' => $website['url'] ];
		if ('' !== $website['alternate_name']) {
			$siteProperties['alternate_name'] = $website['alternate_name'];
		}

		$publisherProperties = [ 'url' => $organization['url'] ];
		if ('' !== $organization['alternate_name']) {
			$publisherProperties['alternate_name'] = $organization['alternate_name'];
		}
		if (null !== $organization['logo']) {
			$publisherProperties['logo_url']    = $organization['logo']['url'];
			$publisherProperties['logo_width']  = $organization['logo']['width'];
			$publisherProperties['logo_height'] = $organization['logo']['height'];
		}
		if ([] !== $organization['same_as']) {
			$publisherProperties['same_as'] = $organization['same_as'];
		}

		$siteName      = '' !== $website['name'] ? $website['name'] : $host;
		$publisherName = '' !== $organization['name'] ? $organization['name'] : $host;

		return [ $siteName, $siteProperties, $publisherName, $publisherProperties ];
	}

	/**
	 * Article image (RICH-ARTICLE-DESIGN v1.5 §3.4.1): the featured image →
	 * the first image of the post content that is a Media Library
	 * attachment of at least MIN_CONTENT_IMAGE_PIXELS (full size) → none.
	 * The site logo is not a fallback: an article image has to show what
	 * the article is about (Google), and Yoast SEO omits it the same way.
	 * Refined by the `aeg_article_image` filter.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return array{url: string, width: int, height: int}|null
	 */
	private function articleImage(\WP_Post $post): ?array
	{
		$image = $this->attachmentImage((int) get_post_thumbnail_id($post));
		if (null === $image) {
			$image = $this->contentImage((string) $post->post_content);
		}

		/**
		 * Filters the Article image.
		 *
		 * @param array{url: string, width: int, height: int}|null $image Image (full size), null = no image property.
		 * @param \WP_Post                                          $post  Post.
		 */
		$image = apply_filters('aeg_article_image', $image, $post);

		if (! is_array($image) || '' === trim((string) ($image['url'] ?? ''))) {
			return null;
		}

		return [
			'url'    => trim((string) $image['url']),
			'width'  => max(0, (int) ($image['width'] ?? 0)),
			'height' => max(0, (int) ($image['height'] ?? 0)),
		];
	}

	/**
	 * First content image that is a Media Library attachment of at least
	 * MIN_CONTENT_IMAGE_PIXELS, at its full size. The attachment is found by
	 * the wp-image-{ID} class (block and classic editors) or, without it, by
	 * the image address (a resized copy -300x200 maps to its original).
	 * Images from other sites and small images (icons, partner logos) are
	 * skipped.
	 *
	 * @param string $content Raw post content.
	 *
	 * @return array{url: string, width: int, height: int}|null
	 */
	private function contentImage(string $content): ?array
	{
		if ('' === $content || false === stripos($content, '<img')) {
			return null;
		}
		if (! preg_match_all('/<img\b[^>]*>/i', $content, $tags)) {
			return null;
		}

		foreach (array_slice($tags[0], 0, self::MAX_CONTENT_IMAGES) as $tag) {
			$attachmentId = 0;
			if (preg_match('/\bwp-image-(\d+)\b/', $tag, $match)) {
				$attachmentId = (int) $match[1];
			} elseif (preg_match('/\ssrc\s*=\s*(["\'])(.*?)\1/is', $tag, $match)) {
				$attachmentId = $this->attachmentIdFromUrl(html_entity_decode(trim($match[2]), ENT_QUOTES));
			}

			$image = $this->attachmentImage($attachmentId);
			if (null !== $image && $image['width'] * $image['height'] >= self::MIN_CONTENT_IMAGE_PIXELS) {
				return $image;
			}
		}

		return null;
	}

	/**
	 * Media Library attachment ID for an image address: the address itself,
	 * then the original of a resized copy (photo-300x200.jpg → photo.jpg).
	 *
	 * @param string $url Image address.
	 *
	 * @return int Attachment ID, 0 when not found.
	 */
	private function attachmentIdFromUrl(string $url): int
	{
		$url = (string) preg_replace('/[?#].*$/', '', $url);
		if ('' === $url || ! preg_match('#^(?:https?:)?//#i', $url) || ! function_exists('attachment_url_to_postid')) {
			return 0;
		}

		$id = (int) attachment_url_to_postid($url);
		if ($id > 0) {
			return $id;
		}

		$original = (string) preg_replace('/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $url);

		return $original !== $url ? (int) attachment_url_to_postid($original) : 0;
	}

	/**
	 * Full-size attachment image with its actual size.
	 *
	 * @param int $attachmentId Attachment ID (0 = none).
	 *
	 * @return array{url: string, width: int, height: int}|null
	 */
	private function attachmentImage(int $attachmentId): ?array
	{
		if ($attachmentId <= 0) {
			return null;
		}

		$src = wp_get_attachment_image_src($attachmentId, 'full');
		if (! is_array($src) || count($src) < 3 || '' === (string) $src[0]) {
			return null;
		}

		return [
			'url'    => (string) $src[0],
			'width'  => (int) $src[1],
			'height' => (int) $src[2],
		];
	}

	/**
	 * Build an entity GraphNode from the domain Entity (§3.2, §5).
	 *
	 * @param Entity $entity Resolved entity (verified|detected).
	 * @return GraphNode
	 */
	private function buildEntityNode(Entity $entity): GraphNode
	{
		$properties = $entity->getProperties();
		$status = $entity->getStatus();
		$confidence = (GraphNode::STATUS_VERIFIED === $status)
			? 1.0
			: $this->clampConfidence($entity->getConfidence());

		$nodeProperties = [
			'same_as'     => $entity->getSameAs(),
			'description' => $entity->getDescription(),
		];
		foreach ($properties as $key => $value) {
			if ('merged_from' === $key) {
				continue; // entity-level history, not a node attribute
			}
			$nodeProperties[$key] = $value;
		}

		return new GraphNode(
			'entity:' . (int) $entity->getId(),
			NodeCategory::ENTITY,
			(string) $entity->getType(),
			(string) $entity->getName(),
			$this->entityProvenance($entity),
			$status,
			$confidence,
			$nodeProperties
		);
	}

	/**
	 * Provenance for an entity node (§5.1).
	 *
	 * @param Entity $entity Entity.
	 * @return Provenance
	 */
	private function entityProvenance(Entity $entity): Provenance
	{
		$properties = $entity->getProperties();
		$source = (string) ($properties['detected_by'] ?? $entity->getSource());
		if ('' === trim($source)) {
			$source = Provenance::SOURCE_MANUAL;
		}
		return new Provenance(
			$source,
			isset($properties['detected_by']) ? (string) $properties['detected_by'] : null,
			isset($properties['verified_by']) ? (int) $properties['verified_by'] : null,
			isset($properties['verified_at']) ? (string) $properties['verified_at'] : null
		);
	}

	/**
	 * Map a storage source value ('manual' / 'detected') to a
	 * provenance source (§5.1): manual stays manual; detected is
	 * resolved to the detector name when known.
	 *
	 * @param string      $storageSource Storage source column value.
	 * @param Entity|null $entity        Related entity (if any).
	 * @return Provenance
	 */
	private function storageProvenance(string $storageSource, ?Entity $entity): Provenance
	{
		if ('manual' === $storageSource) {
			return new Provenance(Provenance::SOURCE_MANUAL);
		}
		if (null !== $entity) {
			$properties = $entity->getProperties();
			$detector = (string) ($properties['detected_by'] ?? '');
			if ('' !== $detector) {
				return new Provenance($detector);
			}
		}
		return new Provenance($storageSource);
	}

	/**
	 * Resolve a semantic-edge endpoint to a node_id present in the
	 * graph; merged endpoints map to their canonical node when the
	 * canonical is included (§4).
	 *
	 * @param int                $entityId         Endpoint entity id.
	 * @param array<int, string> $entityNodeIds    Included entity nodes.
	 * @param array<int, bool>   $resolvedMergedIds Resolved merged ids.
	 * @param array<int, bool>   $excludedIds      Excluded ids.
	 * @return string|null
	 */
	private function resolveEndpointNodeId(
		int $entityId,
		array $entityNodeIds,
		array $resolvedMergedIds,
		array $excludedIds
	): ?string {
		if (isset($entityNodeIds[$entityId])) {
			return $entityNodeIds[$entityId];
		}
		if (isset($excludedIds[$entityId])) {
			return null;
		}
		return null;
	}

	/**
	 * Clamp confidence to [0.0, 1.0].
	 *
	 * @param float $confidence Raw confidence.
	 * @return float
	 */
	private function clampConfidence(float $confidence): float
	{
		return max(0.0, min(1.0, $confidence));
	}

	/**
	 * Build graph metadata (§6.2).
	 *
	 * @param array<string, GraphNode> $nodes            Nodes.
	 * @param array<int, GraphEdge>    $edges            Edges.
	 * @param int                      $resolvedMerged   Resolved merged count.
	 * @param int                      $excludedByStatus Excluded count.
	 * @param array<int, string>       $inferenceApplied Applied rule ids.
	 * @return array<string, mixed>
	 */
	private function buildMetadata(
		array $nodes,
		array $edges,
		int $resolvedMerged,
		int $excludedByStatus,
		array $inferenceApplied
	): array {
		$nodeCounts = [
			NodeCategory::ENTITY  => 0,
			NodeCategory::CONTENT => 0,
			NodeCategory::SYSTEM  => 0,
		];
		$edgeCounts = [];
		$provenanceSummary = [];

		foreach ($nodes as $node) {
			$nodeCounts[$node->category]++;
			$provenanceSummary[$node->provenance->source] =
				($provenanceSummary[$node->provenance->source] ?? 0) + 1;
		}
		foreach ($edges as $edge) {
			$edgeCounts[$edge->type] = ($edgeCounts[$edge->type] ?? 0) + 1;
			$provenanceSummary[$edge->provenance->source] =
				($provenanceSummary[$edge->provenance->source] ?? 0) + 1;
		}

		return [
			'node_counts'        => $nodeCounts,
			'edge_counts'        => $edgeCounts,
			'resolved_merged'    => $resolvedMerged,
			'excluded_by_status' => $excludedByStatus,
			'inference_applied'  => $inferenceApplied,
			'status_inclusion'   => self::STATUS_INCLUSION,
			'provenance_summary' => $provenanceSummary,
		];
	}
}