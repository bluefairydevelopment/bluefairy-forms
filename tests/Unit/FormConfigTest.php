<?php
declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\FormConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * WPMAP-464: decode() answers the same array for the same form id without
 * decoding config_json again, so several classes reading one form's config
 * across one request pay for the json_decode() only once.
 */
#[CoversClass(FormConfig::class)]
final class FormConfigTest extends TestCase
{
    protected function setUp(): void
    {
        FormConfig::reset();
    }

    public function test_decodes_a_valid_config(): void
    {
        $form = [ 'id' => 1, 'config_json' => (string) json_encode( [ 'fields' => [ [ 'id' => 'name' ] ] ] ) ];

        $this->assertSame( [ 'fields' => [ [ 'id' => 'name' ] ] ], FormConfig::decode( $form ) );
    }

    public function test_null_for_missing_or_malformed_config_json(): void
    {
        $this->assertNull( FormConfig::decode( [ 'id' => 1 ] ) );
        $this->assertNull( FormConfig::decode( [ 'id' => 1, 'config_json' => 'not json' ] ) );
        $this->assertNull( FormConfig::decode( [ 'id' => 1, 'config_json' => '"a json string, not an object"' ] ) );
    }

    public function test_a_second_call_for_the_same_form_id_does_not_decode_again(): void
    {
        $form = [ 'id' => 5, 'config_json' => (string) json_encode( [ 'fields' => [] ] ) ];
        FormConfig::decode( $form );

        // The same id, a config_json that would decode to something else:
        // the cached answer from the first call is still what comes back.
        $changed = [ 'id' => 5, 'config_json' => (string) json_encode( [ 'fields' => [ [ 'id' => 'x' ] ] ] ) ];

        $this->assertSame( [ 'fields' => [] ], FormConfig::decode( $changed ), 'still the first call\'s answer for this form id' );
    }

    public function test_different_form_ids_are_cached_separately(): void
    {
        $a = FormConfig::decode( [ 'id' => 1, 'config_json' => (string) json_encode( [ 'fields' => [ [ 'id' => 'a' ] ] ] ) ] );
        $b = FormConfig::decode( [ 'id' => 2, 'config_json' => (string) json_encode( [ 'fields' => [ [ 'id' => 'b' ] ] ] ) ] );

        $this->assertSame( [ 'fields' => [ [ 'id' => 'a' ] ] ], $a );
        $this->assertSame( [ 'fields' => [ [ 'id' => 'b' ] ] ], $b );
    }
}
