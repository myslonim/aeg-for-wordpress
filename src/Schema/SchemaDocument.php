<?php
/**
 * Schema Document DTO (SCHEMA-ENGINE-DESIGN §3.2, M8.1).
 *
 * Top-level DTO: immutable @context constant + @graph array.
 * Serialization contract fixed in §3.4: {"@context": ..., "@graph": [...]}.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaDocument
{
	/** Immutable constant; not a public mutable property. */
	public const CONTEXT = 'https://schema.org';

	/** @var SchemaNode[] */
	public array $graph = [];

	/**
	 * Constructor.
	 *
	 * @param array<int, SchemaNode> $graph Nodes.
	 */
	public function __construct(array $graph = [])
	{
		foreach ($graph as $node) {
			if (! $node instanceof SchemaNode) {
				throw new \InvalidArgumentException(
					'SchemaDocument graph accepts SchemaNode instances only.'
				);
			}
		}
		$this->graph = $graph;
	}
} 