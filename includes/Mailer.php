<?php
/**
 * Mailer class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms;

/**
 * Sends email notifications via wp_mail().
 *
 * The submission request does not send: it books a WP-Cron event
 * (NOTIFY_HOOK) and notify_admin_scheduled() sends from there (WPMAP-496).
 */
class Mailer {

	/**
	 * WP-Cron hook that sends one submission's admin notification.
	 * Arguments: form ID, submission ID.
	 */
	public const NOTIFY_HOOK = 'bffrm_notify_admin';

	/**
	 * The plugin settings (notification email).
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Mailer for these settings.
	 *
	 * @param Settings $settings The plugin settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * WP-Cron callback for NOTIFY_HOOK: send the admin notification for a
	 * stored submission (WPMAP-496).
	 *
	 * The original request's form, payload and in-memory state are gone by
	 * the time cron runs, so everything is rebuilt from the database. The
	 * payload goes through PayloadValue::for_display(), the one way to read a
	 * stored submission that is still right when Forms Pro has encrypted it.
	 *
	 * @param int $form_id       The form's ID.
	 * @param int $submission_id The stored submission's ID.
	 */
	public function notify_admin_scheduled( int $form_id, int $submission_id ): void {
		$form       = ( new FormRepository() )->find( $form_id );
		$submission = ( new SubmissionRepository() )->find( $submission_id );

		// The form was deleted or the submission erased since the visitor
		// submitted: nothing to notify about.
		if ( null === $form || null === $submission ) {
			return;
		}

		$payload = PayloadValue::for_display( $submission );

		// Kept for an add-on written against the old contract, which read the
		// payload from this global inside bffrm_notification_recipients.
		$GLOBALS['bffrmp_current_payload'] = $payload;
		try {
			$this->notify_admin( $form, $payload, $submission_id );
		} finally {
			unset( $GLOBALS['bffrmp_current_payload'] );
		}
	}

	/**
	 * Send the admin notification for a new submission.
	 *
	 * @param array<string, mixed> $form        The form row from bffrm_forms.
	 * @param array<string, mixed> $payload     Sanitized POST fields.
	 * @param int                  $submission_id The stored submission's ID.
	 */
	public function notify_admin( array $form, array $payload, int $submission_id ): void {
		$to = (string) $this->settings->get( 'notification_email', get_option( 'admin_email' ) );

		$recipients = apply_filters( 'bffrm_notification_recipients', [ $to ], (int) ( $form['id'] ?? 0 ), $form );
		$to         = implode( ', ', array_filter( array_map( 'sanitize_email', (array) $recipients ) ) );

		if ( empty( $to ) ) {
			return;
		}

		// WPMAP-475: this is a PLAIN-TEXT mail (Content-Type: text/plain
		// below). esc_html() HTML-escapes for an HTML sink that doesn't
		// exist here, so "A & B" arrived as "A &amp; B". sanitize_text_field()
		// strips tags and control characters without adding entities — the
		// right sanitizer for a value an admin typed into the form title
		// field, going into a header-safe context (the Subject line) as
		// well as the body.
		$form_title = sanitize_text_field( (string) ( $form['title'] ?? 'Unknown Form' ) );
		// Same reasoning for the site name: decode back any entities a
		// theme or plugin's own 'bloginfo' filter may have added, since
		// get_bloginfo()'s default 'raw' filter can be overridden by code
		// we don't control.
		$site_name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );

		$subject = sprintf(
			// translators: %1$s is the site name, %2$s is the form title.
			__( '[%1$s] New form submission: %2$s', 'bluefairy-forms' ),
			$site_name,
			$form_title
		);

		$body = sprintf(
			/* translators: 1: form title, 2: submission ID */
			__( "A new submission was received for form \"%1\$s\" (ID: #%2\$d).\n\n", 'bluefairy-forms' ),
			$form_title,
			$submission_id
		);

		$body .= __( "--- Submission Details ---\n", 'bluefairy-forms' );

		foreach ( $payload as $key => $value ) {
			// PayloadValue, not (string): an add-on's structured value (a Forms
			// Pro upload) printed "Array" with a PHP warning (WPMAP-147).
			// sanitize_text_field() collapses a multi-line textarea answer
			// to one line; sanitize_textarea_field() strips tags and
			// control characters the same way but keeps \n and \r\n
			// (WPMAP-475).
			$body .= sanitize_text_field( (string) $key ) . ': ' . sanitize_textarea_field( PayloadValue::format( $value ) ) . "\n";
		}

		$admin_url = admin_url( 'tools.php?page=bffrm-submissions&submission_id=' . $submission_id );
		$body     .= "\n" . sprintf(
			/* translators: %s: admin URL */
			__( "View in admin: %s\n", 'bluefairy-forms' ),
			$admin_url
		);

		$headers = [ 'Content-Type: text/plain; charset=UTF-8' ];

		// Reply goes to the visitor (WPMAP-151). Until 1.1.9 only the
		// Content-Type was sent, so replying to a notification wrote to the
		// site itself.
		$reply_to = self::reply_to( $payload );
		if ( '' !== $reply_to ) {
			$headers[] = $reply_to;
		}

		/**
		 * Filter the admin notification's headers.
		 *
		 * @param string[]             $headers    "Name: value" lines.
		 * @param array<string, mixed> $form       The form row.
		 * @param array<string, mixed> $submission ['id' => int, 'payload' => array].
		 */
		$headers = (array) apply_filters(
			'bffrm_notification_headers',
			$headers,
			$form,
			[
				'id'      => $submission_id,
				'payload' => $payload,
			]
		);

		wp_mail( $to, $subject, $body, $headers );
	}

	/**
	 * "Reply-To: Name <address>" from the submission's email field (id
	 * "email", as the privacy tools use) and its name (id "name", else
	 * "first_name" and "last_name"); "" when there is no valid address.
	 *
	 * Header-safe: the address must pass is_email(), whose allowed
	 * characters exclude CR, LF, spaces, commas, quotes and < >. The name
	 * loses control characters (CR, LF, tab: no header injection) and the
	 * characters wp_mail() splits or parses on (, ; < > "), and is capped at
	 * 100 characters. PHPMailer encodes a non-ASCII name.
	 *
	 * @param array<string, mixed> $payload Sanitized POST fields.
	 */
	public static function reply_to( array $payload ): string {
		$email = is_scalar( $payload['email'] ?? null ) ? trim( (string) $payload['email'] ) : '';
		if ( '' === $email || ! is_email( $email ) ) {
			return '';
		}

		$name = is_scalar( $payload['name'] ?? null ) ? (string) $payload['name'] : '';
		if ( '' === trim( $name ) ) {
			$first = is_scalar( $payload['first_name'] ?? null ) ? (string) $payload['first_name'] : '';
			$last  = is_scalar( $payload['last_name'] ?? null ) ? (string) $payload['last_name'] : '';
			$name  = $first . ' ' . $last;
		}
		$name = (string) preg_replace( '/[\x00-\x1F\x7F,;<>"]+/u', ' ', $name );
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
		$name = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 100 ) : substr( $name, 0, 100 );
		$name = trim( $name );

		return '' !== $name ? 'Reply-To: ' . $name . ' <' . $email . '>' : 'Reply-To: ' . $email;
	}
}
