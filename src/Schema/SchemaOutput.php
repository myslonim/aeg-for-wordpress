<?php
/**
 * WordPress adapter: wp_head JSON-LD output (SCHEMA-ENGINE-DESIGN §3.5, §3.6, §11.1, M8.7).
 *
 * Thin layer between Renderer and WordPress. Pipeline per request:
 *   aeg_schema_output_enabled filter → singular check →
 *   SchemaProjectionCache read → (miss) provider → guard → composer →
 *   extension manager → validator → renderer → cache put → echo.
 *
 * On Validator ERROR the JSON-LD is NOT output and NOT cached
 * (§6.2); the failure is logged by the Validator (§6.3).
 * The Adapter contains no business logic (§3.5).
 *
 * Output safety (§11.1): the JSON is emitted inside
 * <script type="application/ld+json">; the sequence "</" is escaped
 * to "<\/" at echo time only (valid JSON escape) to prevent script
 * breakout; the cached string stays raw.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

namespace AEG\Schema;

use AEG\Support\Logger;

final class SchemaOutput
{
	/**
	 * Register the wp_head hook (priority 1).
	 *
	 * @return void
	 */
	public static function register(): void
	{
		add_action('wp_head', [ self::class, 'renderHead' ], 1);
	}

	/**
	 * wp_head callback: echo the JSON-LD script tag when valid.
	 *
	 * @return void
	 */
	public static function renderHead(): void
	{
		if (! apply_filters('aeg_schema_output_enabled', true)) {
			return;
		}
		if (! is_singular()) {
			return;
		}
		$postId = (int) get_queried_object_id();
		if ($postId <= 0) {
			return;
		}

		$json = self::buildJson($postId);
		if ($json === '') {
			return;
		}

		echo '<script type="application/ld+json">' . str_replace('</', '<\/', $json) . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD from wp_json_encode(); '</' is escaped so the script cannot be closed early; HTML escaping would break the JSON.
	}

	/**
	 * Build (or read from cache) the JSON-LD string for a post.
	 *
	 * @param int $postId Post ID.
	 *
	 * @return string JSON-LD; empty string when blocked or failed.
	 */
	public static function buildJson(int $postId): string
	{
		$cached = SchemaProjectionCache::get($postId);
		if (null !== $cached) {
			return $cached;
		}

		try {
			$provider = new GraphBuilderAdapter();
			$guard    = new MapperContractGuard();
			$composer = new SchemaDocumentComposer(
				null,
				null,
				null,
				null,
				class_exists( '\AEG\Schema\FaqMapper' ) ? new FaqMapper() : null
			);
			$manager  = new SchemaExtensionManager();
			$validator = new SchemaValidator();
			$renderer  = new SchemaRenderer();

			$graph    = $guard->guard($provider->get($postId));
			$document = $composer->compose($graph, self::postContext($postId));
			$document = $manager->apply($document);
			$result   = $validator->validate($document, $graph);

			if ($result->hasErrors()) {
				return '';
			}

			$json = $renderer->render($document);
			if ($json === '') {
				return '';
			}

			SchemaProjectionCache::put($postId, $json);
			return $json;
		} catch (\Throwable $e) {
			Logger::error(
				'Schema output pipeline failed',
				[
					'context' => 'schema_engine',
					'post_id' => $postId,
					'message' => $e->getMessage(),
				]
			);
			return '';
		}
	}

	/**
	 * Post context for the composer (M10.7.1: description, word_count).
	 *
	 * Guarded: a missing PostContextBuilder or post degrades to an
	 * empty context, i.e. Article without description / wordCount
	 * (omission contract), never a failed output.
	 *
	 * @param int $postId Post ID.
	 *
	 * @return array<string, mixed>
	 */
	private static function postContext(int $postId): array
	{
		$post = get_post($postId);
		if (! $post instanceof \WP_Post || ! class_exists('\AEG\Context\PostContextBuilder')) {
			return [];
		}

		return \AEG\Context\PostContextBuilder::build($post);
	}
} 