<?php
/**
 * M8 Schema Engine — manual loader (SCHEMA-ENGINE-DESIGN, M8.1).
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha9
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/SchemaNode.php';
require_once __DIR__ . '/SchemaDocument.php';
require_once __DIR__ . '/SchemaReference.php';
require_once __DIR__ . '/SchemaImageObject.php';
require_once __DIR__ . '/SchemaGeoCoordinates.php';
require_once __DIR__ . '/SchemaPostalAddress.php';
require_once __DIR__ . '/SchemaListItem.php';
require_once __DIR__ . '/SchemaArticle.php';
require_once __DIR__ . '/SchemaPerson.php';
require_once __DIR__ . '/SchemaOrganization.php';
require_once __DIR__ . '/SchemaPlace.php';
if (is_file(__DIR__ . '/SchemaThing.php')) { // alpha28; guarded for partial deploys
	require_once __DIR__ . '/SchemaThing.php';
}
if (is_file(__DIR__ . '/SchemaDefinedTerm.php')) { // alpha28 (item 6); guarded for partial deploys
	require_once __DIR__ . '/SchemaDefinedTerm.php';
}
require_once __DIR__ . '/SchemaEvent.php';
require_once __DIR__ . '/SchemaWebSite.php';
require_once __DIR__ . '/SchemaBreadcrumbList.php';
require_once __DIR__ . '/PublicationGraphProviderInterface.php';
require_once __DIR__ . '/GraphBuilderAdapter.php';
require_once __DIR__ . '/MapperContractGuard.php';
require_once __DIR__ . '/SchemaUriBuilder.php';
require_once __DIR__ . '/ArticleMapper.php';
require_once __DIR__ . '/EntityMapper.php';
require_once __DIR__ . '/RelationMapper.php';
require_once __DIR__ . '/SiteMapper.php';
require_once __DIR__ . '/SchemaValidationResult.php';
require_once __DIR__ . '/SchemaValidator.php';
require_once __DIR__ . '/SchemaRendererInterface.php';
require_once __DIR__ . '/SchemaRenderer.php';
require_once __DIR__ . '/SchemaProjectionCache.php';
require_once __DIR__ . '/SchemaExtensionProviderInterface.php';
require_once __DIR__ . '/SchemaExtensionManager.php';
require_once __DIR__ . '/SchemaFAQPage.php';
require_once __DIR__ . '/FaqMapper.php';
require_once __DIR__ . '/SchemaDocumentComposer.php';
require_once __DIR__ . '/SchemaOutput.php';