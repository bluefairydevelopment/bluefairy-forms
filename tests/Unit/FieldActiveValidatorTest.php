<?php
/**
 * Validator and bffrm_field_active: an inactive field is skipped before the
 * required check (so it cannot block the submission) and before any add-on
 * validation (so Forms Pro never keeps a file uploaded to it). File fields'
 * own checks are covered here too.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\Validator;
use PHPUnit\Framework\TestCase;

final class FieldActiveValidatorTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['bffrm_test_filters'] = [];
		$_FILES                        = [];
	}

	protected function tearDown(): void {
		$GLOBALS['bffrm_test_filters'] = [];
		$_FILES                        = [];
	}

	/** @return array{valid: bool, error_field: string} */
	private static function validate( array $post, array $fields ): array {
		return ( new Validator() )->validate( $post, [ 'fields' => $fields ] );
	}

	private static function deactivate( string $id ): void {
		$GLOBALS['bffrm_test_filters']['bffrm_field_active'][] = static fn ( bool $active, array $field ): bool => $active && $id !== ( $field['id'] ?? '' );
	}

	public function test_field_active_is_true_without_a_callback(): void {
		$this->assertTrue( Validator::field_active( [ 'id' => 'a' ], [], [] ) );
	}

	public function test_field_active_passes_the_field_the_post_and_the_config_to_the_filter(): void {
		$seen = null;
		$GLOBALS['bffrm_test_filters']['bffrm_field_active'][] = static function ( bool $active, array $field, array $post, array $config ) use ( &$seen ): bool {
			$seen = [ $active, $field, $post, $config ];
			return false;
		};

		$this->assertFalse( Validator::field_active( [ 'id' => 'a' ], [ 'a' => '1' ], [ 'fields' => [] ] ) );
		$this->assertSame( [ true, [ 'id' => 'a' ], [ 'a' => '1' ], [ 'fields' => [] ] ], $seen );
	}

	public function test_only_false_is_inactive(): void {
		foreach ( [ 0, '', null, 'no', [] ] as $answer ) {
			$GLOBALS['bffrm_test_filters'] = [ 'bffrm_field_active' => [ static fn (): mixed => $answer ] ];
			$this->assertTrue( Validator::field_active( [ 'id' => 'a' ], [], [] ), var_export( $answer, true ) . ' keeps the field' );
		}
	}

	public function test_an_inactive_required_field_does_not_block(): void {
		$fields = [
			[ 'id' => 'name', 'type' => 'text', 'required' => true ],
			[ 'id' => 'budget', 'type' => 'number', 'required' => true ],
		];

		$this->assertSame( [ 'valid' => false, 'error_field' => 'budget' ], self::validate( [ 'name' => 'Dana' ], $fields ), 'control: active, it blocks' );

		self::deactivate( 'budget' );
		$this->assertSame( [ 'valid' => true, 'error_field' => '' ], self::validate( [ 'name' => 'Dana' ], $fields ) );
	}

	public function test_an_inactive_field_is_not_checked_at_all(): void {
		self::deactivate( 'email' );
		$checked = [];
		$GLOBALS['bffrm_test_filters']['bffrm_validate_field'][] = static function ( bool $valid, array $field ) use ( &$checked ): bool {
			$checked[] = $field['id'];
			return $valid;
		};

		$result = self::validate(
			[ 'name' => 'Dana', 'email' => 'not-an-address' ],
			[
				[ 'id' => 'name', 'type' => 'text' ],
				[ 'id' => 'email', 'type' => 'email', 'required' => true ],
			]
		);

		$this->assertTrue( $result['valid'], 'an invalid value in an inactive field is not an error' );
		$this->assertSame( [ 'name' ], $checked, 'the add-on validation filter never sees the inactive field' );
	}

	public function test_an_inactive_file_field_is_never_handed_to_the_add_on(): void {
		$_FILES['cv'] = [ 'name' => 'cv.pdf', 'error' => UPLOAD_ERR_OK, 'size' => 10, 'tmp_name' => '/tmp/x' ];
		$handed       = 0;
		$GLOBALS['bffrm_test_filters']['bffrm_validate_field'][] = static function ( bool $valid ) use ( &$handed ): bool {
			++$handed;
			return $valid;
		};
		$fields = [ [ 'id' => 'cv', 'type' => 'file', 'required' => true ] ];

		$this->assertTrue( self::validate( [], $fields )['valid'] );
		$this->assertSame( 1, $handed, 'control: an active file field goes to the add-on (Forms Pro keeps the file there)' );

		self::deactivate( 'cv' );
		$this->assertTrue( self::validate( [], $fields )['valid'] );
		$this->assertSame( 1, $handed, 'inactive: not handed over, so no file is kept' );
	}

	public function test_a_required_file_field_without_a_file_is_invalid(): void {
		$fields = [ [ 'id' => 'cv', 'type' => 'file', 'required' => true ] ];

		$this->assertSame( [ 'valid' => false, 'error_field' => 'cv' ], self::validate( [], $fields ) );

		$_FILES['cv'] = [ 'error' => UPLOAD_ERR_NO_FILE ];
		$this->assertSame( [ 'valid' => false, 'error_field' => 'cv' ], self::validate( [], $fields ), 'UPLOAD_ERR_NO_FILE is no file' );
	}

	public function test_an_optional_file_field_without_a_file_is_valid_and_not_handed_over(): void {
		$GLOBALS['bffrm_test_filters']['bffrm_validate_field'][] = static fn (): bool => false;

		$this->assertSame( [ 'valid' => true, 'error_field' => '' ], self::validate( [], [ [ 'id' => 'cv', 'type' => 'file' ] ] ) );
	}

	public function test_a_file_the_add_on_refuses_is_invalid(): void {
		$_FILES['cv'] = [ 'error' => UPLOAD_ERR_OK ];
		$GLOBALS['bffrm_test_filters']['bffrm_validate_field'][] = static fn ( bool $valid, array $field, string $value ): bool|string => '' === $value && 'cv' === $field['id'] ? 'too big' : $valid;

		$this->assertSame( [ 'valid' => false, 'error_field' => 'cv' ], self::validate( [], [ [ 'id' => 'cv', 'type' => 'file' ] ] ) );
	}

	public function test_an_add_on_can_refuse_a_value(): void {
		$GLOBALS['bffrm_test_filters']['bffrm_validate_field'][] = static fn ( bool $valid, array $field, string $value ): bool|string => 'blocked' === $value ? 'no' : $valid;
		$fields = [ [ 'id' => 'name', 'type' => 'text' ] ];

		$this->assertSame( [ 'valid' => false, 'error_field' => 'name' ], self::validate( [ 'name' => 'blocked' ], $fields ) );
		$this->assertTrue( self::validate( [ 'name' => 'fine' ], $fields )['valid'] );
	}

	public function test_an_invalid_pattern_leaves_the_field_unvalidated_and_a_valid_one_is_applied(): void {
		$this->assertTrue( self::validate( [ 'code' => 'anything' ], [ [ 'id' => 'code', 'type' => 'text', 'pattern' => '([a-z' ] ] )['valid'] );
		$this->assertFalse( self::validate( [ 'code' => 'ABC' ], [ [ 'id' => 'code', 'type' => 'text', 'pattern' => '^[a-z]+$' ] ] )['valid'] );
		$this->assertTrue( self::validate( [ 'code' => 'abc' ], [ [ 'id' => 'code', 'type' => 'text', 'pattern' => '^[a-z]+$' ] ] )['valid'] );
	}
}
