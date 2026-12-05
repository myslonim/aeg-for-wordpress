<?php
/**
 * AEG legacy class loader (M10.3, hardened after the 22-Sep deploy incident).
 *
 * Manual require list mirroring the pre-M10.3 main-file wiring.
 * Active loader while vendor/ is not generated; fallback when
 * vendor/autoload.php is missing (deploy safety net).
 * New classes MUST be added here AND to composer.json autoload
 * (PSR-4) until vendor/ generation is enabled.
 *
 * HARDENING (safe degradation): every entry is included through a
 * file_exists() guard with include_once. A partially deployed plugin
 * (missing file) no longer raises a site-wide fatal from this loader:
 * the entry is skipped and logged as "[AEG] Missing class file skipped",
 * and the affected layer degrades via the class_exists() guards in
 * Hooks.php / AdminMenu.php (repair routing, batch routing, submenus).
 * Core layers missing means the plugin simply does not boot while
 * WordPress keeps serving the site — plugin failure must never equal
 * site failure.
 *
 * Load order matters: interfaces and parent classes before their
 * implementations (e.g. AssistedStrategy before HeadingHierarchyStrategy).
 *
 * Not listed here (intentionally):
 * - Graph/Schema classes: loaded by src/Graph/loader.php and
 *   src/Schema/loader.php (procedural functions + idempotent requires);
 * - EntityListTable: extends WP_List_Table (admin-only), loaded lazily
 *   inside AdminMenu::renderEntitiesPage();
 * - templates/*.php: presentation files, included at render time.
 *
 * @package AEG
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Relative paths (from the plugin root) of every class file the
 * platform expects. Grouped by layer; order inside groups follows
 * dependency direction.
 */
$aegClassFiles = [
	/* Core classes. */
	'src/Kernel.php',
	'src/Bootstrap.php',
	'src/Activator.php',
	'src/Deactivator.php',

	/* Support classes. */
	'src/Support/Logger.php',
	'src/Support/SiteIdentity.php',
	'src/Support/SchemaIdentifier.php',
	'src/Support/SchemaExtra.php',
	'src/Support/ArticleType.php',
	'src/Support/PostPermalink.php',
	'src/Support/ExternalArticleType.php',
	'src/Support/AuthorProfileWatcher.php',

	/* Validator System (M9 + M10.5 raw validators). */
	'src/Validator/ValidatorInterface.php',
	'src/Validator/Html/SingleH1Validator.php',
	'src/Validator/Html/MetaDescriptionValidator.php',
	'src/Validator/Html/MaxImagePreviewValidator.php',
	'src/Validator/Html/SocialPreviewValidator.php',
    'src/Validator/Html/ImageAltTextValidator.php',
	'src/Validator/Html/CanonicalUrlValidator.php',
	'src/Validator/Html/HeadingHierarchyValidator.php',
	'src/Validator/Schema/JsonLdExtractor.php',
	'src/Validator/Schema/ArticleSchemaValidator.php',
	'src/Validator/Schema/FaqSchemaValidator.php',
	'src/Validator/Schema/AuthorSchemaValidator.php',
	'src/Validator/Schema/DateModifiedValidator.php',
	'src/Validator/Schema/BreadcrumbValidator.php',
	'src/Validator/Schema/ProductSchemaValidator.php',
	'src/Validator/Schema/ArticleMandatoryFieldsValidator.php',
    'src/Validator/Schema/MainEntityConflictValidator.php',
	'src/Validator/Schema/DescriptionParityValidator.php',
	'src/Validator/Html/AiBlockValidator.php',
	'src/Validator/Html/LeadPlacementValidator.php',
	'src/Validator/Html/SpeakableSelectorValidator.php',
	'src/Validator/Schema/ExtensionBaseDupValidator.php',
	'src/Validator/Schema/ManualMarkupValidator.php',
	'src/Validator/Schema/DateParityValidator.php',
	'src/Validator/Schema/AuthorProfileValidator.php',
	'src/Validator/Schema/ArticleImageFacts.php',
	'src/Validator/Schema/ImageConsistencyValidator.php',
	'src/Validator/Schema/ImageWidthValidator.php',
	'src/Validator/Html/DataEntityValidator.php',
	'src/Validator/Html/DataFactValidator.php',
	'src/Validator/Html/HeadingDepthValidator.php',
	'src/Validator/Schema/ArticleTypeValidator.php',
	'src/Validator/RuleDefinition.php',
	'src/Validator/RuleRegistry.php',
	'src/Validator/ValidatorReport.php',
	'src/Validator/ReportAggregator.php',
	'src/Validator/ValidatorScore.php',
	'src/Validator/ScoreCalculator.php',
	'src/Validator/BulkValidator.php',
	'src/Validator/RuleRunner.php',

	/* Repair Engine (M10.4). */
	'src/Repair/RepairInstruction.php',
	'src/Repair/RepairResult.php',
	'src/Repair/RepairStrategyInterface.php',
	'src/Repair/RepairStrategyRegistry.php',
	'src/Repair/RepairEngine.php',
	'src/Repair/RepairUi.php',
	'src/Repair/Strategies/ManualStrategy.php',
	'src/Repair/Strategies/AssistedStrategy.php',
	'src/Repair/Strategies/AutoStrategy.php',
	'src/Repair/Strategies/LangAttributeStrategy.php',
	'src/Repair/Strategies/SingleH1Strategy.php',
	'src/Repair/Strategies/CanonicalUrlStrategy.php',
	'src/Repair/Strategies/HeadingHierarchyStrategy.php',
	'src/Admin/RepairActionHandler.php',

	/* Batch Repair (M10.4.4). */
	'src/Repair/Batch/BatchPlan.php',
	'src/Repair/Batch/BatchPlanItem.php',
	'src/Repair/Batch/BatchResult.php',
	'src/Repair/Batch/BatchRollbackResult.php',
	'src/Repair/Batch/BatchRepairService.php',
	'src/Admin/BatchRepairPage.php',
	'src/Admin/BatchActionHandler.php',

	/* M10.6: Site Dictionary Manager. */
	'src/Repository/DictionaryRepository.php',
	'src/Entity/DictionaryService.php',
	'src/Entity/BulkEntityScan.php',
	'src/Entity/PersonNameParser.php',
	'src/Admin/DictionaryImport.php',
	'src/Admin/DictionaryPage.php',
	'src/Admin/SiteIdentityPage.php',
	'src/Admin/ArticleTypesTab.php',
	'src/Audit/KnowledgeGraphAudit.php',
	'src/Audit/DictionaryCandidates.php',
	'src/Admin/KnowledgeGraphPage.php',
	'src/Audit/RobotsTxt.php',
	'src/Audit/AiBots.php',
	'src/Audit/LlmsTxt.php',
	'src/Audit/SiteAudit.php',
	'src/Admin/SiteAuditPage.php',
	'src/Facts/FactExtractor.php',
	'src/Facts/FactRegistry.php',
	'src/Admin/FactsPage.php',

	/* Context System. */
	'src/Context/PostContextBuilder.php',

	/* Entity System. */
	'src/Entity/Entity.php',
	'src/Entity/EntityCollection.php',
	'src/Entity/EntityDetector.php',
	'src/Entity/Detectors/WordForms.php',
	'src/Entity/Detectors/OrganizationDetector.php',
	'src/Entity/Detectors/PersonDetector.php',
	'src/Entity/Detectors/PlaceDetector.php',
	'src/Entity/Detectors/ThingDetector.php',
	'src/Entity/Detectors/DefinedTermDetector.php',
	'src/Entity/Detectors/FaqDetector.php',

	/* Repository layer. */
	'src/Repository/EntityRepositoryInterface.php',
	'src/Repository/EntityRepository.php',
	'src/Repository/RelationRepositoryInterface.php',
	'src/Repository/RelationRepository.php',
	'src/Repository/EntityLinkRepositoryInterface.php',
	'src/Repository/EntityLinkRepository.php',

	/* Entity Services (business logic). */
	'src/Entity/EntityService.php',
	'src/Entity/EntityMergeService.php',
	'src/Entity/DictionaryRename.php',

	/* Admin UI (eager: PAGE_SLUG constants used by AdminMenu::registerMenu). */
	'src/Admin/AdminMenu.php',
	'src/Admin/EntityEditPage.php',
	'src/Admin/EntityMergePage.php',
	'src/Admin/ValidatorReportPage.php',
    'src/Admin/EntityMetaBox.php',

	/* Diagnostics System. */
	'src/Diagnostics/EnvironmentDebugger.php',
	'src/Diagnostics/ThemeDebugger.php',
	'src/Diagnostics/PluginDebugger.php',
	'src/Diagnostics/RewriteDebugger.php',
	'src/Diagnostics/PostTypeDebugger.php',
	'src/Diagnostics/TaxonomyDebugger.php',
	'src/Diagnostics/DebugRunner.php',

	/* Hooks. */
	'src/Hooks.php',
];

foreach ( $aegClassFiles as $aegRelativePath ) {
	$aegFullPath = AEG_PLUGIN_PATH . $aegRelativePath;

	if ( file_exists( $aegFullPath ) ) {
		include_once $aegFullPath;
	} else {
		/*
		 * Safe degradation: log and continue. The missing layer is
		 * neutralized downstream by class_exists() guards; the site
		 * keeps serving traffic.
		 */
		error_log( '[AEG] Missing class file skipped (safe degradation): ' . $aegRelativePath ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- SEC-09: a missing class file is reported to the server log (safe degradation, no admin screen at this point).
	}
}

unset( $aegClassFiles, $aegRelativePath, $aegFullPath );