<?php
/**
 * Default PublicationGraphProvider delegating to GraphBuilder
 * (SCHEMA-ENGINE-DESIGN §3.5, M8.1).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

use AEG\Graph\GraphBuilder;
use AEG\Graph\PublicationGraph;

final class GraphBuilderAdapter implements PublicationGraphProviderInterface
{
	private GraphBuilder $builder;

	/**
	 * Constructor.
	 *
	 * @param GraphBuilder|null $builder Builder (optional).
	 */
	public function __construct(?GraphBuilder $builder = null)
	{
		$this->builder = $builder ?? new GraphBuilder();
	}

	/**
	 * {@inheritdoc}
	 */
	public function get(int $postId): PublicationGraph
	{
		return $this->builder->get($postId);
	}
} 