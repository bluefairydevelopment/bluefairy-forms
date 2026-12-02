<?php
/**
 * WPMAP-483: a crafted request can post an array for any field (field[]=x). The
 * handler and the validator must treat it as "nothing posted" instead of casting
 * it to the string "Array" (which raises a PHP warning and would be accepted as
 * a real answer).
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\Settings;
use BlueFairy\Forms\SubmissionHandler;
use BlueFairy\Forms\Validator;
use PHPUnit\Framework\TestCase;

final class NonScalarPostTest extends TestCase {

	private const CONFIG = [
		'fields' => [
			[ 'id' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true ],
			[ 'id' => 'note', 'type' => 'text', 'label' => 'Note', 'required' => false ],
			[ 'id' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ],
		],
	];

	/** @var list<string> PHP warnings and notices raised while a test ran. */
	private array $raised = [];

	protected function setUp(): void {
		$this->raised = [];
		set_error_handler(
			function ( int $no, string $str ): bool {
				$this->raised[] = $str;
				return true;
			}
		);
		$GLOBALS['wpdb']               = new \BFFRM_Coverage_Wpdb();
		$GLOBALS['wpdb']->insert_id    = 77;
		$GLOBALS['bffrm_test_cache']   = [];
		\BlueFairy\Forms\FormConfig::reset();
		$GLOBALS['wpdb']->row          = [
			'id'          => 9,
			'title'       => 'Contact',
			'config_json' => (string) json_encode( self::CONFIG ),
		];
		$GLOBALS['wpdb']->var          = 1;
		$GLOBALS['bffrm_test_options'] = [ 'bffrm_settings' => [ 'notification_email' => 'owner@example.test' ] ];
		$GLOBALS['bffrm_test_filters'] = [];
		$GLOBALS['bffrm_test_actions'] = [];
		$GLOBALS['bffrm_test_did']     = [];
		$GLOBALS['bffrm_test_mail']    = [];
		$GLOBALS['bffrm_test_logged_in'] = true;
	}

	protected function tearDown(): void {
		restore_error_handler();
		$_POST                           = [];
		$GLOBALS['bffrm_test_logged_in'] = false;
		$GLOBALS['bffrm_test_filters']   = [];
		$GLOBALS['bffrm_test_actions']   = [];
		$GLOBALS['bffrm_test_options']   = [];
		unset( $GLOBALS['bffrm_test_referer'] );
	}

	/** @param array<string, mixed> $post Field values. */
	private static function submit( array $post ): string {
		$_POST = $post + [ 'bffrm_form_id' => '9', 'bffrm_nonce' => 'nonce-bffrm_submit_9' ];
		try {
			( new SubmissionHandler( new Settings() ) )->handle();
		} catch ( \BFFRM_Test_Redirect $r ) {
			return $r->getMessage();
		}
		self::fail( 'handle() did not redirect' );
	}

	/** @return array<string, mixed> */
	private static function stored_payload(): array {
		foreach ( $GLOBALS['wpdb']->inserts as $insert ) {
			if ( 'wp_bffrm_submissions' === $insert[0] ) {
				return (array) json_decode( (string) $insert[1]['payload_plaintext'], true );
			}
		}
		self::fail( 'no submission was stored' );
	}

	public function test_an_array_for_an_optional_field_is_dropped_not_stored_as_Array(): void {
		self::submit( [ 'email' => 'dana@example.test', 'name' => 'Dana', 'note' => [ 'x' ] ] );

		$payload = self::stored_payload();
		$this->assertSame( [], $this->raised, 'no PHP warning for a non-scalar value' );
		$this->assertArrayNotHasKey( 'note', $payload, 'treated as not posted' );
		$this->assertNotContains( 'Array', $payload );
		$this->assertSame( 'Dana', $payload['name'], 'control: scalar values are stored as before' );
	}

	public function test_an_array_for_a_required_field_counts_as_missing(): void {
		$redirect = self::submit( [ 'email' => 'dana@example.test', 'name' => [ 'x' ] ] );

		$this->assertSame( [], $this->raised );
		$this->assertStringContainsString( 'bffrm_error=validation', $redirect );
		$this->assertStringContainsString( 'field=name', $redirect );
		$this->assertSame( [], $GLOBALS['wpdb']->inserts ? array_filter( $GLOBALS['wpdb']->inserts, static fn ( $i ) => 'wp_bffrm_submissions' === $i[0] ) : [], 'nothing stored' );
	}

	public function test_an_array_email_is_treated_as_no_email(): void {
		$redirect = self::submit( [ 'email' => [ 'x' ], 'name' => 'Dana' ] );

		$this->assertSame( [], $this->raised );
		$this->assertStringContainsString( 'field=email', $redirect );
	}

	public function test_an_array_nonce_is_rejected_without_a_warning(): void {
		$redirect = self::submit( [ 'bffrm_nonce' => [ 'x' ], 'email' => 'dana@example.test', 'name' => 'Dana' ] );

		$this->assertSame( [], $this->raised );
		$this->assertStringContainsString( 'bffrm_error', $redirect );
	}

	public function test_the_validator_treats_an_array_as_empty(): void {
		$config = [ 'fields' => [ [ 'id' => 'q', 'type' => 'text', 'required' => true ] ] ];

		$result = ( new Validator() )->validate( [ 'q' => [ 'x' ] ], $config );

		$this->assertSame( [], $this->raised );
		$this->assertFalse( $result['valid'], 'a required field posted as an array is missing' );
		$this->assertSame( 'q', $result['error_field'] );
	}

	public function test_the_validator_never_hands_the_string_Array_to_the_add_on_filter(): void {
		$seen = null;
		$GLOBALS['bffrm_test_filters']['bffrm_validate_field'][] = static function ( bool $valid, array $field, string $value ) use ( &$seen ): bool {
			$seen = $value;
			return $valid;
		};
		$config = [ 'fields' => [ [ 'id' => 'q', 'type' => 'text', 'required' => false ] ] ];

		$result = ( new Validator() )->validate( [ 'q' => [ 'x' ] ], $config );

		$this->assertSame( [], $this->raised );
		$this->assertTrue( $result['valid'] );
		$this->assertNull( $seen, 'an empty optional field is skipped, so the filter is not called with "Array"' );
	}

	public function test_a_scalar_value_is_unchanged(): void {
		$config = [ 'fields' => [ [ 'id' => 'q', 'type' => 'text', 'required' => true ] ] ];

		$this->assertTrue( ( new Validator() )->validate( [ 'q' => 'hello' ], $config )['valid'] );
		$this->assertSame( [], $this->raised );
	}
}
