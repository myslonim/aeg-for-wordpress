<?php
/**
 * AEG Entity List Table.
 *
 * M6.1 Entity Browser. Renders the global entity registry
 * as a WordPress admin table with type/status filters,
 * name search and pagination.
 *
 * M6.2: the Name column carries an "Edit" row action linking
 * to the Entity Editor card (EntityEditPage).
 * M6.3: the Name column carries a "Merge" row action linking
 * to the Entity Merger (EntityMergePage) with the entity
 * preselected as source; hidden for entities already merged
 * (a merged entity cannot be a merge source, §12.2).
 *
 * Loaded lazily from AdminMenu::renderEntitiesPage() only.
 *
 * @package AEG
 * @since   1.0.0-alpha5
 */

declare(strict_types=1);

/*
 * Justified exception (SECURITY-AUDIT.md §8): the GET parameters read here only choose what the
 * admin screen shows (tab, filter, page, the notice after a redirect, the start of a run whose
 * AJAX steps check their own nonce). Every change of data is a POST checked with a nonce and
 * current_user_can().
 */
// phpcs:disable WordPress.Security.NonceVerification.Recommended

namespace AEG\Admin;

use AEG\Entity\EntityService;

/**
 * Entity browser list table.
 */
final class EntityListTable extends \WP_List_Table
{
	/**
	 * Default items per page.
	 *
	 * Used as a fallback when no per-page value has been set via
	 * Screen Options (see get_items_per_page()).
	 *
	 * @var int
	 */
	private const DEFAULT_PER_PAGE = 20;

	/**
	 * Screen Options key for the per-page value.
	 *
	 * @var string
	 */
	private const PER_PAGE_OPTION = 'aeg_entities_per_page';

	/**
	 * Entity service.
	 *
	 * @var EntityService
	 */
	private EntityService $service;

	/**
	 * Constructor.
	 *
	 * @param EntityService $service Entity service.
	 */
	public function __construct( EntityService $service ) {
		$this->service = $service;

		parent::__construct(
			[
				'singular' => 'entity',
				'plural'   => 'entities',
				'ajax'     => false,
			]
		);
	}

	/**
	 * Define table columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array
	{
		return [
			'name'        => __( 'Name', 'aeg-ai-entity-graph' ),
			'entity_type' => __( 'Type', 'aeg-ai-entity-graph' ),
			'status'      => __( 'Status', 'aeg-ai-entity-graph' ),
			'created_at'  => __( 'Created', 'aeg-ai-entity-graph' ),
			'updated_at'  => __( 'Updated', 'aeg-ai-entity-graph' ),
		];
	}

	/**
	 * Sortable columns (none in M6).
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function get_sortable_columns(): array
	{
		return [];
	}

	/**
	 * Load and prepare table items.
	 *
	 * @return void
	 */
	public function prepare_items(): void
	{
		$type    = $this->getFilterValue( 'entity_type' );
		$status  = $this->getFilterValue( 'entity_status' );
		$search  = $this->getFilterValue( 's' );
		$page    = $this->get_pagenum();
		$perPage = (int) $this->get_items_per_page(
			self::PER_PAGE_OPTION,
			self::DEFAULT_PER_PAGE
		);

		$result = $this->service->findFiltered(
			$type,
			$status,
			$search,
			$page,
			$perPage
		);

		$this->items = $result['items'];
		$total       = (int) $result['total'];

		$this->set_pagination_args(
			[
				'total_items' => $total,
				'per_page'    => $perPage,
				'total_pages' => (int) ceil( $total / $perPage ),
			]
		);

		$this->_column_headers = [
			$this->get_columns(),
			[],
			$this->get_sortable_columns(),
		];
	}

	/**
	 * Render the Name column with row actions.
	 *
	 * M6.2: the "Edit" row action opens the Entity Editor card.
	 * M6.3: the "Merge" row action opens the Entity Merger with
	 * the entity preselected as source; not shown for entities
	 * already merged (a merged entity cannot be a merge source,
	 * ENTITY-MANAGER-DESIGN §12.2).
	 *
	 * The slugs are taken from EntityEditPage::PAGE_SLUG and
	 * EntityMergePage::PAGE_SLUG, therefore both page classes must
	 * be loaded before the table renders (see aeg-ai-entity-graph.php,
	 * Admin UI block).
	 *
	 * @param array<string, mixed> $item Row data.
	 *
	 * @return string
	 */
	public function column_name( $item ): string
	{
		$name     = (string) ( $item['name'] ?? '' );
		$entityId = (int) ( $item['id'] ?? 0 );
		$status   = (string) ( $item['status'] ?? '' );

		$output = '<strong>' . esc_html( $name ) . '</strong>';

		if ( $entityId > 0 ) {
			$editUrl = admin_url(
				'admin.php?page=' . EntityEditPage::PAGE_SLUG . '&id=' . $entityId
			);

			$actions = [
				'edit' => '<a href="' . esc_url( $editUrl ) . '">'
					. esc_html__( 'Edit', 'aeg-ai-entity-graph' )
					. '</a>',
			];

			if ( 'merged' !== $status ) {
				$mergeUrl = admin_url(
					'admin.php?page=' . EntityMergePage::PAGE_SLUG . '&source=' . $entityId
				);

				$actions['merge'] = '<a href="' . esc_url( $mergeUrl ) . '">'
					. esc_html__( 'Merge', 'aeg-ai-entity-graph' )
					. '</a>';
			}

			$output .= $this->row_actions( $actions );
		}

		return $output;
	}

	/**
	 * Default column renderer.
	 *
	 * @param array<string, mixed> $item        Row data.
	 * @param string               $column_name Column key.
	 *
	 * @return string
	 */
	public function column_default( $item, $column_name ): string
	{
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	/**
	 * Status column: display label; the stored code stays in the row data.
	 *
	 * @param array<string, mixed> $item Row data.
	 *
	 * @return string
	 */
	public function column_status( $item ): string
	{
		return esc_html( EntityService::statusLabel( (string) ( $item['status'] ?? '' ) ) );
	}

	/**
	 * Render type and status filter dropdowns.
	 *
	 * @param string $which Table position (top|bottom).
	 *
	 * @return void
	 */
	protected function extra_tablenav( $which ): void
	{
		if ( $which !== 'top' ) {
			return;
		}

		$currentType   = $this->getFilterValue( 'entity_type' );
		$currentStatus = $this->getFilterValue( 'entity_status' );

		echo '<div class="alignleft actions">';

		echo '<select name="entity_type">';
		echo '<option value="">' . esc_html__( 'All types', 'aeg-ai-entity-graph' ) . '</option>';

		foreach ( $this->service->findTypes() as $type ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $type ),
				selected( $currentType, $type, false ),
				esc_html( $type )
			);
		}

		echo '</select>';

		echo '<select name="entity_status">';
		echo '<option value="">' . esc_html__( 'All statuses', 'aeg-ai-entity-graph' ) . '</option>';

		foreach ( $this->service->getAllowedStatuses() as $status ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $status ),
				selected( $currentStatus, $status, false ),
				esc_html( EntityService::statusLabel( (string) $status ) )
			);
		}

		echo '</select>';

		submit_button( __( 'Filter', 'aeg-ai-entity-graph' ), '', 'filter_action', false );

		echo '</div>';
	}

	/**
	 * Message when no entities match.
	 *
	 * @return void
	 */
	public function no_items(): void
	{
		esc_html_e( 'No entities found.', 'aeg-ai-entity-graph' );
	}

	/**
	 * Safely read a filter value from the request.
	 *
	 * @param string $key Request parameter key.
	 *
	 * @return string|null
	 */
	private function getFilterValue( string $key ): ?string
	{
		if ( ! isset( $_REQUEST[ $key ] ) ) {
			return null;
		}

		$value = sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) );

		return $value === '' ? null : $value;
	}
} 