<?php
/**
* AEG Admin Menu.
*
* Registers AEG admin menu pages.
* Entry point for the M6 Entity Manager admin UI and M9.3
* Validator report page. Does not contain business logic;
* rendering is delegated to page controllers.
*
* M6.2: hidden Entity Editor page (aeg-entity).
* M6.3: hidden Entity Merger page (aeg-entity-merge).
* M9.3: visible Validator report page (aeg-validator).
* M10.4.4: visible Batch Repair page (aeg-batch-repair).
* M10.6: visible Dictionary page (aeg-dictionary).
*
* @package AEG
* @since   1.0.0-alpha5
*/
declare(strict_types=1);
namespace AEG\Admin;
use AEG\Entity\EntityService;
use AEG\Repository\EntityRepository;
/**
* Admin menu registration.
*/
final class AdminMenu
{
/**
* Parent menu slug.
*
* @var string
*/
public const MENU_SLUG = 'aeg-entities';
/**
* Required capability for all AEG admin pages.
*
* @var string
*/
public const CAPABILITY = 'manage_options';
/**
* Register WordPress hooks for the admin menu.
*
* Called from Hooks.php.
*
* @return void
*/
public static function register(): void
{
add_action(
'admin_menu',
[ self::class, 'registerMenu' ]
);
}
/**
* Register AEG menu and submenus.
*
* Parent menu: AEG.
* First submenu: Entities (M6.1 Entity Browser).
* Hidden pages (registered with a null parent slug — the
* documented WordPress mechanism for hidden pages):
* - Entity Editor (M6.2): admin.php?page=aeg-entity&id=N;
* - Entity Merger (M6.3): admin.php?page=aeg-entity-merge.
* Visible submenus:
* - Validator (M9.3): admin.php?page=aeg-validator.
* - Batch Repair (M10.4.4): admin.php?page=aeg-batch-repair.
* - Dictionary (M10.6): admin.php?page=aeg-dictionary.
*
* @return void
*/
public static function registerMenu(): void
{
add_menu_page(
__( 'AEG Entities', 'aeg-ai-entity-graph' ),
__( 'AEG', 'aeg-ai-entity-graph' ),
self::CAPABILITY,
self::MENU_SLUG,
[ self::class, 'renderEntitiesPage' ],
'dashicons-share',
30
);
/*
* First submenu shares the parent slug, so it becomes
* the default landing page and avoids a duplicate entry.
*/
add_submenu_page(
self::MENU_SLUG,
__( 'Entities', 'aeg-ai-entity-graph' ),
__( 'Entities', 'aeg-ai-entity-graph' ),
self::CAPABILITY,
self::MENU_SLUG,
[ self::class, 'renderEntitiesPage' ]
);
/*
* M6.2 Entity Editor: hidden admin page.
*/
add_submenu_page(
null,
__( 'Entity Editor', 'aeg-ai-entity-graph' ),
__( 'Entity Editor', 'aeg-ai-entity-graph' ),
self::CAPABILITY,
EntityEditPage::PAGE_SLUG,
[ EntityEditPage::class, 'render' ]
);
/*
* M6.3 Entity Merger: hidden admin page.
*/
add_submenu_page(
null,
__( 'Entity Merger', 'aeg-ai-entity-graph' ),
__( 'Entity Merger', 'aeg-ai-entity-graph' ),
self::CAPABILITY,
EntityMergePage::PAGE_SLUG,
[ EntityMergePage::class, 'render' ]
);
/*
* M9.3 Validator report: visible submenu.
*/
add_submenu_page(
self::MENU_SLUG,
__( 'Validator', 'aeg-ai-entity-graph' ),
__( 'Validator', 'aeg-ai-entity-graph' ),
self::CAPABILITY,
ValidatorReportPage::PAGE_SLUG,
[ ValidatorReportPage::class, 'render' ]
);
/*
* M10.4.4 Batch Repair: visible submenu (guarded: inert if
* Batch layer is absent — matches the class_exists() guard
* used for RepairActionHandler in Hooks.php).
*/
if ( class_exists( '\AEG\Admin\BatchRepairPage' ) ) {
add_submenu_page(
self::MENU_SLUG,
__( 'Batch Repair', 'aeg-ai-entity-graph' ),
__( 'Batch Repair', 'aeg-ai-entity-graph' ),
self::CAPABILITY,
BatchRepairPage::PAGE_SLUG,
[ BatchRepairPage::class, 'render' ]
);
}
/*
* M10.6 Site Dictionary Manager: visible submenu (guarded:
* inert if Dictionary layer is absent).
*/
if ( class_exists( '\AEG\Admin\DictionaryPage' ) ) {
add_submenu_page(
self::MENU_SLUG,
__( 'Dictionary', 'aeg-ai-entity-graph' ),
__( 'Dictionary', 'aeg-ai-entity-graph' ),
self::CAPABILITY,
DictionaryPage::PAGE_SLUG,
[ DictionaryPage::class, 'render' ]
);
}
/*
* Knowledge graph audit (alpha29-dev, AEO/GEO stage 2): guarded.
*/
if ( class_exists( '\AEG\Admin\KnowledgeGraphPage' ) && class_exists( '\AEG\Audit\KnowledgeGraphAudit' ) ) {
add_submenu_page(
self::MENU_SLUG,
__( 'Knowledge graph', 'aeg-ai-entity-graph' ),
__( 'Knowledge graph', 'aeg-ai-entity-graph' ),
self::CAPABILITY,
KnowledgeGraphPage::PAGE_SLUG,
[ KnowledgeGraphPage::class, 'render' ]
);
}
/*
* Site audit (alpha29-dev, AEO/GEO stage 3): guarded.
*/
if ( class_exists( '\AEG\Admin\SiteAuditPage' ) && class_exists( '\AEG\Audit\SiteAudit' ) ) {
add_submenu_page(
self::MENU_SLUG,
__( 'Site audit', 'aeg-ai-entity-graph' ),
__( 'Site audit', 'aeg-ai-entity-graph' ),
self::CAPABILITY,
SiteAuditPage::PAGE_SLUG,
[ SiteAuditPage::class, 'render' ]
);
}
/*
* Fact registry (alpha29-dev, AEO/GEO stage 4): guarded.
*/
if ( class_exists( '\AEG\Admin\FactsPage' ) && class_exists( '\AEG\Facts\FactRegistry' ) ) {
add_submenu_page(
self::MENU_SLUG,
__( 'Facts', 'aeg-ai-entity-graph' ),
__( 'Facts', 'aeg-ai-entity-graph' ),
self::CAPABILITY,
FactsPage::PAGE_SLUG,
[ FactsPage::class, 'render' ]
);
}
/*
* Site Organization (alpha23): publisher and website identity in the
* markup (guarded: inert if the class file is absent).
*/
if ( class_exists( '\AEG\Admin\SiteIdentityPage' ) ) {
add_submenu_page(
self::MENU_SLUG,
__( 'Site Organization', 'aeg-ai-entity-graph' ),
__( 'Organization', 'aeg-ai-entity-graph' ),
'manage_options',
SiteIdentityPage::PAGE_SLUG,
[ SiteIdentityPage::class, 'render' ]
);
}
}
/**
* Render the Entities browser page.
*
* M6.1 Entity Browser entry point.
* Delegates rendering to EntityListTable.
*
* @return void
*/
public static function renderEntitiesPage(): void
{
if ( ! current_user_can( self::CAPABILITY ) ) {
wp_die(
esc_html__(
'You do not have permission to access this page.',
'aeg-ai-entity-graph'
)
);
}
/*
* Lazy-load admin-only dependencies.
* WP_List_Table must never be loaded on frontend.
*/
if ( ! class_exists( '\WP_List_Table' ) ) {
require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}
require_once AEG_PLUGIN_PATH . 'src/Admin/EntityListTable.php';
$service = new EntityService( new EntityRepository() );
$table   = new EntityListTable( $service );
$table->prepare_items();
echo '<div class="wrap">';
echo '<h1 class="wp-heading-inline">'
. esc_html__( 'AEG Entities', 'aeg-ai-entity-graph' )
. '</h1>';
echo '<hr class="wp-header-end">';
echo '<form method="get">';
echo '<input type="hidden" name="page" value="'
. esc_attr( self::MENU_SLUG ) . '" />';
$table->search_box(
__( 'Search entities', 'aeg-ai-entity-graph' ),
'aeg-entity'
);
$table->display();
echo '</form>';
echo '</div>';
}
}