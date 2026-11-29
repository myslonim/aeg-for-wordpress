<?php
/**
 * PublicationGraph source abstraction (SCHEMA-ENGINE-DESIGN §3.5, M8.1).
 *
 * DIP: Schema Engine depends on this interface, not on GraphBuilder.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

use AEG\Graph\PublicationGraph;

interface PublicationGraphProviderInterface
{
	/**
	 * Provide the Publication Graph for a post.
	 *
	 * @param int $postId Post ID.
	 *
	 * @return PublicationGraph
	 */
	public function get(int $postId): PublicationGraph;
} 