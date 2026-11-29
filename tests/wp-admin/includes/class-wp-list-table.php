<?php
/**
 * Test fixture at core's path: ABSPATH is tests/ (tests/payload-stubs.php),
 * so the plugin's own `require_once ABSPATH . 'wp-admin/includes/
 * class-wp-list-table.php'` loads this stand-in for core's WP_List_Table,
 * with the members the plugin's two list tables use.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

// phpcs:ignoreFile -- test fixture.

if ( ! class_exists( 'WP_List_Table', false ) ) {
	class WP_List_Table {
		/** @var array<int, mixed> */
		public $items = [];

		/** @var array<int, mixed> */
		public $_column_headers = [];

		/** @var array<string, mixed> */
		public array $_args = [];

		/** @var array<string, mixed> */
		public array $pagination_args = [];

		/** @param array<string, mixed> $args */
		public function __construct( $args = [] ) {
			$this->_args = $args;
		}

		public function get_pagenum() {
			return max( 1, (int) ( $GLOBALS['bffrm_test_pagenum'] ?? 1 ) );
		}

		/** @param array<string, mixed> $args */
		public function set_pagination_args( $args ) {
			$this->pagination_args = $args;
		}

		/** @param array<string, string> $actions */
		protected function row_actions( $actions, $always_visible = false ) {
			return '<div class="row-actions">' . implode( ' | ', $actions ) . '</div>';
		}

		public function display() {
			echo '<table class="wp-list-table" data-rows="' . count( (array) $this->items ) . '"></table>';
		}
	}
}
