<?php
/**
 * AEG Rule Runner.
 *
 * Executes registered rule validators against a rendered post.
 *
 * M9.1: rule severity is resolved from the machine-readable
 * RuleRegistry (runtime projection of AEG-RULES.md). The temporary
 * DEFAULT_SEVERITY fallback map is removed: an unknown Rule ID is a
 * governance violation — the validator is skipped and a WARNING is
 * logged (context `rule_engine`); no severity is guessed.
 * The `aeg_rule_severity` filter remains as the integration point for
 * profile-level severity overrides (AEG-ENGINE-SPECIFICATION Part VII)
 * and applies only to registered rules.
 *
 * M10.5-full: thirteen validators wired (TECH-001, 003, 004, 006, 007,
 * 008, 009, 010, 011, 012; SCHEMA-012, SCHEMA-014, SCHEMA-015). TECH-009/010/011 implement their Conditions via
 * whole-page audit (JsonLdExtractor for schema rules, heading scan
 * for TECH-011). TECH-010 may FAIL on pages without BreadcrumbList
 * by design (strict interpretation; severity WARNING, ai_ready not
 * blocked).
 *
 * NOTE: The current HTML source (self-HTTP fetch) is a temporary
 * implementation for early alpha versions. It will be replaced by
 * internal rendering or a dedicated service. The source can already
 * be overridden via the `aeg_rendered_html` filter.
 *
 * @package AEG
 * @since   1.0.0-alpha2
 */
declare(strict_types=1);
namespace AEG\Validator;
use AEG\Support\Logger;
use AEG\Validator\Html\SingleH1Validator;
use AEG\Validator\Html\CanonicalUrlValidator;
use AEG\Validator\Html\HeadingHierarchyValidator;
use AEG\Validator\Html\MetaDescriptionValidator;
use AEG\Validator\Schema\ArticleSchemaValidator;
use AEG\Validator\Schema\FaqSchemaValidator;
use AEG\Validator\Schema\AuthorSchemaValidator;
use AEG\Validator\Schema\DateModifiedValidator;
use AEG\Validator\Schema\BreadcrumbValidator;
use AEG\Validator\Html\MaxImagePreviewValidator;
use AEG\Validator\Html\SocialPreviewValidator;
use AEG\Validator\Html\ImageAltTextValidator;
use AEG\Validator\Schema\ProductSchemaValidator;
use AEG\Validator\Schema\ArticleMandatoryFieldsValidator;
use AEG\Validator\Schema\MainEntityConflictValidator;
/**
 * Fetches rendered HTML and runs the validator set.
 */
final class RuleRunner
{
	/**
	 * alpha26: results per post for the current request (see runForPost()).
	 *
	 * @var array<int, array<int, array<string, string>>>
	 */
	private static array $memo = [];

	/** alpha26: posts kept in $memo at most (bulk runs, batch plans). */
	private const MEMO_LIMIT = 20;

	/** alpha26: whether the memo invalidation hooks are added. */
	private static bool $hooked = false;

	/**
	 * Runs validation for a published post.
	 *
	 * Validators whose Rule ID is unknown to the RuleRegistry, or whose
	 * rule is not executable (status !== active or Implemented: No),
	 * are skipped with a WARNING log (governance violation).
	 *
	 * alpha26: one run per post and request. Saving a post ran the rules
	 * three times — each run fetched the rendered page over HTTP — in
	 * Hooks::handlePostSave(), EntityMetaBox::cacheValidationResults() and
	 * ReportAggregator::forPost() called from there. The results are now
	 * kept for the request and dropped as soon as the post or its meta
	 * changes (clean_post_cache, added/updated/deleted_post_meta), so a
	 * repair that edits the post and validates again gets a fresh run.
	 *
	 * @param int $postId WordPress post ID.
	 *
	 * @return array<int, array<string, string>> Raw validator results.
	 */
	public function runForPost(int $postId): array
	{
		self::hookInvalidation();

		if (isset(self::$memo[$postId])) {
			return self::$memo[$postId];
		}

		$results = $this->run($postId);

		// Oldest out first; keys are post IDs, so no array_shift() (it renumbers).
		if (count(self::$memo) >= self::MEMO_LIMIT) {
			unset(self::$memo[array_key_first(self::$memo)]);
		}
		// Also an empty result (page not fetched): one more fetch in the same
		// request would wait for the same timeout again.
		self::$memo[$postId] = $results;

		return $results;
	}

	/**
	 * alpha26: drop the remembered results of a post (it or its meta changed).
	 *
	 * @param mixed $postId Post ID.
	 *
	 * @return void
	 */
	public static function forget($postId): void
	{
		unset(self::$memo[(int) $postId]);
	}

	/**
	 * alpha26: meta hook adapter — ($metaId, $objectId, …).
	 *
	 * @param mixed $metaId   Meta ID(s).
	 * @param mixed $objectId Post ID.
	 *
	 * @return void
	 */
	public static function forgetMeta($metaId, $objectId): void
	{
		self::forget($objectId);
	}

	/**
	 * alpha26: add the memo invalidation hooks once per request.
	 *
	 * @return void
	 */
	private static function hookInvalidation(): void
	{
		if (self::$hooked || ! function_exists('add_action')) {
			return;
		}

		self::$hooked = true;
		add_action('clean_post_cache', [self::class, 'forget'], 10, 1);
		add_action('added_post_meta', [self::class, 'forgetMeta'], 10, 2);
		add_action('updated_post_meta', [self::class, 'forgetMeta'], 10, 2);
		add_action('deleted_post_meta', [self::class, 'forgetMeta'], 10, 2);
	}

	/**
	 * One validation run (the former body of runForPost()).
	 *
	 * @param int $postId WordPress post ID.
	 *
	 * @return array<int, array<string, string>> Raw validator results.
	 */
	private function run(int $postId): array
	{
		$html = $this->getRenderedHtml($postId);
		if ($html === '') {
			Logger::warning('Validation skipped: rendered HTML unavailable.', ['post_id' => $postId]);
			return [];
		}

		/*
		 * rev (правка 1): сырой post_content как отдельная область
		 * для валидаторов, чинящих контент (TECH-011). Не the_content:
		 * источник должен совпадать с областью HeadingHierarchyStrategy::buildPlan().
		 * Ключ 'html' остаётся полным рендером для законных потребителей
		 * (TECH-001 SingleH1, TECH-004 Canonical). См. ARCHITECTURE §2.5
		 * (OCP/SRP) и §4.5 (одна область ответственности на каталог).
		 */
		$post        = get_post($postId);
		$postContent = $post instanceof \WP_Post ? (string) $post->post_content : '';

		// alpha28 (item 7 step 2): what other markup prints as the article type (no extra request).
		if (class_exists('\AEG\Support\ExternalArticleType') && $post instanceof \WP_Post && 'post' === $post->post_type) {
			\AEG\Support\ExternalArticleType::record($postId, $html);
		}

		$asset = [
			'post_id' => $postId,
			'url'     => (string) \AEG\Support\PostPermalink::get($postId),
			'html'    => $html,
			'content' => $postContent,
		];
		$results = [];
		foreach ($this->getValidators() as $validator) {
			$ruleId     = $validator->getRuleId();
			$definition = RuleRegistry::get($ruleId);
			if (null === $definition) {
				Logger::warning(
					'Unknown rule id: validator skipped.',
					[
						'context' => 'rule_engine',
						'rule_id' => $ruleId,
						'post_id' => $postId,
					]
				);
				continue;
			}
			if (! RuleRegistry::canExecute($ruleId)) {
				Logger::warning(
					'Rule not executable (status/implemented): validator skipped.',
					[
						'context' => 'rule_engine',
						'rule_id' => $ruleId,
						'status'  => $definition->status,
						'post_id' => $postId,
					]
				);
				continue;
			}
			$result            = $validator->validate($asset);
			$result['rule_id'] = $ruleId;
			$results[]         = $result;
			$this->logResult($result, $definition, $postId);
		}
		/**
		 * Fires after rule validation completes.
		 *
		 * @param int   $postId  Validated post ID.
		 * @param array $results Raw validator results.
		 */
		do_action('aeg_rules_validated', $postId, $results);
		return $results;
	}
	/**
	 * Retrieves the rendered HTML for a post.
	 *
	 * The HTML source is replaceable: a consumer may provide it via
	 * the `aeg_rendered_html` filter (internal rendering, page cache,
	 * dedicated service). When the filter returns an empty string,
	 * the temporary self-HTTP fetch is used.
	 *
	 * @param int $postId WordPress post ID.
	 *
	 * @return string Rendered HTML or empty string on failure.
	 */
	private function getRenderedHtml(int $postId): string
	{
		/**
		 * Filters the rendered HTML used by rule validators.
		 *
		 * @param string $html   Rendered HTML (empty by default).
		 * @param int    $postId WordPress post ID.
		 */
		$html = (string) apply_filters('aeg_rendered_html', '', $postId);
		if ($html !== '') {
			return $html;
		}
		return $this->fetchViaHttp($postId);
	}
	/**
	 * TEMPORARY: fetches the rendered HTML over HTTP (site requests itself).
	 *
	 * Limitations: self-HTTP requests may be restricted or slow on some
	 * hosting environments. This method is a placeholder for early alpha
	 * versions and MUST be replaced by internal rendering or a dedicated
	 * service in a future milestone.
	 *
	 * Migration plan (B-roadmap, ARCHITECTURE sec.1.3 SSOT / sec.2.4 data flow):
	 * schema-rules (TECH-006 ArticleSchema, TECH-007 JSON-LD read side,
	 * TECH-009 DateModified, TECH-010 BreadcrumbList) currently depend on
	 * this method because they parse ld+json from <head> of the rendered
	 * document. The target state is direct access to _aeg_schema_jsonld
	 * post-meta or SchemaEngine::generateForPost(), eliminating HTTP-fetch
	 * dependence entirely once those rules stop reading rendered HTML.
	 * Content-scoped validators (TECH-011 HeadingHierarchy rev 3, TECH-007
	 * presence heuristic rev 2) already bypass this path via $asset['content']
	 * (raw post_content, added by RuleRunner 'content'-key), so removing
	 * fetchViaHttp before schema-rules migrate would break TECH-006/007-jsonld/
	 * 009/010 silently. Keep until B-roadmap lands.
	 *
	 * @param int $postId WordPress post ID.
	 *
	 * @return string Rendered HTML or empty string on failure.
	 */
	private function fetchViaHttp(int $postId): string
	{
		$response = wp_remote_get((string) \AEG\Support\PostPermalink::get($postId), ['timeout' => 10]);
		if (is_wp_error($response)) {
			return '';
		}
		return (string) wp_remote_retrieve_body($response);
	}
	/**
     * Returns the registered validators.
     *
     * M10.5-full: fifteen implemented validators wired. TECH-016 (Image Alt-Text)
     * added in Phase 2 to ensure accessibility (WCAG 2.1) and SEO compliance.
     *
     * @return ValidatorInterface[]
     */
	private function getValidators(): array
	{
		$validators = [
			new SingleH1Validator(),
			new CanonicalUrlValidator(),
			new ArticleSchemaValidator(),
			new FaqSchemaValidator(),
			new AuthorSchemaValidator(),
			new DateModifiedValidator(),
			new BreadcrumbValidator(),
			new HeadingHierarchyValidator(),
			new MetaDescriptionValidator(),
			new MaxImagePreviewValidator(),
			new SocialPreviewValidator(),
            new ImageAltTextValidator(),
			new ProductSchemaValidator(),
			new ArticleMandatoryFieldsValidator(),
			new MainEntityConflictValidator(),
		];

		/*
		 * alpha25 (M10.7.2 steps 3–5): TECH-017…021. Instantiated only when
		 * the class file is loaded, so a partial deploy skips the rule
		 * instead of a fatal error on post save.
		 */
		$richArticle = [
			'\AEG\Validator\Schema\DescriptionParityValidator',
			'\AEG\Validator\Html\AiBlockValidator',
			'\AEG\Validator\Html\LeadPlacementValidator',
			'\AEG\Validator\Html\SpeakableSelectorValidator',
			'\AEG\Validator\Schema\ExtensionBaseDupValidator',
			'\AEG\Validator\Schema\ManualMarkupValidator', // alpha28: AEG-TECH-022
			'\AEG\Validator\Schema\DateParityValidator', // alpha28: AEG-TECH-023
			'\AEG\Validator\Schema\AuthorProfileValidator', // alpha28: AEG-TECH-024
			'\AEG\Validator\Schema\ImageConsistencyValidator', // alpha28: AEG-TECH-025
			'\AEG\Validator\Schema\ImageWidthValidator', // alpha28: AEG-TECH-026
			'\AEG\Validator\Html\DataEntityValidator', // alpha28: AEG-TECH-027
			'\AEG\Validator\Html\DataFactValidator', // alpha28: AEG-TECH-028
			'\AEG\Validator\Html\HeadingDepthValidator', // alpha28: AEG-TECH-029
			'\AEG\Validator\Schema\ArticleTypeValidator', // alpha28: AEG-TECH-030
		];
		foreach ($richArticle as $class) {
			if (class_exists($class)) {
				$validators[] = new $class();
			}
		}

		/**
		 * Filters the list of rule validators.
		 *
		 * @param ValidatorInterface[] $validators
		 */
		return apply_filters('aeg_validators', $validators);
	}
	/**
	 * Logs a single validator result.
	 *
	 * Log level is derived from the registry severity
	 * (Rule Registry → Severity → Logger), not from the result:
	 * PASS → debug; otherwise the severity mapping applies.
	 *
	 * @param array<string, string> $result     Validator result.
	 * @param RuleDefinition        $definition Registry definition.
	 * @param int                   $postId     Validated post ID.
	 *
	 * @return void
	 */
	private function logResult(array $result, RuleDefinition $definition, int $postId): void
	{
		$message = sprintf('%s: %s (%s)', $result['rule_id'], $result['result'], $result['evidence']);
		if (in_array($result['result'], ['PASS', 'NOT_APPLICABLE'], true)) {
			Logger::debug($message);
			return;
		}
		$severity = $this->resolveSeverity($definition, $postId);
		$level    = $this->getLogLevelForSeverity($severity);
		switch ($level) {
			case 'error':
				Logger::error($message);
				break;
			case 'warning':
				Logger::warning($message);
				break;
			default:
				Logger::info($message);
		}
	}
	/**
	 * Resolves the effective severity for a registered rule.
	 *
	 * Base value comes from the RuleRegistry (machine-readable
	 * projection of AEG-RULES.md). The `aeg_rule_severity` filter
	 * allows profile-level overrides (AEG-ENGINE-SPECIFICATION
	 * Part VII) for registered rules only.
	 *
	 * @param RuleDefinition $definition Registry definition.
	 * @param int            $postId     Validated post ID.
	 *
	 * @return string ERROR | WARNING | NOTICE.
	 */
	private function resolveSeverity(RuleDefinition $definition, int $postId): string
	{
		/**
		 * Filters the severity of a registered rule.
		 *
		 * @param string $severity Registry severity.
		 * @param string $ruleId   Rule ID.
		 */
		$severity = (string) apply_filters('aeg_rule_severity', $definition->severity, $definition->ruleId);
		if (! in_array($severity, ['ERROR', 'WARNING', 'NOTICE'], true)) {
			Logger::warning(
				'Invalid severity override from aeg_rule_severity; registry value used.',
				[
					'context'  => 'rule_engine',
					'rule_id'  => $definition->ruleId,
					'override' => $severity,
					'post_id'  => $postId,
				]
			);
			return $definition->severity;
		}
		return $severity;
	}
	/**
	 * Maps rule severity to a Logger level.
	 *
	 * ERROR   → error
	 * WARNING → warning
	 * NOTICE  → info
	 *
	 * @param string $severity Rule severity.
	 *
	 * @return string Logger level.
	 */
	private function getLogLevelForSeverity(string $severity): string
	{
		return match ($severity) {
			'ERROR'   => 'error',
			'WARNING' => 'warning',
			'NOTICE'  => 'info',
			default   => 'info',
		};
	}
}