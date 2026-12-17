<?php
/**
 * The list of rules on Tools, Redirects.
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Rules_Table extends \WP_List_Table {

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'rule',
				'plural'   => 'rules',
				'ajax'     => false,
			)
		);
	}

	public function get_columns(): array {
		return array(
			'cb'          => '<input type="checkbox">',
			'source'      => __( 'Old address', 'linkferry-redirects' ),
			'target'      => __( 'New address', 'linkferry-redirects' ),
			'status_code' => __( 'Type', 'linkferry-redirects' ),
			'hits'        => __( 'Hits', 'linkferry-redirects' ),
			'last_hit_at' => __( 'Last hit', 'linkferry-redirects' ),
			'note'        => __( 'Note', 'linkferry-redirects' ),
		);
	}

	protected function get_sortable_columns(): array {
		return array(
			'source'      => array( 'source', false ),
			'status_code' => array( 'status_code', false ),
			'hits'        => array( 'hits', true ),
			'last_hit_at' => array( 'last_hit_at', true ),
		);
	}

	protected function get_bulk_actions(): array {
		return array(
			'enable'  => __( 'Enable', 'linkferry-redirects' ),
			'disable' => __( 'Disable', 'linkferry-redirects' ),
			'delete'  => __( 'Delete', 'linkferry-redirects' ),
		);
	}

	/** The list's filters are read-only GET parameters; changes go through nonce-checked actions. */
	private function param( string $name ): string {
		return isset( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	public function prepare_items(): void {
		$per_page = 50;
		$result   = query_rules(
			array(
				'search'   => $this->param( 's' ),
				'status'   => $this->param( 'status' ),
				'orderby'  => $this->param( 'orderby' ),
				'order'    => $this->param( 'order' ),
				'per_page' => $per_page,
				'page'     => $this->get_pagenum(),
			)
		);
		$this->items = $result['items'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'source' );
	}

	protected function get_views(): array {
		$counts  = count_rules();
		$current = $this->param( 'status' );
		$labels  = array(
			/* translators: %s: number of rules. */
			''         => _n_noop( 'All <span class="count">(%s)</span>', 'All <span class="count">(%s)</span>', 'linkferry-redirects' ),
			/* translators: %s: number of rules. */
			'enabled'  => _n_noop( 'Enabled <span class="count">(%s)</span>', 'Enabled <span class="count">(%s)</span>', 'linkferry-redirects' ),
			/* translators: %s: number of rules. */
			'disabled' => _n_noop( 'Disabled <span class="count">(%s)</span>', 'Disabled <span class="count">(%s)</span>', 'linkferry-redirects' ),
		);
		$views   = array();
		foreach ( $labels as $status => $label ) {
			$count            = $counts[ '' === $status ? 'all' : $status ];
			$views[ $status ] = sprintf(
				'<a href="%1$s"%2$s>%3$s</a>',
				esc_url( page_url( '' === $status ? array() : array( 'status' => $status ) ) ),
				$current === $status ? ' class="current" aria-current="page"' : '',
				sprintf( translate_nooped_plural( $label, $count, 'linkferry-redirects' ), number_format_i18n( $count ) )
			);
		}
		return $views;
	}

	public function no_items(): void {
		esc_html_e( 'No redirect rules yet.', 'linkferry-redirects' );
	}

	protected function column_cb( $item ): string {
		return sprintf( '<input type="checkbox" name="rule[]" value="%d">', (int) $item['id'] );
	}

	protected function column_source( array $item ): string {
		$id     = (int) $item['id'];
		$edit   = page_url(
			array(
				'view' => 'edit',
				'id'   => $id,
			)
		);
		$toggle = $item['enabled'] ? 'disable' : 'enable';
		$action = static fn( string $do ): string => wp_nonce_url(
			page_url(
				array(
					'linkferry_do' => $do,
					'id'            => $id,
				)
			),
			'linkferry_' . $do . '_' . $id
		);

		$states = array();
		if ( ! $item['enabled'] ) {
			$states[] = __( 'Disabled', 'linkferry-redirects' );
		}
		if ( 'regex' === $item['match_type'] ) {
			$states[] = __( 'Pattern', 'linkferry-redirects' );
		}
		if ( 'exact' === $item['query_mode'] ) {
			$states[] = __( 'Exact query', 'linkferry-redirects' );
		}
		$state_html = $states ? ' <span class="post-state">(' . esc_html( implode( ', ', $states ) ) . ')</span>' : '';

		$actions = array(
			'edit'  => sprintf( '<a href="%1$s">%2$s</a>', esc_url( $edit ), esc_html__( 'Edit', 'linkferry-redirects' ) ),
			$toggle => sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $action( $toggle ) ),
				esc_html( 'enable' === $toggle ? __( 'Enable', 'linkferry-redirects' ) : __( 'Disable', 'linkferry-redirects' ) )
			),
			'trash' => sprintf( '<a href="%1$s" class="submitdelete">%2$s</a>', esc_url( $action( 'delete' ) ), esc_html__( 'Delete', 'linkferry-redirects' ) ),
		);
		return sprintf( '<strong><a class="row-title" href="%1$s"><code>%2$s</code></a></strong>%3$s', esc_url( $edit ), esc_html( $item['source'] ), $state_html ) . $this->row_actions( $actions );
	}

	protected function column_target( array $item ): string {
		if ( 410 === (int) $item['status_code'] ) {
			return esc_html__( 'None, the page is gone', 'linkferry-redirects' );
		}
		return '<code>' . esc_html( $item['target'] ) . '</code>';
	}

	protected function column_status_code( array $item ): string {
		return esc_html( code_labels()[ (int) $item['status_code'] ] ?? (string) $item['status_code'] );
	}

	protected function column_hits( array $item ): string {
		return esc_html( number_format_i18n( (int) $item['hits'] ) );
	}

	protected function column_last_hit_at( array $item ): string {
		if ( empty( $item['last_hit_at'] ) ) {
			return esc_html__( 'Never', 'linkferry-redirects' );
		}
		$time = strtotime( $item['last_hit_at'] . ' UTC' );
		return esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) );
	}

	protected function column_note( array $item ): string {
		return esc_html( $item['note'] );
	}
}
