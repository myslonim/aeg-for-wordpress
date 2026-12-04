<?php
/**
 * Registers WordPress hooks for AEG.
 *
 * M10.4: registers the Repair Engine admin-post handler
 * (AEG\Admin\RepairActionHandler) so repair apply requests
 * (admin-post.php?action=aeg_repair_apply) are routed.
 * Registration is guarded by class_exists() so a missing Repair
 * layer cannot fatal the boot path (legacy-autoload safety net).
 *
 * M10.4.4: registers the Batch Repair admin-post handler
 * (AEG\Admin\BatchActionHandler) so batch preview / apply / rollback
 * requests are routed. Same class_exists() guard pattern.
 *
 * M10.6: registers the Site Dictionary Manager service
 * (AEG\Entity\DictionaryService) so user-defined dictionary entries
 * are merged with built-in detector dictionaries.
 *
 * @package AEG
 */
declare(strict_types=1);

namespace AEG;

use AEG\Admin\AdminMenu;
use AEG\Context\PostContextBuilder;
use AEG\Diagnostics\DebugRunner;
use AEG\Entity\EntityCollection;
use AEG\Entity\EntityDetector;
use AEG\Repository\EntityLinkRepository;
use AEG\Repository\EntityRepository;
use AEG\Support\Logger;

/**
 * Registers WordPress hooks for AEG.
 */
class Hooks
{
    /**
     * alpha26: editorial choice "do not link to this post" — the same value
     * as EntityLinkRepository::EXCLUDED_CONTEXT, kept local so that a
     * partially deployed plugin (older repository file) never fails here.
     */
    private const EXCLUDED_CONTEXT = 'excluded';

    /**
     * Register WordPress hooks.
     *
     * @return void
     */
    public static function register(): void
    {
        add_action(
            'save_post',
            [ self::class, 'handlePostSave' ],
            10,
            3
        );

        /**
         * Register AEG admin menu (M6 Entity Manager).
         */
        AdminMenu::register();

        /**
         * Run AEG diagnostics.
         */
        if (
            defined( 'WP_DEBUG' )
            && WP_DEBUG
        ) {
            add_action(
                'init',
                static function (): void {
                    DebugRunner::run();
                },
                999
            );
        }

        /**
         * M7.5: Graph integration hooks (invalidation/rebuild, §6.5).
         */
        (new \AEG\Graph\GraphIntegration())->register();

        // Schema Engine (M8.7): wp_head output + schema cache invalidation.
        \AEG\Schema\SchemaOutput::register();
        \AEG\Schema\SchemaProjectionCache::register();

        // Site identity (alpha23): rebuild cached projections when the
        // organization / website data or its sources change.
        if ( class_exists( '\AEG\Support\SiteIdentity' ) ) {
            \AEG\Support\SiteIdentity::register();
        }

        // alpha26: author name / page / bio change → rebuild cached markup.
        if ( class_exists( '\AEG\Support\AuthorProfileWatcher' ) ) {
            \AEG\Support\AuthorProfileWatcher::register();
        }

        // M10.8: Entity MetaBox for post editor.
        if ( class_exists( '\AEG\Admin\EntityMetaBox' ) ) {
            \AEG\Admin\EntityMetaBox::register();
        }

        		/**
		 * R4 (v1.2 §5.3): FAQ content-node provider (DETECTOR-CONTRACT v1.1 §9).
		 * Guarded by class_exists(): a missing detector layer degrades to an
		 * empty contributor list (Graph Builder step 2b becomes a no-op),
		 * keeping the site alive on partial deploys (legacy-autoload safety net).
		 */
		if ( class_exists( '\AEG\Entity\Detectors\FaqDetector' ) ) {
			add_filter(
				'aeg_graph_content_nodes',
				[ '\AEG\Entity\Detectors\FaqDetector', 'provideContentNodes' ],
				10,
				2
			);
		}

        /**
         * M10.4: Repair Engine admin-post handler (apply repair actions).
         *
         * Guarded by class_exists(): if the Repair layer is not loaded
         * (legacy-autoload without the Repair block), boot continues
         * without repair routing instead of raising a fatal.
         */
        if ( class_exists( '\AEG\Admin\RepairActionHandler' ) ) {
            ( new \AEG\Admin\RepairActionHandler() )->register();
        }

        /**
         * M10.6: Site Dictionary Manager.
         *
         * Registers filters to merge user-defined dictionary entries
         * with built-in detector dictionaries.
         *
         * Guarded by class_exists(): if the Dictionary layer is not loaded
         * (legacy-autoload without the Dictionary block), boot continues
         * without dictionary merging instead of raising a fatal.
         */
        if ( class_exists( '\AEG\Entity\DictionaryService' ) ) {
            ( new \AEG\Entity\DictionaryService() )->register();
        }

        /*
         * alpha24: the person named in the post title is its main topic
         * (about by default; the editor's choice still wins). Guarded for
         * partial deploys.
         */
        if ( method_exists( '\AEG\Entity\PersonNameParser', 'titleLinkContext' ) ) {
            add_filter(
                'aeg_entity_link_default_context',
                [ '\AEG\Entity\PersonNameParser', 'titleLinkContext' ],
                10,
                3
            );
        }

        /**
         * M10.4.4: Batch Repair admin-post handler (preview / apply / rollback).
         *
         * Guarded by class_exists(): if the Batch layer is not loaded
         * (legacy-autoload without the Batch block), boot continues
         * without batch routing instead of raising a fatal.
         */
        if ( class_exists( '\AEG\Admin\BatchActionHandler' ) ) {
            ( new \AEG\Admin\BatchActionHandler() )->register();
        }

/**
 * M9.4 fix: bulk validation POST must be handled at admin_init,
 * BEFORE the admin header is output; otherwise the PRG redirect
 * fails ("headers already sent") and exit leaves a blank page.
 */
add_action( 'admin_init', [ \AEG\Admin\ValidatorReportPage::class, 'handlePostback' ] );

/*
 * alpha26: log files get a random part in their names once (older files
 * renamed). Guarded for partial deploys (older Logger).
 */
if ( method_exists( '\AEG\Support\Logger', 'secureExisting' ) ) {
    add_action( 'admin_init', [ \AEG\Support\Logger::class, 'secureExisting' ] );
}

/*
 * alpha27: stored entities get their stable schema id once (@id
 * {home}/#entity-{schema id}); before the entity screen handles a save.
 * Guarded for partial deploys (older repository, missing helper).
 */
if ( method_exists( '\AEG\Repository\EntityRepository', 'maybeAssignSchemaIds' )
    && class_exists( '\AEG\Support\SchemaIdentifier' )
) {
    add_action( 'admin_init', [ \AEG\Repository\EntityRepository::class, 'maybeAssignSchemaIds' ], 5 );
}

/*
 * alpha26: the same for the Entity Editor (save) and the Entity Merger
 * (confirmed merge) — blank page after saving on sites whose admin output
 * is not buffered. Guarded for partial deploys (older page classes).
 */
if ( method_exists( '\AEG\Admin\EntityEditPage', 'handlePostback' ) ) {
    add_action( 'admin_init', [ \AEG\Admin\EntityEditPage::class, 'handlePostback' ] );
}
if ( method_exists( '\AEG\Admin\EntityMergePage', 'handlePostback' ) ) {
    add_action( 'admin_init', [ \AEG\Admin\EntityMergePage::class, 'handlePostback' ] );
}

/*
 * alpha24: steps of the bulk run, requested by the validator screen
 * (guarded: an older ValidatorReportPage has no ajaxStep()).
 */
if ( method_exists( '\AEG\Admin\ValidatorReportPage', 'ajaxStep' ) ) {
    add_action( 'wp_ajax_aeg_bulk_step', [ \AEG\Admin\ValidatorReportPage::class, 'ajaxStep' ] );
}

/*
 * alpha24: AEG → Dictionary → "Find entities in all posts" (start /
 * cancel before output; steps via admin-ajax). Guarded for partial deploys.
 */
if ( method_exists( '\AEG\Admin\DictionaryPage', 'handleScanPostback' ) ) {
    add_action( 'admin_init', [ \AEG\Admin\DictionaryPage::class, 'handleScanPostback' ] );
    add_action( 'wp_ajax_aeg_entity_scan_step', [ \AEG\Admin\DictionaryPage::class, 'ajaxScanStep' ] );
}
        Logger::debug(
            'Hooks registered'
        );
    }

    /**
     * Handles post save event.
     *
     * @param int      $postId Post ID.
     * @param \WP_Post $post   Post object.
     * @param bool     $update Whether this is an existing post update.
     *
     * @return void
     */
    public static function handlePostSave(
        int $postId,
        \WP_Post $post,
        bool $update
    ): void {
        if (
            wp_is_post_revision( $postId )
            || wp_is_post_autosave( $postId )
        ) {
            return;
        }

        self::detectAndPersist( $postId, $post );

        /*
         * alpha26: no validation run here any more. Its results were only
         * written to the debug log (nothing listens to aeg_rules_validated),
         * while the AEG block validates the saved post itself at save_post
         * priority 20 (EntityMetaBox::cacheValidationResults()) — and each
         * run fetched the rendered page over HTTP. One run per save now,
         * shared with the report of the block (RuleRunner memo).
         */
    }

    /**
     * Entity detection for one published post without saving it (alpha24,
     * AEG → Dictionary → "Find entities in all posts"): the same detection,
     * storage and graph refresh as a post save, without the validation
     * pipeline (no page fetch), so a whole site can be processed in steps.
     *
     * @param int $postId Post ID.
     *
     * @return int Entities linked to the post, or -1 when the post is skipped
     *             (missing, a revision, not published).
     */
    public static function detectForPost( int $postId ): int
    {
        $post = get_post( $postId );

        if (
            ! $post instanceof \WP_Post
            || wp_is_post_revision( $postId )
            || 'publish' !== $post->post_status
        ) {
            return -1;
        }

        self::detectAndPersist( $postId, $post );

        /*
         * 1.0.0-beta4 (RC-1, defect Д1): the links stored for the post, not
         * the entities detected. An entity the editor marked "do not link
         * to this post" and two detected names of one merged entity were
         * counted, so the bulk search summary showed more links than the
         * database held (topseo.by: 26 shown, 25 stored).
         */
        return count( ( new EntityLinkRepository() )->findByPost( $postId ) );
    }

    /**
     * Detection → storage → graph refresh for a post (shared by the post
     * save and detectForPost()).
     *
     * @param int      $postId Post ID.
     * @param \WP_Post $post   Post object.
     *
     * @return EntityCollection Detected entities (deduplicated when stored).
     */
    private static function detectAndPersist( int $postId, \WP_Post $post ): EntityCollection
    {
        /**
         * Build normalized Post Context.
         */
        $context = PostContextBuilder::build( $post );

        /*
         * Full post content is excluded from logging:
         * the detector still receives the complete context,
         * but the article text never reaches aeg-logs.
         */
        $loggedContext = $context;
        unset( $loggedContext['content'] );

        Logger::debug(
            'Post Context created',
            [
                'post_id' => $postId,
                'context' => $loggedContext,
            ]
        );

        /**
         * Entity detection pipeline.
         */
        $entities = EntityDetector::detect( $context );

        Logger::debug(
            'Entities detected',
            [
                'post_id'  => $postId,
                'entities' => $entities->toArray(),
            ]
        );

        /**
         * Entity Storage pipeline.
         */
        self::persistEntities( $postId, $post, $entities );

        /**
         * Fires after detection/persistence for a saved post.
         *
         * Graph Builder (M7.5) rebuilds the Publication Graph on this
         * event (GRAPH-BUILDER-DESIGN §6.5). Placed AFTER persistEntities
         * so the rebuild reads fresh links, and BEFORE the publish gate
         * so unpublished posts also refresh their projection.
         *
         * @param int      $postId Post ID.
         * @param \WP_Post $post   Post object.
         */
        do_action( 'aeg_post_entities_updated', $postId, $post );

        return $entities;
    }

    /**
     * Persists detected entities and content attribution links.
     *
     * Pipeline: deduplication -> save (upsert) -> replace links.
     * Only published posts populate the Knowledge Graph;
     * unpublished posts have their attribution links removed.
     *
     * @param int              $postId   Post ID.
     * @param \WP_Post         $post     Post object.
     * @param EntityCollection $entities Detected entities.
     *
     * @return void
     */
    private static function persistEntities(
        int $postId,
        \WP_Post $post,
        EntityCollection $entities
    ): void {
        $linkRepository = new EntityLinkRepository();

        /*
         * Graph reflects published content only.
         */
        if ( $post->post_status !== 'publish' ) {
            $linkRepository->unlinkByPost( $postId );
            return;
        }

        if ( $entities->isEmpty() ) {
            $linkRepository->unlinkByPost( $postId );
            return;
        }

        /**
         * Remove duplicate mentions within the publication (§1.6).
         */
        $entities->deduplicate();

        $entityRepository = new EntityRepository();

        /*
         * M10.8.1: editorial about/mentions choices (post meta) are read
         * BEFORE the links are replaced, so re-detection never erases them.
         */
        $editorialContexts = $linkRepository->getEditorialContexts( $postId );

        /**
         * Replace attribution links to reflect current detection.
         */
        $linkRepository->unlinkByPost( $postId );

        $persistedCount = 0;

        /** @var array<int, bool> $linkedIds Entity ids already linked to this post. */
        $linkedIds = [];

        foreach ( $entities->all() as $entity ) {
            $entityId = $entityRepository->save( $entity );

            if ( $entityId < 1 ) {
                continue;
            }

            /*
             * 1.0.0-beta1: a detected name of a merged entity links the canonical
             * entity. Merge moves the links of the merged entity to the canonical
             * one (EntityLinkRepository::moveEntityLinks()); without this the next
             * save re-created the link to the merged entity, the graph resolved it
             * to the canonical node and got the same edge twice (AEG-GRAPH-008).
             */
            $confidence = $entity->getConfidence();
            if ( 'merged' === $entity->getStatus() ) {
                $canonical = $entityRepository->resolveCanonical( $entityId );
                if ( null === $canonical || (int) $canonical->getId() < 1 ) {
                    continue;
                }
                $sourceId = $entityId;
                $entityId = (int) $canonical->getId();
                if ( ! isset( $editorialContexts[ $entityId ] ) && isset( $editorialContexts[ $sourceId ] ) ) {
                    $editorialContexts[ $entityId ] = $editorialContexts[ $sourceId ];
                }
                $entity = $canonical;
            }

            /*
             * One link per entity and post: two detected names of one entity
             * (its name and the name of an entity merged into it) give one link
             * (the table key is post_id + entity_id + context).
             */
            if ( isset( $linkedIds[ $entityId ] ) ) {
                continue;
            }
            $linkedIds[ $entityId ] = true;

            /*
             * alpha26: the editor chose "do not link to this post" (a wrong
             * find). No link for this post, so the entity leaves its markup on
             * every rebuild (save, bulk scan); the entity itself stays for the
             * other posts that mention it.
             */
            if (
                isset( $editorialContexts[ $entityId ] )
                && self::EXCLUDED_CONTEXT === $editorialContexts[ $entityId ]
            ) {
                continue;
            }

            /**
             * Filters the default link context for detected entities.
             *
             * @param string             $context Link context.
             * @param \AEG\Entity\Entity $entity  Entity.
             * @param int                $postId  Post ID.
             */
            $linkContext = apply_filters(
                'aeg_entity_link_default_context',
                'mentions',
                $entity,
                $postId
            );
            $linkSource = 'detected';

            /*
             * M10.8.1: the editor's choice wins over the detected default
             * (manual-wins policy); provenance of such a link is manual.
             */
            if (
                isset( $editorialContexts[ $entityId ] )
                && $editorialContexts[ $entityId ] !== $linkContext
            ) {
                $linkContext = $editorialContexts[ $entityId ];
                $linkSource  = 'manual';
            }

            $linkRepository->link(
                $postId,
                $entityId,
                $linkContext,
                $confidence,
                $linkSource
            );

            $persistedCount++;
        }

        Logger::info(
            'Entities persisted',
            [
                'post_id' => $postId,
                'count'   => $persistedCount,
            ]
        );
    }
}