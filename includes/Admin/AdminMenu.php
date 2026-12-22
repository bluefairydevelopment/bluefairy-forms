<?php
/**
 * AdminMenu class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Admin;

use BlueFairy\Forms\Settings;

/**
 * Registers the Tools > BlueFairy Forms admin menu and sub-pages.
 * Also handles the dismissible anti-spam notice.
 */
class AdminMenu {

	/**
	 * The plugin settings, for the settings page.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The Tools > BlueFairy Forms page — one instance for the request, so
	 * maybe_handle_save_early()'s admin_init call and add_menu()'s page
	 * callback share the save outcome it records (WPMAP-492).
	 *
	 * @var FormsListPage
	 */
	private FormsListPage $forms_list_page;

	/**
	 * Menu for these settings.
	 *
	 * @param Settings $settings The plugin settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings        = $settings;
		$this->forms_list_page = new FormsListPage();
	}

	/**
	 * Hook the menu, the anti-spam notice and its dismissal, and the plugin-row link.
	 */
	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_menu' ] );
		add_action( 'admin_init', [ $this->forms_list_page, 'maybe_handle_delete_early' ] );
		add_action( 'admin_init', [ $this->forms_list_page, 'maybe_handle_save_early' ] );
		add_action( 'admin_notices', [ $this, 'maybe_render_antispam_notice' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'maybe_enqueue_antispam_notice_script' ] );
		add_action( 'wp_ajax_bffrm_dismiss_notice', [ $this, 'ajax_dismiss_notice' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( BFFRM_FILE ), [ $this, 'add_upgrade_link' ] );
	}

	/**
	 * Add "Get Forms Pro" to the plugin's row, unless Pro is active.
	 *
	 * @param string[] $links The row's links.
	 * @return string[]
	 */
	public function add_upgrade_link( array $links ): array {
		// Nothing to sell someone who already has it. Without this guard the
		// row still read "Upgrade to Pro" on a site running Pro.
		if ( defined( 'BFFRMP_VERSION' ) ) {
			return $links;
		}

		// "Get", not "Upgrade": Pro is an add-on that runs alongside this
		// plugin, and "upgrade" reads as a replacement.
		array_unshift(
			$links,
			sprintf(
				'<a href="%s" target="_blank" rel="noopener noreferrer" style="font-weight:600;color:#1d4ed8;">%s</a>',
				esc_url( 'https://wordpress.bluefairydevelopment.com/product/bluefairy-forms-pro/' ),
				esc_html__( 'Get Forms Pro', 'bluefairy-forms' )
			)
		);
		return $links;
	}

	/**
	 * Add the forms, submissions and settings pages under Tools.
	 */
	public function add_menu(): void {
		// Main entry under Tools.
		add_management_page(
			__( 'BlueFairy Forms', 'bluefairy-forms' ),
			__( 'BlueFairy Forms', 'bluefairy-forms' ),
			'manage_options',
			'bffrm-forms',
			[ $this->forms_list_page, 'render' ]
		);

		add_submenu_page(
			'tools.php',
			__( 'BlueFairy Forms — Submissions', 'bluefairy-forms' ),
			__( 'BF Forms — Submissions', 'bluefairy-forms' ),
			'manage_options',
			'bffrm-submissions',
			[ new SubmissionsListPage(), 'render' ]
		);

		add_submenu_page(
			'tools.php',
			__( 'BlueFairy Forms — Settings', 'bluefairy-forms' ),
			__( 'BF Forms — Settings', 'bluefairy-forms' ),
			'manage_options',
			'bffrm-settings',
			[ new SettingsPage( $this->settings ), 'render' ]
		);
	}

	/**
	 * Whether the anti-spam cross-promo notice should show: the current
	 * user could dismiss it, it hasn't been dismissed already, and the
	 * Anti-Spam plugin isn't active. Shared by the notice itself and its
	 * script enqueue (WPMAP-473), so the two can never disagree about
	 * whether the notice is on screen.
	 */
	private function should_show_antispam_notice(): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		if ( get_transient( 'bffrm_antispam_notice_dismissed' ) ) {
			return false;
		}

		return ! \BlueFairy\Forms\SpamChecker::antispam_active();
	}

	/**
	 * Display a dismissible admin notice when Anti-Spam is not active.
	 */
	public function maybe_render_antispam_notice(): void {
		if ( ! $this->should_show_antispam_notice() ) {
			return;
		}

		$nonce     = wp_create_nonce( 'bffrm_dismiss_notice' );
		$nonce_url = admin_url( 'admin-ajax.php?action=bffrm_dismiss_notice&_wpnonce=' . $nonce );

		?>
		<div class="notice notice-warning is-dismissible bffrm-antispam-notice" data-dismiss-url="<?php echo esc_url( $nonce_url ); ?>">
			<p>
				<strong><?php esc_html_e( 'Spam protection notice:', 'bluefairy-forms' ); ?></strong>
				<?php
				printf(
					/* translators: 1: opening link tag, 2: closing link tag */
					esc_html__(
						'BlueFairy Forms includes basic spam protection, but for much stronger coverage — including Stop Forum Spam lookup and a shared block log — install the free %1$sBlueFairy Anti-Spam%2$s plugin. No configuration needed; the two plugins detect and use each other automatically.',
						'bluefairy-forms'
					),
					'<a href="https://wordpress.org/plugins/bluefairy-antispam/" target="_blank" rel="noopener noreferrer">',
					'</a>'
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Enqueue the notice's dismiss-click handler as a proper registered
	 * script with an inline body (WPMAP-473), instead of a bare <script>
	 * tag printed from PHP — which WordPress.org's Plugin Check flags on
	 * sight regardless of what the script actually does. Hooked on
	 * admin_enqueue_scripts, which fires on every admin screen the same way
	 * admin_notices does, so should_show_antispam_notice() is checked at
	 * the same point in the request either way and the two can't disagree.
	 */
	public function maybe_enqueue_antispam_notice_script(): void {
		if ( ! $this->should_show_antispam_notice() ) {
			return;
		}

		// A false src is WordPress's documented form for a handle that only
		// carries inline script; WP_Scripts::do_item() prints the inline body
		// for any falsy src, so this is the same output as the '' it replaces.
		wp_register_script( 'bffrm-antispam-notice', false, [], BFFRM_VERSION, true );
		wp_enqueue_script( 'bffrm-antispam-notice' );
		wp_add_inline_script(
			'bffrm-antispam-notice',
			"(function () {\n"
			. "\tdocument.addEventListener('DOMContentLoaded', function () {\n"
			. "\t\tvar notice = document.querySelector('.bffrm-antispam-notice');\n"
			. "\t\tif (!notice) return;\n"
			. "\t\tnotice.addEventListener('click', function (e) {\n"
			. "\t\t\tif (e.target.classList.contains('notice-dismiss')) {\n"
			. "\t\t\t\tvar url = notice.getAttribute('data-dismiss-url');\n"
			. "\t\t\t\tif (url) {\n"
			. "\t\t\t\t\tfetch(url, { method: 'POST', credentials: 'same-origin' });\n"
			. "\t\t\t\t}\n"
			. "\t\t\t}\n"
			. "\t\t});\n"
			. "\t});\n"
			. '}());'
		);
	}

	/**
	 * AJAX handler: dismiss the anti-spam notice for 30 days.
	 */
	public function ajax_dismiss_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '', '', [ 'response' => 403 ] );
		}

		check_ajax_referer( 'bffrm_dismiss_notice' );

		set_transient( 'bffrm_antispam_notice_dismissed', '1', 30 * DAY_IN_SECONDS );

		wp_send_json_success();
	}
}
