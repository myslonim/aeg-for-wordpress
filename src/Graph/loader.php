<?php
/**
 * M7 Graph Foundation — value objects (M7.1).
 *
 * Manual loader for the early development stage. Will be replaced
 * by Composer PSR-4 autoloading after core stabilisation
 * (ARCHITECTURE §4.6).
 *
 * @package AEG\Graph
 * @since   1.0.0-alpha8
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/NodeCategory.php';
require_once __DIR__ . '/NodeType.php';
require_once __DIR__ . '/EdgeType.php';
require_once __DIR__ . '/Provenance.php';
require_once __DIR__ . '/GraphNode.php';
require_once __DIR__ . '/GraphEdge.php';
require_once __DIR__ . '/PublicationGraph.php';
require_once __DIR__ . '/GraphProjectionCache.php';
require_once __DIR__ . '/GraphBuilder.php';
require_once __DIR__ . '/InferenceRule.php';
require_once __DIR__ . '/InferenceEngine.php';
require_once __DIR__ . '/GraphIntegration.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/GraphValidator.php';
