<?php
/**
 * Article node DTO (SCHEMA-ENGINE-DESIGN §3.2, §5.1, M8.1).
 *
 * Thin SchemaNode subclass with a fixed Schema.org @type "Article".
 * Blocking fields (@type, @id, headline, datePublished, url, author,
 * publisher) are enforced by ArticleMapper (M8.2) and Schema Validator
 * (AEG-SCHEMA-008), not by this DTO.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

final class SchemaArticle extends SchemaNode
{
	/**
	 * Constructor.
	 *
	 * @param string|null          $id         @id ({canonical_url}#article-{post_id}, §4.3).
	 * @param string|null          $name       headline.
	 * @param array<string, mixed> $properties Registered properties (camelCase, §5).
	 */
	public function __construct(
		?string $id = null,
		?string $name = null,
		array $properties = []
	) {
		parent::__construct('Article', $id, $name, $properties);
	}
} 