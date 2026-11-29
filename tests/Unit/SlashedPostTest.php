<?php
/**
 * WordPress adds slashes to $_POST before any plugin runs (wp_magic_quotes()),
 * so a visitor's answer "Don't know" reaches the validator as "Don\'t know".
 * The validator must compare the answer itself, unslashed, with the form's
 * options and rules, as the stored submission does.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\Validator;
use PHPUnit\Framework\TestCase;

final class SlashedPostTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['bffrm_test_filters'] = [];
	}

	/** @return array{valid: bool, error_field: string} */
	private static function validate( string $posted, array $field ): array {
		return ( new Validator() )->validate( [ 'q' => addslashes( $posted ) ], [ 'fields' => [ $field + [ 'id' => 'q' ] ] ] );
	}

	public function test_a_select_or_radio_option_with_an_apostrophe_is_accepted(): void {
		foreach ( [ 'select', 'radio' ] as $type ) {
			$field = [ 'type' => $type, 'options' => [ "Don't know", 'Yes' ] ];
			$this->assertTrue( self::validate( "Don't know", $field )['valid'], "$type: the option as posted by WordPress" );
			$this->assertTrue( self::validate( 'Yes', $field )['valid'], "$type: control without a quote" );
			$this->assertFalse( self::validate( 'Maybe', $field )['valid'], "$type: control, not an option" );
		}
	}

	public function test_a_backslash_or_quote_does_not_count_twice_against_the_maximum_length(): void {
		$field = [ 'type' => 'text', 'maxlength' => 6 ];

		$this->assertTrue( self::validate( 'O\'Neil', $field )['valid'], '6 characters, 7 once slashed' );
		$this->assertFalse( self::validate( 'O\'Neill', $field )['valid'], 'control: 7 characters' );
	}

	public function test_the_add_on_filter_gets_the_unslashed_value(): void {
		$seen = null;
		$GLOBALS['bffrm_test_filters']['bffrm_validate_field'][] = static function ( bool $valid, array $field, string $value ) use ( &$seen ): bool {
			$seen = $value;
			return $valid;
		};

		self::validate( 'Say "hi"', [ 'type' => 'text' ] );

		$this->assertSame( 'Say "hi"', $seen );
	}
}
