<?php
declare(strict_types=1);

namespace AEG\Schema;

use AEG\Graph\PublicationGraph;

final class SchemaDocumentComposer
{
    private ArticleMapper $articleMapper;
    private EntityMapper $entityMapper;
    private RelationMapper $relationMapper;
    private SiteMapper $siteMapper;
    private ?FaqMapper $faqMapper;

    public function __construct(
        ?ArticleMapper  $articleMapper  = null,
        ?EntityMapper   $entityMapper   = null,
        ?RelationMapper $relationMapper = null,
        ?SiteMapper     $siteMapper     = null,
        ?FaqMapper      $faqMapper      = null
    ) {
        $this->articleMapper  = $articleMapper  ?? new ArticleMapper();
        $this->entityMapper   = $entityMapper   ?? new EntityMapper();
        $this->relationMapper = $relationMapper ?? new RelationMapper();
        $this->siteMapper     = $siteMapper     ?? new SiteMapper();
        $this->faqMapper      = $faqMapper;
    }

    /**
     * Compose the full SchemaDocument for a guarded graph.
     *
     * @param PublicationGraph     $graph   Guarded Publication Graph.
     * @param array<string, mixed> $context Post context (M10.7.1: description, word_count, ai_blocks).
     *
     * @return SchemaDocument
     */
    public function compose(PublicationGraph $graph, array $context = []): SchemaDocument
    {
        $nodes = [];

        // M10.7.1: Pass $context to ArticleMapper
        $article = $this->articleMapper->map($graph, $context);
        if (null !== $article) {
            $this->relationMapper->applyRelations($article, $graph);
            $nodes[] = $article;
        }

        foreach ($this->entityMapper->mapAllEntities($graph) as $entityNode) {
            $nodes[] = $entityNode;
        }

        if (null !== $this->faqMapper) {
            foreach ($this->faqMapper->mapAllFaqs($graph) as $faqNode) {
                $nodes[] = $faqNode;
            }
        }

        $author = $this->siteMapper->mapAuthorNode($graph);
        if (null !== $author) {
            $nodes[] = $author;
        }

        foreach ($this->siteMapper->mapSiteNodes($graph) as $siteNode) {
            $nodes[] = $siteNode;
        }

        return new SchemaDocument($nodes);
    }
}