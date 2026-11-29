<?php
declare(strict_types=1);

namespace AEG\Entity;

use AEG\Entity\Detectors\OrganizationDetector;
use AEG\Entity\Detectors\PersonDetector;
use AEG\Entity\Detectors\PlaceDetector;
use AEG\Support\Logger;

/**
 * Detects entities from normalized Post Context.
 *
 * This is the first stage of the AEG Entity Pipeline.
 * Runs all registered detectors and merges their results
 * into a single EntityCollection.
 *
 * @package AEG
 * @since   1.0.0-alpha2
 */
final class EntityDetector
{
    /**
     * Detect entities from Post Context.
     *
     * @param array<string, mixed> $context Normalized post context.
     *
     * @return EntityCollection
     */
    public static function detect(array $context): EntityCollection
    {
        $postId = (int) ($context['post_id'] ?? 0);

        Logger::debug(
            'Entity detection started',
            ['post_id' => $postId]
        );

        /*
         * Collection MUST be initialized before the detector loop.
         * Do not move this line.
         */
        $entities = new EntityCollection();

        $detectors = [
            OrganizationDetector::class,
            PersonDetector::class,
            PlaceDetector::class,
        ];

        /*
         * alpha28: objects and models (Site Dictionary tab "Things"). Guarded:
         * a partial deploy without the file keeps the three detectors above.
         */
        if (class_exists('\AEG\Entity\Detectors\ThingDetector')
            && class_exists('\AEG\Graph\NodeType')
            && \AEG\Graph\NodeType::isValid('Thing')
        ) {
            $detectors[] = '\AEG\Entity\Detectors\ThingDetector';
        }

        // alpha28: terms (Site Dictionary tab "Terms"), guarded the same way.
        if (class_exists('\AEG\Entity\Detectors\DefinedTermDetector')
            && class_exists('\AEG\Graph\NodeType')
            && \AEG\Graph\NodeType::isValid('DefinedTerm')
        ) {
            $detectors[] = '\AEG\Entity\Detectors\DefinedTermDetector';
        }

        /**
         * Filters the list of entity detector classes.
         *
         * @param array<class-string> $detectors Detector class names.
         */
        $detectors = apply_filters('aeg_entity_detectors', $detectors);

        foreach ($detectors as $detector) {
            $result = $detector::detect($context);

            /*
             * Defensive guard: skip non-collection results
             * instead of crashing the whole pipeline.
             */
            if (! $result instanceof EntityCollection) {
                Logger::error(
                    'Detector returned invalid result',
                    [
                        'post_id'  => $postId,
                        'detector' => (string) $detector,
                    ]
                );

                continue;
            }

            foreach ($result->all() as $entity) {
                $entities->add($entity);
            }
        }

        Logger::debug(
            'Entity detection finished',
            [
                'post_id' => $postId,
                'found'   => $entities->count(),
            ]
        );

        return $entities;
    }
} 