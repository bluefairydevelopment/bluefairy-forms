<?php
/**
 * SpamChecker class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms;

/**
 * Spam-checking facade.
 *
 * When BlueFairy Anti-Spam is active it delegates to that plugin via its
 * public action/filter hooks. Otherwise it falls back to self-contained
 * honeypot + timetrap logic that mirrors what Anti-Spam does.
 *
 * Detection: antispam_active() / delegates(). Until 1.1.9 it was
 * function_exists('bfas_plugin'), a function BlueFairy Anti-Spam has never
 * defined (1.1.4 defines BFAS_VERSION and registers the two hooks), so Forms
 * never delegated: with Anti-Spam active, Forms still rendered and checked
 * its own honeypot and time trap, and the settings page and admin notice
 * kept recommending a plugin that was already installed.
 */
class SpamChecker {

	/**
	 * The plugin settings (honeypot switch, minimum time, HMAC key).
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Names the honeypot field is chosen from, one per form type.
	 *
	 * @var string[]
	 */
	private const FIELD_POOL = [
		'website2',
		'address_confirm',
		'phone_verify',
		'url_field',
		'email_confirm2',
		'contact_url',
		'homepage_field',
		'site_address',
	];

	/**
	 * Checker for these settings.
	 *
	 * @param Settings $settings The plugin settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Is BlueFairy Anti-Spam active? (It defines BFAS_VERSION when it loads.)
	 */
	public static function antispam_active(): bool {
		return defined( 'BFAS_VERSION' );
	}

	/**
	 * Hand spam checking to Anti-Spam: only when it is active AND has
	 * registered both hooks, so a form is never left with no protection.
	 */
	public static function delegates(): bool {
		return self::antispam_active()
			&& false !== has_action( 'bluefairy_antispam_render_fields' )
			&& false !== has_filter( 'bluefairy_antispam_check' );
	}

	/**
	 * Render spam-protection fields into the form output.
	 *
	 * @param string $form_type The form type, bffrm_{form_id}.
	 */
	public function render_fields( string $form_type ): void {
		if ( self::delegates() ) {
			do_action( 'bluefairy_antispam_render_fields', $form_type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- BlueFairy Anti-Spam's hook; the name is that plugin's.
			return;
		}

		// Self-contained fallback.
		if ( (bool) $this->settings->get( 'honeypot_enabled', true ) ) {
			$this->render_honeypot( $form_type );
		}

		$this->render_timetrap( $form_type );
	}

	/**
	 * Check whether a submission is spam.
	 *
	 * @param array<string, mixed> $post_data The submitted fields.
	 * @param string               $form_type The form type, bffrm_{form_id}.
	 * @param string               $ip        The client address.
	 * @param string               $email     The submitted email address.
	 */
	public function is_spam( array $post_data, string $form_type, string $ip, string $email ): bool {
		return '' !== $this->reason( $post_data, $form_type, $ip, $email );
	}

	/**
	 * Why a submission is refused, or '' when it is not:
	 *   antispam           BlueFairy Anti-Spam said spam
	 *   honeypot           the hidden field was filled
	 *   timetrap_missing   no time token
	 *   timetrap_tampered  the token does not decode or its signature fails
	 *   timetrap_fast      sent sooner than Minimum Submission Time
	 *   timetrap_expired   the page was loaded more than a day ago. Not
	 *                      spam (WPMAP-152): a page cache serves the form
	 *                      with the token it was cached with, and refusing
	 *                      it as spam lost genuine enquiries silently.
	 *                      SubmissionHandler asks the visitor to send again.
	 *
	 * @param array<string, mixed> $post_data The submitted fields.
	 * @param string               $form_type The form type, bffrm_{form_id}.
	 * @param string               $ip        The client address.
	 * @param string               $email     The submitted email address.
	 */
	public function reason( array $post_data, string $form_type, string $ip, string $email ): string {
		if ( self::delegates() ) {
			return (bool) apply_filters(
				'bluefairy_antispam_check', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- BlueFairy Anti-Spam's hook; the name is that plugin's.
				false,
				$post_data,
				$form_type,
				$ip,
				$email
			) ? 'antispam' : '';
		}

		// Self-contained fallback.
		if ( (bool) $this->settings->get( 'honeypot_enabled', true ) ) {
			if ( $this->check_honeypot( $post_data, $form_type ) ) {
				return 'honeypot';
			}
		}

		return $this->timetrap_reason( $post_data, $form_type );
	}

	/**
	 * A fresh time token for $form_type: [field name => value], or [] when
	 * Anti-Spam renders the fields or no key exists yet. The form's script
	 * fetches this (TokenEndpoint) so a page served from a cache gets a
	 * token from now, not from when the page was cached.
	 *
	 * @param string $form_type The form type, bffrm_{form_id}.
	 * @return array<string, string>
	 */
	public function fresh_fields( string $form_type ): array {
		if ( self::delegates() ) {
			return [];
		}

		$token = $this->timetrap_token( $form_type );

		return null === $token ? [] : [ 'bffrm_tk_' . $form_type => $token ];
	}

	// ------------------------------------------------------------------ //
	// Self-contained honeypot
	// ------------------------------------------------------------------ //

	/**
	 * The honeypot field's name for this form type (stable per type and site).
	 *
	 * Keyed with the site's HMAC secret, so the name cannot be worked out from
	 * the public form id alone (WPMAP-488); the render and check paths both
	 * come through here, so they always agree.
	 *
	 * @param string $form_type The form type, bffrm_{form_id}.
	 */
	private function honeypot_field_name( string $form_type ): string {
		$hmac  = hash_hmac( 'sha256', $form_type, $this->settings->get_ip_hmac_key() );
		$index = hexdec( substr( $hmac, 0, 8 ) ) % count( self::FIELD_POOL );
		return self::FIELD_POOL[ $index ];
	}

	/**
	 * Print the hidden honeypot field.
	 *
	 * @param string $form_type The form type, bffrm_{form_id}.
	 */
	private function render_honeypot( string $form_type ): void {
		$name = esc_attr( $this->honeypot_field_name( $form_type ) );
		echo '<div class="bfas-hp-wrap" aria-hidden="true">';
		echo '<label for="bfas_' . esc_attr( $name ) . '">' . esc_html__( 'Leave this field empty', 'bluefairy-forms' ) . '</label>';
		echo '<input type="text" id="bfas_' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="" class="bfas-hp-field" aria-hidden="true" tabindex="-1" autocomplete="off">';
		echo '</div>';
	}

	/**
	 * Was the honeypot filled (by a visitor; a logged-in user is never caught)?
	 *
	 * @param array<string, mixed> $post_data The submitted fields.
	 * @param string               $form_type The form type, bffrm_{form_id}.
	 */
	private function check_honeypot( array $post_data, string $form_type ): bool {
		if ( is_user_logged_in() ) {
			return false;
		}

		$field = $this->honeypot_field_name( $form_type );
		return isset( $post_data[ $field ] ) && '' !== trim( (string) $post_data[ $field ] );
	}

	// ------------------------------------------------------------------ //
	// Self-contained timetrap
	// ------------------------------------------------------------------ //

	/**
	 * Print the hidden time-token field (nothing without an HMAC key).
	 *
	 * @param string $form_type The form type, bffrm_{form_id}.
	 */
	private function render_timetrap( string $form_type ): void {
		$token = $this->timetrap_token( $form_type );
		if ( null === $token ) {
			return;
		}

		echo '<input type="hidden" name="bffrm_tk_' . esc_attr( $form_type ) . '" value="' . esc_attr( $token ) . '">';
	}

	/**
	 * The signed time token: base64(nonce|timestamp|hmac).
	 *
	 * @param string   $form_type The form type, bffrm_{form_id}.
	 * @param int|null $timestamp When the form was served; now when null.
	 */
	public function timetrap_token( string $form_type, ?int $timestamp = null ): ?string {
		// WPMAP-471 made get_ip_hmac_key() always return a key (it generates
		// and persists one on first need); WPMAP-494 removes the "no key
		// yet" guard that was dead code once that landed.
		$key = $this->settings->get_ip_hmac_key();

		$nonce     = wp_create_nonce( 'bffrm_tt_' . $form_type );
		$timestamp = $timestamp ?? time();
		$hmac      = hash_hmac( 'sha256', $nonce . ':' . $timestamp . ':' . $form_type, $key );

		return base64_encode( $nonce . '|' . $timestamp . '|' . $hmac ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- transport encoding of the signed time token, not obfuscation.
	}

	/**
	 * Why the time token refuses the submission, or '' when it passes.
	 *
	 * @param array<string, mixed> $post_data The submitted fields.
	 * @param string               $form_type The form type, bffrm_{form_id}.
	 */
	private function timetrap_reason( array $post_data, string $form_type ): string {
		if ( is_user_logged_in() ) {
			return '';
		}

		$key = $this->settings->get_ip_hmac_key();

		$field = 'bffrm_tk_' . $form_type;
		$token = isset( $post_data[ $field ] ) ? (string) $post_data[ $field ] : '';

		if ( '' === $token ) {
			return 'timetrap_missing';
		}

		$decoded = base64_decode( $token, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- transport encoding of the signed time token, not obfuscation.
		if ( false === $decoded ) {
			return 'timetrap_tampered';
		}

		$parts = explode( '|', $decoded, 3 );
		if ( 3 !== count( $parts ) ) {
			return 'timetrap_tampered';
		}

		[$nonce, $timestamp_str, $hmac] = $parts;
		$timestamp                      = (int) $timestamp_str;

		$expected = hash_hmac( 'sha256', $nonce . ':' . $timestamp . ':' . $form_type, $key );
		if ( ! hash_equals( $expected, $hmac ) ) {
			return 'timetrap_tampered';
		}

		$elapsed = time() - $timestamp;
		$min     = (int) $this->settings->get( 'min_time_seconds', 3 );

		if ( $elapsed < $min ) {
			return 'timetrap_fast';
		}

		if ( $elapsed > 86400 ) { // One day.
			return 'timetrap_expired';
		}

		return '';
	}
}
