<?php
/**
 * WPMAP-496: Mailer::notify_admin_scheduled(), the WP-Cron callback that sends
 * the admin notification the submission request only books. It rebuilds the
 * form and the payload from the database, the payload through
 * PayloadValue::for_display() so a Forms Pro encrypted row still mails.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\Mailer;
use BlueFairy\Forms\Settings;
use PHPUnit\Framework\TestCase;

final class MailerScheduledTest extends TestCase {

	private const FORM = [ 'id' => 9, 'title' => 'Contact', 'config_json' => '{}' ];

	protected function setUp(): void {
		$GLOBALS['wpdb']               = new \BFFRM_Coverage_Wpdb();
		$GLOBALS['bffrm_test_cache']   = [];
		$GLOBALS['bffrm_test_options'] = [ 'bffrm_settings' => [ 'notification_email' => 'owner@example.test' ] ];
		$GLOBALS['bffrm_test_filters'] = [];
		$GLOBALS['bffrm_test_mail']    = [];
		unset( $GLOBALS['bffrmp_current_payload'] );
	}

	protected function tearDown(): void {
		$GLOBALS['bffrm_test_filters'] = [];
		$GLOBALS['bffrm_test_options'] = [];
		unset( $GLOBALS['bffrmp_current_payload'] );
	}

	/**
	 * Answer the form lookup with $form and the submission lookup with $submission.
	 *
	 * @param array<string, mixed>|null $form       Form row.
	 * @param array<string, mixed>|null $submission Submission row.
	 */
	private static function database( ?array $form, ?array $submission ): void {
		$GLOBALS['wpdb']->row = static fn ( string $query ): ?array => str_contains( $query, '_bffrm_submissions' ) ? $submission : $form;
	}

	private static function send( int $form_id = 9, int $submission_id = 17 ): void {
		( new Mailer( new Settings() ) )->notify_admin_scheduled( $form_id, $submission_id );
	}

	public function test_it_rebuilds_the_form_and_payload_from_the_database_and_mails_the_notification(): void {
		self::database( self::FORM, [ 'id' => 17, 'form_id' => 9, 'payload_plaintext' => '{"name":"Dana","city":"Leeds"}' ] );

		self::send();

		$this->assertCount( 1, $GLOBALS['bffrm_test_mail'] );
		$mail = $GLOBALS['bffrm_test_mail'][0];
		$this->assertSame( 'owner@example.test', $mail['to'] );
		$this->assertStringContainsString( 'New form submission: Contact', $mail['subject'], 'form title comes from the stored form row' );
		$this->assertStringContainsString( "name: Dana\n", $mail['body'] );
		$this->assertStringContainsString( "city: Leeds\n", $mail['body'] );
		$this->assertStringContainsString( 'submission_id=17', $mail['body'] );
	}

	public function test_the_payload_is_read_through_the_display_filter_so_an_encrypted_row_still_mails(): void {
		self::database( self::FORM, [ 'id' => 17, 'form_id' => 9, 'payload_plaintext' => null, 'payload_encrypted' => 'ciphertext' ] );
		$seen = [];
		$GLOBALS['bffrm_test_filters']['bffrm_submission_display_payload'][] = static function ( array $payload, array $row ) use ( &$seen ): array {
			$seen[] = $row['payload_encrypted'] ?? null;
			return 'ciphertext' === ( $row['payload_encrypted'] ?? '' ) ? [ 'name' => 'Decrypted Dana' ] : $payload;
		};

		self::send();

		$this->assertSame( [ 'ciphertext' ], $seen, 'PayloadValue::for_display() ran, with the stored row' );
		$this->assertCount( 1, $GLOBALS['bffrm_test_mail'] );
		$this->assertStringContainsString( "name: Decrypted Dana\n", $GLOBALS['bffrm_test_mail'][0]['body'] );
		$this->assertStringNotContainsString( 'ciphertext', $GLOBALS['bffrm_test_mail'][0]['body'] );
	}

	public function test_a_form_deleted_before_the_event_runs_sends_nothing(): void {
		self::database( null, [ 'id' => 17, 'form_id' => 9, 'payload_plaintext' => '{"name":"Dana"}' ] );

		self::send();

		$this->assertSame( [], $GLOBALS['bffrm_test_mail'] );
	}

	public function test_a_submission_erased_before_the_event_runs_sends_nothing(): void {
		self::database( self::FORM, null );

		self::send();

		$this->assertSame( [], $GLOBALS['bffrm_test_mail'] );
	}

	/** WPMAP-482: the scheduled send passes the payload as the filter's fourth argument, not a global. */
	public function test_the_recipients_filter_receives_the_payload_as_its_fourth_argument(): void {
		self::database( self::FORM, [ 'id' => 17, 'form_id' => 9, 'payload_plaintext' => '{"name":"Dana"}' ] );
		$seen = null;
		$GLOBALS['bffrm_test_filters']['bffrm_notification_recipients'][] = static function ( array $to, int $id, array $form, array $payload = [] ) use ( &$seen ): array {
			$seen = $payload;
			return $to;
		};

		self::send();

		$this->assertSame( [ 'name' => 'Dana' ], $seen );
		$this->assertArrayNotHasKey( 'bffrmp_current_payload', $GLOBALS );
	}
}
