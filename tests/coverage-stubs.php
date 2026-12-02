<?php
/**
 * Stubs for the coverage tests (WPMAP-441): hook registration, admin pages,
 * the REST route, cron, WP-CLI and a $wpdb that records every call. Each
 * stub records what it was given in a $GLOBALS['bffrm_test_*'] entry so a
 * test asserts the exact wiring, not only that something happened.
 *
 * Every definition is guarded, so a stub defined earlier wins. Not defined
 * here, on purpose: functions a test defines with eval() in a child process
 * (wp_clear_scheduled_hook, switch_to_blog, restore_current_blog, is_multisite,
 * get_sites, delete_option, delete_transient). Defining them here would make
 * that eval a fatal "cannot redeclare".
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

// phpcs:disable

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\Utils\format_items' ) ) {
		/** Records the call in $GLOBALS['bffrm_test_cli']. */
		function format_items( $format, $items, $fields ) {
			$GLOBALS['bffrm_test_cli'][] = [ 'format_items', $format, $items, $fields ];
		}
	}
}

namespace {
	defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
	defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );

	/** wp_die(): the request ends; here it throws, carrying its arguments. */
	final class BFFRM_Test_Die extends RuntimeException {
		/** @param array<string, mixed>|int|string $args */
		public function __construct( string $message, public mixed $title = '', public mixed $args = [] ) {
			parent::__construct( $message );
		}
	}

	/** wp_send_json_success(): the request ends; here it throws, carrying the data. */
	final class BFFRM_Test_Json extends RuntimeException {
		public function __construct( public mixed $data = null ) {
			parent::__construct( 'json-success' );
		}
	}

	if ( ! function_exists( 'add_action' ) ) {
		/** Records [type, tag, callback, priority, accepted args] in $GLOBALS['bffrm_test_added']. */
		function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
			$GLOBALS['bffrm_test_added'][] = [ 'action', $tag, $callback, $priority, $accepted_args ];
			return true;
		}
	}
	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
			$GLOBALS['bffrm_test_added'][] = [ 'filter', $tag, $callback, $priority, $accepted_args ];
			return true;
		}
	}
	if ( ! function_exists( 'add_shortcode' ) ) {
		function add_shortcode( $tag, $callback ) {
			$GLOBALS['bffrm_test_shortcodes'][ $tag ] = $callback;
		}
	}
	if ( ! function_exists( 'shortcode_atts' ) ) {
		/** As core: the known keys, each from $atts when given. */
		function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
			$out = [];
			foreach ( $pairs as $name => $default ) {
				$out[ $name ] = array_key_exists( $name, (array) $atts ) ? $atts[ $name ] : $default;
			}
			return $out;
		}
	}
	if ( ! function_exists( 'register_block_type' ) ) {
		function register_block_type( $block_type, $args = [] ) {
			$GLOBALS['bffrm_test_blocks'][] = $block_type;
			return true;
		}
	}
	if ( ! function_exists( 'wp_doing_ajax' ) ) {
		function wp_doing_ajax() {
			return ! empty( $GLOBALS['bffrm_test_doing_ajax'] );
		}
	}
	if ( ! function_exists( 'wp_enqueue_style' ) ) {
		function wp_enqueue_style( $handle, $src = '', $deps = [], $ver = false, $media = 'all' ) {
			$GLOBALS['bffrm_test_styles'][] = [ $handle, $src, $deps, $ver ];
		}
	}
	if ( ! function_exists( 'register_rest_route' ) ) {
		function register_rest_route( $route_namespace, $route, $args = [], $override = false ) {
			$GLOBALS['bffrm_test_routes'][] = [ $route_namespace, $route, $args ];
			return true;
		}
	}
	if ( ! function_exists( 'is_admin' ) ) {
		function is_admin() {
			return ! empty( $GLOBALS['bffrm_test_is_admin'] );
		}
	}
	if ( ! function_exists( 'wp_die' ) ) {
		function wp_die( $message = '', $title = '', $args = [] ) {
			throw new BFFRM_Test_Die( (string) $message, $title, $args );
		}
	}
	if ( ! function_exists( 'wp_send_json_success' ) ) {
		function wp_send_json_success( $value = null, $status_code = null, $flags = 0 ) {
			throw new BFFRM_Test_Json( $value );
		}
	}
	if ( ! function_exists( 'check_ajax_referer' ) ) {
		/** Records the action in $GLOBALS['bffrm_test_ajax_referer']. */
		function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) {
			$GLOBALS['bffrm_test_ajax_referer'][] = $action;
			return 1;
		}
	}
	if ( ! function_exists( 'plugin_basename' ) ) {
		function plugin_basename( $file ) {
			return 'bluefairy-forms/' . basename( (string) $file );
		}
	}
	if ( ! function_exists( 'add_management_page' ) ) {
		function add_management_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null ) {
			$GLOBALS['bffrm_test_pages'][] = [ 'tools.php', $page_title, $menu_title, $capability, $menu_slug, $callback ];
			return 'tools_page_' . $menu_slug;
		}
	}
	if ( ! function_exists( 'add_submenu_page' ) ) {
		function add_submenu_page( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null ) {
			$GLOBALS['bffrm_test_pages'][] = [ $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback ];
			return 'tools_page_' . $menu_slug;
		}
	}
	if ( ! function_exists( 'is_singular' ) ) {
		function is_singular( $post_types = '' ) {
			return ! empty( $GLOBALS['bffrm_test_singular'] );
		}
	}
	if ( ! function_exists( 'get_queried_object' ) ) {
		function get_queried_object() {
			return $GLOBALS['bffrm_test_queried'] ?? null;
		}
	}
	if ( ! class_exists( 'WP_Post' ) ) {
		class WP_Post {
			public string $post_content = '';

			public function __construct( string $post_content = '' ) {
				$this->post_content = $post_content;
			}
		}
	}
	if ( ! class_exists( 'WP_Site' ) ) {
		class WP_Site {
			public function __construct( public string $blog_id = '1' ) {}
		}
	}
	if ( ! function_exists( 'wp_next_scheduled' ) ) {
		function wp_next_scheduled( $hook, $args = [] ) {
			return $GLOBALS['bffrm_test_cron'][ $hook ] ?? false;
		}
	}
	if ( ! function_exists( 'wp_schedule_event' ) ) {
		/** Records [timestamp, recurrence, hook] in $GLOBALS['bffrm_test_scheduled']. */
		function wp_schedule_event( $timestamp, $recurrence, $hook, $args = [], $wp_error = false ) {
			$GLOBALS['bffrm_test_scheduled'][]     = [ $timestamp, $recurrence, $hook ];
			$GLOBALS['bffrm_test_cron'][ $hook ] = $timestamp;
			return true;
		}
	}
	if ( ! function_exists( 'wp_schedule_single_event' ) ) {
		/** Records [timestamp, hook, args] in $GLOBALS['bffrm_test_single_scheduled']. */
		function wp_schedule_single_event( $timestamp, $hook, $args = [] ) {
			$GLOBALS['bffrm_test_single_scheduled'][] = [ $timestamp, $hook, $args ];
			return true;
		}
	}
	if ( ! function_exists( 'add_option' ) ) {
		/** As core: never replaces a stored option. Records [name, value, autoload]. */
		function add_option( $option, $value = '', $deprecated = '', $autoload = 'yes' ) {
			$GLOBALS['bffrm_test_added_options'][] = [ $option, $value, $autoload ];
			if ( array_key_exists( $option, $GLOBALS['bffrm_test_options'] ?? [] ) ) {
				return false;
			}
			$GLOBALS['bffrm_test_options'][ $option ] = $value;
			return true;
		}
	}
	// The same store as tests/cache-stubs.php (which these replace when
	// loaded first), plus each transient's expiry for an exact assertion.
	if ( ! function_exists( 'get_transient' ) ) {
		function get_transient( $name ) {
			return $GLOBALS['bffrm_test_transients'][ $name ] ?? false;
		}
	}
	if ( ! function_exists( 'set_transient' ) ) {
		/** Stores in $GLOBALS['bffrm_test_transients'], the expiry in $GLOBALS['bffrm_test_transient_ttl']. */
		function set_transient( $name, $value, $expiration = 0 ) {
			$GLOBALS['bffrm_test_transients'][ $name ]    = $value;
			$GLOBALS['bffrm_test_transient_ttl'][ $name ] = $expiration;
			return true;
		}
	}
	if ( ! function_exists( 'wp_nonce_url' ) ) {
		function wp_nonce_url( $actionurl, $action = -1, $name = '_wpnonce' ) {
			return $actionurl . ( str_contains( (string) $actionurl, '?' ) ? '&' : '?' ) . $name . '=nonce-' . $action;
		}
	}
	if ( ! function_exists( 'esc_js' ) ) {
		function esc_js( $text ) {
			return str_replace( [ "'", '"' ], [ "\\'", '&quot;' ], (string) $text );
		}
	}
	if ( ! function_exists( 'sanitize_html_class' ) ) {
		function sanitize_html_class( $classname, $fallback = '' ) {
			$clean = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) preg_replace( '|%[a-fA-F0-9][a-fA-F0-9]|', '', (string) $classname ) );
			return '' === $clean ? $fallback : $clean;
		}
	}

	if ( ! class_exists( 'WP_CLI' ) ) {
		/** Records each call as [method, message, ...] in $GLOBALS['bffrm_test_cli']. */
		class WP_CLI {
			public static function line( $message = '' ) {
				$GLOBALS['bffrm_test_cli'][] = [ 'line', $message ];
			}

			public static function success( $message ) {
				$GLOBALS['bffrm_test_cli'][] = [ 'success', $message ];
			}

			public static function warning( $message ) {
				$GLOBALS['bffrm_test_cli'][] = [ 'warning', $message ];
			}

			public static function error( $message, $exit = true ) {
				$GLOBALS['bffrm_test_cli'][] = [ 'error', $message, $exit ];
			}

			public static function add_command( $name, $callable, $args = [] ) {
				$GLOBALS['bffrm_test_cli'][] = [ 'add_command', $name, $callable ];
				return true;
			}
		}
	}

	/**
	 * A $wpdb that records every call and answers with what the test set:
	 * $var / $row / $results (a Closure is called with the query).
	 */
	final class BFFRM_Coverage_Wpdb {
		public string $prefix = 'wp_';

		public int $insert_id = 0;

		/** @var string[] */
		public array $queries = [];

		/** @var array<int, array<int, mixed>> */
		public array $inserts = [];

		/** @var array<int, array<int, mixed>> */
		public array $updates = [];

		public mixed $var = null;

		public mixed $row = null;

		public mixed $results = [];

		public mixed $update_result = 1;

		public mixed $query_result = 1;

		public function prepare( string $query, mixed ...$args ): string {
			$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
			return vsprintf( str_replace( [ '%s', '%d' ], [ "'%s'", '%d' ], $query ), $args );
		}

		private function answer( mixed $answer, string $query ): mixed {
			$this->queries[] = $query;
			return $answer instanceof \Closure ? $answer( $query ) : $answer;
		}

		public function get_var( string $query ) {
			return $this->answer( $this->var, $query );
		}

		public function get_row( string $query, $output = null ) {
			return $this->answer( $this->row, $query );
		}

		public function get_results( string $query, $output = null ) {
			return $this->answer( $this->results, $query );
		}

		public function query( string $query ) {
			return $this->answer( $this->query_result, $query );
		}

		public function insert( string $table, array $data, $format = null ) {
			$this->inserts[] = [ $table, $data, $format ];
			return 1;
		}

		public function update( string $table, array $data, array $where, $format = null, $where_format = null ) {
			$this->updates[] = [ $table, $data, $where, $format, $where_format ];
			return $this->update_result;
		}

		public function get_charset_collate(): string {
			return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
		}
	}

	/**
	 * Require $file in a bare `php` child (no bootstrap), with ABSPATH set to
	 * $abspath or left undefined (''): for a file's own direct-request guard
	 * and its WP_List_Table require, which run when the file is first loaded.
	 * Returns [exit status, output, coverage file]; hand the coverage file to
	 * bffrm_probe_keep() once the test has asserted what the child did.
	 *
	 * @return array{0: int, 1: string, 2: string}
	 */
	function bffrm_load_probe( string $file, string $abspath ): array {
		$script = (string) tempnam( sys_get_temp_dir(), 'bffrm-load-' );
		file_put_contents(
			$script,
			<<<'PHP'
<?php
[ , $out, $file, $abspath ] = $argv;
if ( '' !== $abspath ) {
	define( 'ABSPATH', $abspath );
}
if ( '' !== $out && function_exists( '\\pcov\\start' ) ) {
	\pcov\start();
	register_shutdown_function(
		static function () use ( $out ): void {
			\pcov\stop();
			$ran = [];
			foreach ( \pcov\collect( \pcov\all ) as $f => $lines ) {
				if ( ! str_contains( (string) $f, '/includes/' ) ) {
					continue;
				}
				foreach ( $lines as $line => $hits ) {
					if ( $hits > 0 ) {
						$ran[ $f ][] = (int) $line;
					}
				}
			}
			file_put_contents( $out, (string) json_encode( $ran ) );
		}
	);
}
require $file;
echo 'NOT-EXITED', class_exists( 'WP_List_Table', false ) ? ' WP_List_Table' : '';
PHP
		);
		$json = (string) tempnam( sys_get_temp_dir(), 'bffrm-probe-' );
		$root = dirname( __DIR__ );
		$cmd  = escapeshellarg( PHP_BINARY ) . ' -d pcov.enabled=1 -d ' . escapeshellarg( 'pcov.directory=' . $root ) . ' '
			. escapeshellarg( $script ) . ' ' . escapeshellarg( $json ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( $abspath );
		exec( $cmd . ' 2>&1', $lines, $status );
		@unlink( $script );

		return [ (int) $status, implode( "\n", $lines ), $json ];
	}
}
