<?php
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Leads screen: sortable, searchable, paginated.
 */
class LeadVitals_Leads_List_Table extends WP_List_Table {

	const PER_PAGE = 25;

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'lead',
				'plural'   => 'leads',
				'ajax'     => false,
			)
		);
	}

	public function get_columns() {
		$columns = array(
			'created_at'    => __( 'Date', 'leadvitals' ),
			'business_name' => __( 'Business', 'leadvitals' ),
			'target_city'   => __( 'City', 'leadvitals' ),
			'industry'      => __( 'Industry', 'leadvitals' ),
			'lead_name'     => __( 'Name', 'leadvitals' ),
			'lead_email'    => __( 'Email', 'leadvitals' ),
			'lead_phone'    => __( 'Phone', 'leadvitals' ),
			'overall_score' => __( 'Score', 'leadvitals' ),
		);
		return apply_filters( 'leadvitals_lead_columns', $columns );
	}

	protected function get_sortable_columns() {
		return array(
			'created_at'    => array( 'created_at', true ),
			'business_name' => array( 'business_name', false ),
			'overall_score' => array( 'overall_score', false ),
		);
	}

	public function no_items() {
		esc_html_e( 'No leads yet.', 'leadvitals' );
	}

	public function prepare_items() {
		global $wpdb;
		$table = leadvitals_table();

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

		// Whitelisted, never interpolated from the request.
		$orderby_map = array(
			'created_at'    => 'created_at',
			'business_name' => 'business_name',
			'overall_score' => 'overall_score',
		);
		$req_orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby     = isset( $orderby_map[ $req_orderby ] ) ? $orderby_map[ $req_orderby ] : 'created_at';
		$order   = ( isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) ) ? 'ASC' : 'DESC'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$search = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$where  = '';
		$args   = array();
		if ( '' !== $search ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$where = 'WHERE business_name LIKE %s OR lead_name LIKE %s OR lead_email LIKE %s OR target_city LIKE %s';
			$args  = array( $like, $like, $like, $like );
		}

		$total = (int) ( $args
			? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} {$where}", $args ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$paged  = $this->get_pagenum();
		$offset = ( $paged - 1 ) * self::PER_PAGE;

		$query_args = array_merge( $args, array( self::PER_PAGE, $offset ) );
		$this->items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, created_at, business_name, target_city, industry, is_unlisted, lead_name, lead_email, lead_phone, overall_score, webhook_status FROM {$table} {$where} ORDER BY {$orderby} {$order}, id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$query_args
			),
			ARRAY_A
		);

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
				'total_pages' => (int) ceil( $total / self::PER_PAGE ),
			)
		);
	}

	protected function column_default( $item, $column_name ) {
		return isset( $item[ $column_name ] ) ? esc_html( $item[ $column_name ] ) : '';
	}

	protected function column_business_name( $item ) {
		$out = esc_html( $item['business_name'] );
		if ( ! empty( $item['is_unlisted'] ) ) {
			$out .= ' <span style="color:#b32d2e;font-weight:600;">' . esc_html__( '(not on Google)', 'leadvitals' ) . '</span>';
		}
		return $out;
	}

	protected function column_lead_email( $item ) {
		return '<a href="mailto:' . esc_attr( $item['lead_email'] ) . '">' . esc_html( $item['lead_email'] ) . '</a>';
	}

	protected function column_overall_score( $item ) {
		return esc_html( (int) $item['overall_score'] ) . '/100';
	}
}
