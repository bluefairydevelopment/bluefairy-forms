<?php
/**
 * Plugin class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms;

use BlueFairy\Forms\Admin\AdminMenu;

/**
 * Central plugin bootstrap — wires every component together.
 */
final class Plugin {

	/**
	 * The one instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * The plugin settings, shared by every component.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Read the settings once; use instance().
	 */
	private function __construct() {
		$this->settings = new Settings();
	}

	/**
	 * The plugin, created on first use.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Boot all plugin components.
	 */
	public function boot(): void {
		$this->register_block();
		$this->register_shortcode();
		$this->register_submission_handler();
		$this->register_ajax_nonce();

		// WPMAP-152: pages with a form are not page-cached, and a form served
		// from a cache anyway fetches fresh tokens on load.
		Settings::register(); // Own keys survive an older Forms Pro's sanitiser.
		PageCache::register();
		( new TokenEndpoint( $this->settings ) )->register();
		$this->register_gdpr_hooks();
		$this->register_multisite_hook();
		$this->register_cli();

		if ( is_admin() ) {
			$this->boot_admin();
		}

		// WPMAP-466: the documented free+Pro pattern is the base firing this
		// action once everything above is wired, and an add-on hooking it
		// instead of polling plugins_loaded's hook-priority ordering. Fired
		// from inside boot() itself (not a separate plugins_loaded callback)
		// so it can never fire before the base is actually ready, regardless
		// of what priority anything is hooked at.
		do_action( 'bffrm_loaded', BFFRM_VERSION );
	}

	/**
	 * Register the bluefairy/forms block on init.
	 */
	private function register_block(): void {
		add_action(
			'init',
			function (): void {
				register_block_type( BFFRM_DIR . 'build/blocks/form/block.json' );
			}
		);
	}

	/**
	 * Register the [bluefairy_form slug="contact"] shortcode (id="N" also
	 * accepted; slug wins when both are given — WPMAP-477).
	 */
	private function register_shortcode(): void {
		add_shortcode(
			'bluefairy_form',
			function ( array|string $atts ): string {
				$atts    = shortcode_atts(
					[
						'id'   => 0,
						'slug' => '',
					],
					is_array( $atts ) ? $atts : []
				);
				$form_id = FormRepository::resolve_id( (int) $atts['id'], sanitize_key( (string) $atts['slug'] ) );

				if ( $form_id < 1 ) {
					return '';
				}

				// Skip style enqueue in non-page contexts (REST, AJAX, CLI).
				if ( ! \wp_doing_ajax() && ! defined( 'WP_CLI' ) && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
					\wp_enqueue_style(
						'bffrm-form',
						BFFRM_URL . 'build/blocks/form/style.css',
						[],
						BFFRM_VERSION
					);
				}

				return Renderer::render_form( $form_id );
			}
		);
	}

	/**
	 * Hook the submission handler (visitors and users) and the audit-log prune.
	 */
	private function register_submission_handler(): void {
		$handler = new SubmissionHandler( $this->settings );
		// Both logged-in and guest users submit.
		// Cron callback for audit-log retention. Bound outside is_admin() because
		// WP-Cron requests are not admin requests — binding it in boot_admin()
		// would mean the scheduled event fired with no listener and the table
		// kept growing while the schedule looked healthy.
		add_action(
			'bffrm_prune_audit_log',
			static function (): void {
				( new AuditLogger() )->prune();
			}
		);

		// WPMAP-496: the admin notification is sent from cron, not from the
		// submission request. Bound here for the same reason as the prune above.
		add_action( Mailer::NOTIFY_HOOK, [ new Mailer( $this->settings ), 'notify_admin_scheduled' ], 10, 2 );

		add_action( 'admin_post_bffrm_submit', [ $handler, 'handle' ] );
		add_action( 'admin_post_nopriv_bffrm_submit', [ $handler, 'handle' ] );
	}

	/**
	 * Register the personal-data exporter and eraser.
	 */
	private function register_gdpr_hooks(): void {
		$gdpr = new GdprHandler();
		add_filter( 'wp_privacy_personal_data_exporters', [ $gdpr, 'register_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $gdpr, 'register_eraser' ] );
	}

	/**
	 * Create the tables for each new site of a network.
	 */
	private function register_multisite_hook(): void {
		// Create tables on new site creation in a multisite network.
		add_action(
			'wp_initialize_site',
			function ( \WP_Site $new_site ): void {
				switch_to_blog( (int) $new_site->blog_id );
				( new Installer() )->install_tables();
				restore_current_blog();
			}
		);
	}

	/**
	 * AJAX: a nonce for an action, for administrators.
	 */
	private function register_ajax_nonce(): void {
		add_action(
			'wp_ajax_bffrm_nonce',
			function (): void {
				if ( ! current_user_can( 'manage_options' ) ) {
					wp_die( '', 403 );
				}
				$action = sanitize_text_field( wp_unslash( $_POST['nonce_action'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- this endpoint issues a nonce, so there is none to verify; manage_options is checked above.
				wp_send_json_success( wp_create_nonce( $action ) );
			}
		);
	}

	/**
	 * Register the WP-CLI commands when running under WP-CLI.
	 */
	private function register_cli(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'bluefairy-forms', Cli\CliCommands::class );
	}

	/**
	 * Register the admin menu, notices and links.
	 */
	private function boot_admin(): void {
		$menu = new AdminMenu( $this->settings );
		$menu->register();
	}

	/**
	 * The plugin settings.
	 */
	public function get_settings(): Settings {
		return $this->settings;
	}
}
