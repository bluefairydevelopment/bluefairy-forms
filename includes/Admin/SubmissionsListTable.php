<?php
/**
 * SubmissionsListTable class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Admin;

use BlueFairy\Forms\SubmissionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * WP_List_Table for the submissions list screen.
 */
class SubmissionsListTable extends \WP_List_Table {

	/**
	 * Where the rows come from.
	 *
	 * @var SubmissionRepository
	 */
	private SubmissionRepository $repo;

	/**
	 * One form's submissions, or 0 for all forms.
	 *
	 * @var int
	 */
	private int $form_id;

	/**
	 * Table of $form_id's submissions (0: all forms).
	 *
	 * @param SubmissionRepository $repo    Where the rows come from.
	 * @param int                  $form_id One form's submissions, or 0 for all forms.
	 */
	public function __construct( SubmissionRepository $repo, int $form_id = 0 ) {
		parent::__construct(
			[
				'singular' => 'submission',
				'plural'   => 'submissions',
				'ajax'     => false,
			]
		);
		$this->repo    = $repo;
		$this->form_id = $form_id;
	}

	/**
	 * The columns, by key.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return [
			'id'           => __( 'ID', 'bluefairy-forms' ),
			'form_title'   => __( 'Form', 'bluefairy-forms' ),
			'submitted_at' => __( 'Submitted At', 'bluefairy-forms' ),
			'email'        => __( 'Email', 'bluefairy-forms' ),
			'status'       => __( 'Status', 'bluefairy-forms' ),
			'view'         => __( 'View', 'bluefairy-forms' ),
		];
	}

	/**
	 * The sortable columns.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return [
			'submitted_at' => [ 'submitted_at', true ],
			'id'           => [ 'id', false ],
		];
	}

	/**
	 * Load one page of rows (50) and the pagination.
	 */
	public function prepare_items(): void {
		$per_page = 50;
		$page     = $this->get_pagenum();
		$offset   = ( $page - 1 ) * $per_page;

		// WPMAP-484: a sortable header sends orderby/order. The column must be
		// one this table declares sortable; anything else is the default.
		// A display preference read from the URL, not a state change: no nonce.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( (string) $_GET['orderby'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$order   = isset( $_GET['order'] ) ? strtoupper( sanitize_key( (string) $_GET['order'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$orderby = array_key_exists( $orderby, $this->get_sortable_columns() ) ? $orderby : 'submitted_at';
		$order   = 'ASC' === $order ? 'ASC' : 'DESC';

		$this->items = $this->repo->recent( $per_page, $offset, $this->form_id, $orderby, $order );
		// WPMAP-460: capped — this screen only needs an exact count to
		// decide how many pages to show, which this cap is already past
		// deciding by the time it's reached.
		$total = $this->repo->count( $this->form_id, 10000 );

		$this->set_pagination_args(
			[
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			]
		);

		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns() ];
	}

	/**
	 * A column with no method of its own: the value, escaped.
	 *
	 * @param mixed $item The row, an array<string, mixed> (mixed: WP_List_Table's signature).
	 * @param mixed $column_name The column key.
	 */
	public function column_default( mixed $item, mixed $column_name ): string {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	/**
	 * The email column ((no email) when empty).
	 *
	 * @param mixed $item The row, an array<string, mixed> (mixed: WP_List_Table's signature).
	 */
	public function column_email( mixed $item ): string {
		$email = (string) ( $item['email'] ?? '' );
		return '' !== $email ? esc_html( $email ) : '<em>' . esc_html__( '(no email)', 'bluefairy-forms' ) . '</em>';
	}

	/**
	 * The status column, with a class per status.
	 *
	 * @param mixed $item The row, an array<string, mixed> (mixed: WP_List_Table's signature).
	 */
	public function column_status( mixed $item ): string {
		$status = (string) ( $item['status'] ?? 'new' );
		$class  = 'bffrm-status-' . sanitize_html_class( $status );
		return '<span class="' . esc_attr( $class ) . '">' . esc_html( $status ) . '</span>';
	}

	/**
	 * The View link to the submission's screen.
	 *
	 * @param mixed $item The row, an array<string, mixed> (mixed: WP_List_Table's signature).
	 */
	public function column_view( mixed $item ): string {
		$url = admin_url( 'tools.php?page=bffrm-submissions&submission_id=' . (int) $item['id'] );
		return '<a href="' . esc_url( $url ) . '">' . esc_html__( 'View', 'bluefairy-forms' ) . '</a>';
	}
}
