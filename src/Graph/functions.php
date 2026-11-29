<?php
/**
 * AEG Graph public API functions (ARCHITECTURE §3.7, §3.10).
 *
 * @since 1.0.0-alpha8
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if (!function_exists('aeg_graph_rebuild')) {
	/**
	 * Explicit Publication Graph rebuild (GRAPH-BUILDER-DESIGN §6.3, §6.5).
	 *
	 * @param int $postId Post ID.
	 * @return \AEG\Graph\PublicationGraph
	 */
	function aeg_graph_rebuild(int $postId): \AEG\Graph\PublicationGraph
	{
		return \AEG\Graph\GraphIntegration::builder()->rebuild($postId);
	}
}

if (!function_exists('aeg_graph_get')) {
	/**
	 * Read the cached Publication Graph or build lazily.
	 *
	 * @param int $postId Post ID.
	 * @return \AEG\Graph\PublicationGraph
	 */
	function aeg_graph_get(int $postId): \AEG\Graph\PublicationGraph
	{
		return \AEG\Graph\GraphIntegration::builder()->get($postId);
	}
} 