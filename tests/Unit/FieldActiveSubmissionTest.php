<?php
/**
 * bffrm_field_active in SubmissionHandler::handle(): a field switched off for
 * the submission is not required, and nothing posted for it reaches the
 * database, the payload filters, the add-on action or the notification.
 * Without a callback on the filter every field takes part, as before 1.2.0.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\Mailer;
use BlueFairy\Forms\Settings;
use BlueFairy\Forms\SubmissionHandler;
use PHPUnit\Framework\TestCase;

final class FieldActiveSubmissionTest extends TestCase {

	/** The form every test posts to. */
	private const CONFIG = [
		'fields' => [
			[ 'id' => 'reason', 'type' => 'select', 'label' => 'Reason', 'options' => [ 'sales', 'support' ], 'required' => true ],
			[ 'id' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true ],
			[ 'id' => 'budget', 'type' => 'text', 'label' => 'Budget', 'required' => true ],
		],
	];

	protected function setUp(): void {
		$GLOBALS['wpdb']                 = new \BFFRM_Coverage_Wpdb();
		$GLOBALS['wpdb']->insert_id      = 77;
		$GLOBALS['bffrm_test_cache']     = []; // WPMAP-453: FormRepository::find() is now cached across requests.
		\BlueFairy\Forms\FormConfig::reset(); // WPMAP-464: config_json is decoded once per form id per request.
		// The form for any form lookup; the stored submission (as the handler
		// inserted it) for a submissions lookup, which is what the cron-run
		// notification reads (WPMAP-496).
		$GLOBALS['bffrm_test_form_row']  = [
			'id'          => 9,
			'title'       => 'Contact',
			'config_json' => (string) json_encode( self::CONFIG ),
		];
		$GLOBALS['wpdb']->row            = static function ( string $query ): ?array {
			if ( str_contains( $query, '_bffrm_submissions' ) ) {
				foreach ( $GLOBALS['wpdb']->inserts as $insert ) {
					if ( 'wp_bffrm_submissions' === $insert[0] ) {
						return [ 'id' => 77 ] + $insert[1];
					}
				}
				return null;
			}
			return $GLOBALS['bffrm_test_form_row'];
		};
		$GLOBALS['wpdb']->var            = 1; // first hit in the rate-limit window
		$GLOBALS['bffrm_test_options']   = [ 'bffrm_settings' => [ 'notification_email' => 'owner@example.test' ] ];
		$GLOBALS['bffrm_test_filters']   = [];
		$GLOBALS['bffrm_test_actions']   = [];
		$GLOBALS['bffrm_test_did']       = [];
		$GLOBALS['bffrm_test_mail']      = [];
		$GLOBALS['bffrm_test_single_scheduled'] = [];
		$GLOBALS['bffrm_test_logged_in'] = true; // past the spam fallback, which has its own tests
	}

	protected function tearDown(): void {
		$_POST                           = [];
		$GLOBALS['bffrm_test_logged_in'] = false;
		$GLOBALS['bffrm_test_filters']   = [];
		$GLOBALS['bffrm_test_actions']   = [];
		$GLOBALS['bffrm_test_options']   = [];
		unset( $GLOBALS['bffrm_test_referer'] );
	}

	/**
	 * Post the form; return where the visitor was sent.
	 *
	 * @param array<string, string> $post Field values.
	 */
	private static function submit( array $post ): string {
		$_POST = $post + [ 'bffrm_form_id' => '9', 'bffrm_nonce' => 'nonce-bffrm_submit_9' ];
		try {
			( new SubmissionHandler( new Settings() ) )->handle();
		} catch ( \BFFRM_Test_Redirect $r ) {
			return $r->getMessage();
		}
		self::fail( 'handle() did not redirect' );
	}

	/**
	 * WPMAP-496: the notification is booked on WP-Cron, not sent by the
	 * submission request. Assert exactly that, then run the booked event the
	 * way cron would (do_action on its hook with its args) so the mail it
	 * produces can be asserted.
	 */
	private static function run_scheduled_notification(): void {
		self::assertSame( [], $GLOBALS['bffrm_test_mail'], 'nothing was mailed inside the submission request' );
		self::assertCount( 1, $GLOBALS['bffrm_test_single_scheduled'], 'one event was booked' );
		[ , $hook, $args ] = $GLOBALS['bffrm_test_single_scheduled'][0];
		self::assertSame( Mailer::NOTIFY_HOOK, $hook );
		self::assertSame( [ 9, 77 ], $args, 'only the form and submission IDs' );

		$mailer = new Mailer( new Settings() );
		$GLOBALS['bffrm_test_actions'][ $hook ][] = [ $mailer, 'notify_admin_scheduled' ];
		do_action( $hook, ...$args );
	}

	/** Switch off the named fields through bffrm_field_active. */
	private static function deactivate( string ...$ids ): void {
		$GLOBALS['bffrm_test_filters']['bffrm_field_active'][] = static fn ( bool $active, array $field ): bool => $active && ! in_array( $field['id'] ?? '', $ids, true );
	}

	/** @return array<string, mixed> The row handed to $wpdb->insert() for the submission. */
	private static function stored_row(): array {
		foreach ( $GLOBALS['wpdb']->inserts as $insert ) {
			if ( 'wp_bffrm_submissions' === $insert[0] ) {
				return $insert[1];
			}
		}
		self::fail( 'no submission was stored' );
	}

	public function test_without_an_add_on_every_field_is_required_and_stored(): void {
		$this->assertStringContainsString( 'bffrm_error=validation', self::submit( [ 'reason' => 'sales', 'email' => 'dana@example.test' ] ) );
		$this->assertStringContainsString( 'field=budget', end( $GLOBALS['bffrm_test_redirects'] ) );

		$url = self::submit( [ 'reason' => 'sales', 'email' => 'dana@example.test', 'budget' => '5000' ] );

		$this->assertSame( 'https://example.test/contact/?bffrm_success=1', $url );
		$row = self::stored_row();
		$this->assertSame( '{"reason":"sales","email":"dana@example.test","budget":"5000"}', $row['payload_plaintext'] );
		$this->assertSame( 'dana@example.test', $row['email'] );
	}

	public function test_an_inactive_required_field_does_not_block_and_its_value_is_discarded_everywhere(): void {
		self::deactivate( 'budget' );
		$seen = [];
		$GLOBALS['bffrm_test_filters']['bffrm_submission_payload'][] = static function ( array $payload ) use ( &$seen ): array {
			$seen['filter'] = $payload;
			return $payload;
		};
		$GLOBALS['bffrm_test_actions']['bffrm_submission_created'][] = static function ( int $form_id, int $id, array $form, array $payload ) use ( &$seen ): void {
			$seen['action'] = [ $form_id, $id, $payload ];
		};

		// A tampered post: the hidden field arrives with a value anyway.
		$url = self::submit( [ 'reason' => 'support', 'email' => 'dana@example.test', 'budget' => 'tampered' ] );

		$this->assertSame( 'https://example.test/contact/?bffrm_success=1', $url );
		$expected = [ 'reason' => 'support', 'email' => 'dana@example.test' ];
		$this->assertSame( '{"reason":"support","email":"dana@example.test"}', self::stored_row()['payload_plaintext'], 'database' );
		$this->assertSame( $expected, $seen['filter'], 'bffrm_submission_payload' );
		$this->assertSame( [ 9, 77, $expected ], $seen['action'], 'bffrm_submission_created (webhook, encryption, confirmation)' );
		self::run_scheduled_notification();
		$this->assertCount( 1, $GLOBALS['bffrm_test_mail'] );
		$this->assertSame( 'owner@example.test', $GLOBALS['bffrm_test_mail'][0]['to'] );
		$this->assertStringNotContainsString( 'tampered', $GLOBALS['bffrm_test_mail'][0]['body'], 'notification' );
		$this->assertStringNotContainsString( 'budget', $GLOBALS['bffrm_test_mail'][0]['body'] );
		$this->assertStringContainsString( "reason: support\n", $GLOBALS['bffrm_test_mail'][0]['body'], 'control: an active field is mailed' );
	}

	public function test_an_inactive_email_field_is_not_the_submissions_address(): void {
		$GLOBALS['bffrm_test_options']['bffrm_ip_hmac_key'] = 'k';
		self::deactivate( 'email' );

		self::submit( [ 'reason' => 'sales', 'email' => 'hidden@example.test', 'budget' => '10' ] );

		$row = self::stored_row();
		$this->assertNull( $row['email'] );
		$this->assertNull( $row['email_hash'] );
		$this->assertSame( '{"reason":"sales","budget":"10"}', $row['payload_plaintext'] );
		self::run_scheduled_notification();
		$this->assertCount( 1, $GLOBALS['bffrm_test_mail'], 'control: the notification did go out' );
		$this->assertStringNotContainsString( 'hidden@example.test', implode( '', array_column( $GLOBALS['bffrm_test_mail'], 'body' ) ) );
	}

	public function test_control_an_active_email_field_keeps_the_address_and_its_hash(): void {
		$GLOBALS['bffrm_test_options']['bffrm_ip_hmac_key'] = 'k';
		self::deactivate( 'budget' );

		self::submit( [ 'reason' => 'sales', 'email' => 'Dana@Example.test' ] );

		$row = self::stored_row();
		$this->assertSame( 'Dana@Example.test', $row['email'] );
		$this->assertSame( hash_hmac( 'sha256', 'dana@example.test', 'k' ), $row['email_hash'] );
	}

	public function test_the_filter_sees_the_field_the_post_and_the_config(): void {
		$calls = [];
		$GLOBALS['bffrm_test_filters']['bffrm_field_active'][] = static function ( bool $active, array $field, array $post, array $config ) use ( &$calls ): bool {
			$calls[] = [ $active, $field['id'], $post['reason'] ?? null, count( $config['fields'] ) ];
			return $active;
		};

		self::submit( [ 'reason' => 'sales', 'email' => 'dana@example.test', 'budget' => '1' ] );

		// Once per field in validation, once per field when the payload is collected.
		$this->assertSame(
			[
				[ true, 'reason', 'sales', 3 ],
				[ true, 'email', 'sales', 3 ],
				[ true, 'budget', 'sales', 3 ],
				[ true, 'reason', 'sales', 3 ],
				[ true, 'email', 'sales', 3 ],
				[ true, 'budget', 'sales', 3 ],
			],
			$calls
		);
	}

	public function test_only_an_explicit_false_switches_a_field_off(): void {
		$GLOBALS['bffrm_test_filters']['bffrm_field_active'][] = static fn (): mixed => 0;

		$this->assertStringContainsString( 'field=reason', self::submit( [] ), 'a 0 from a callback leaves the field required' );
	}

	public function test_a_redirect_url_in_the_config_is_where_a_success_goes(): void {
		$GLOBALS['bffrm_test_form_row']['config_json'] = (string) json_encode( self::CONFIG + [ 'redirect_url' => 'https://example.test/thanks/' ] );

		$this->assertSame( 'https://example.test/thanks/', self::submit( [ 'reason' => 'sales', 'email' => 'dana@example.test', 'budget' => '1' ] ) );
	}

	public function test_without_a_referer_the_visitor_goes_back_to_the_home_page(): void {
		$GLOBALS['bffrm_test_referer'] = false;

		$this->assertSame( 'https://example.test/?bffrm_success=1', self::submit( [ 'reason' => 'sales', 'email' => 'dana@example.test', 'budget' => '1' ] ) );
	}

	public function test_a_field_without_an_id_is_skipped_and_consent_is_recorded(): void {
		$GLOBALS['bffrm_test_form_row']['config_json'] = (string) json_encode(
			[
				'consent_text' => '<b>I agree</b> to be contacted.',
				'fields'       => [ [ 'type' => 'text', 'label' => 'No id' ], [ 'id' => 'name', 'type' => 'text' ] ],
			]
		);

		self::submit( [ 'name' => 'Dana', 'bffrm_consent' => '1' ] );

		$row = self::stored_row();
		$this->assertSame( '{"name":"Dana"}', $row['payload_plaintext'] );
		$this->assertSame( 'I agree to be contacted.', $row['consent_text_snapshot'] );
		$this->assertSame( '2026-10-03 12:00:00', $row['consent_given_at'] );
	}

	/** The refusals before validation, each with its code. */
	public function test_each_refusal_before_validation_redirects_with_its_code(): void {
		$this->assertStringContainsString( 'bffrm_error=nonce_fail', self::submit( [ 'bffrm_form_id' => '0' ] ) );

		$GLOBALS['wpdb']->row = null;
		$GLOBALS['bffrm_test_cache'] = []; // WPMAP-453: each submit() below simulates a distinct request.
		$this->assertStringContainsString( 'bffrm_error=nonce_fail', self::submit( [] ), 'unknown form' );
		$GLOBALS['wpdb']->row = [ 'id' => 9, 'config_json' => 'not json' ];
		$GLOBALS['bffrm_test_cache'] = [];

		$this->assertStringContainsString( 'bffrm_error=nonce_fail', self::submit( [ 'bffrm_nonce' => 'wrong' ] ), 'bad nonce' );
		$this->assertStringContainsString( 'bffrm_error=nonce_fail', self::submit( [] ), 'unreadable config' );

		$GLOBALS['wpdb']->row = [ 'id' => 9, 'config_json' => (string) json_encode( self::CONFIG ) ];
		$GLOBALS['bffrm_test_cache'] = [];
		$GLOBALS['wpdb']->var = 99;
		$this->assertStringContainsString( 'bffrm_error=rate_limit', self::submit( [] ) );
	}

	public function test_the_refusal_and_the_success_end_the_request(): void {
		$setup = '$GLOBALS["wpdb"] = new BFFRM_Coverage_Wpdb(); $GLOBALS["wpdb"]->insert_id = 5; $GLOBALS["wpdb"]->var = 1;'
			. ' $GLOBALS["bffrm_test_logged_in"] = true;'
			. ' $GLOBALS["wpdb"]->row = ["id" => 9, "config_json" => ' . var_export( (string) json_encode( [ 'fields' => [ [ 'id' => 'name', 'type' => 'text' ] ] ] ), true ) . '];';

		[ $status, $out, $json ] = bffrm_probe( $setup . ' $_POST = []; (new BlueFairy\Forms\SubmissionHandler(new BlueFairy\Forms\Settings()))->handle();' );
		$this->assertSame( 0, $status, $out );
		$this->assertStringNotContainsString( 'NOT-EXITED', $out, 'reject() exits after the redirect' );
		bffrm_probe_keep( $json );

		[ $status, $out, $json ] = bffrm_probe( $setup . ' $_POST = ["bffrm_form_id" => "9", "bffrm_nonce" => "nonce-bffrm_submit_9", "name" => "Dana"]; (new BlueFairy\Forms\SubmissionHandler(new BlueFairy\Forms\Settings()))->handle();' );
		$this->assertSame( 0, $status, $out );
		$this->assertStringNotContainsString( 'NOT-EXITED', $out, 'a stored submission exits after the redirect' );
		bffrm_probe_keep( $json );
	}
}
