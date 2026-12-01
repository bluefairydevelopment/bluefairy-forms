<?php
/**
 * Settings::get_ip_hmac_key(): generated on first need, not only at
 * activation (WPMAP-471). A new multisite sub-site's wp_initialize_site
 * hook only creates tables, so without this, every caller on that site got
 * '' back — and unkeyed IP/UA hashing — until an admin happened to visit
 * wp-admin and trigger Installer::activate().
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\Settings;
use PHPUnit\Framework\TestCase;

final class IpHmacKeyTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['bffrm_test_options']       = [];
        $GLOBALS['bffrm_test_added_options'] = [];
    }

    public function test_an_already_stored_key_is_returned_unchanged(): void
    {
        $GLOBALS['bffrm_test_options']['bffrm_ip_hmac_key'] = str_repeat('a', 64);

        $this->assertSame(str_repeat('a', 64), (new Settings())->get_ip_hmac_key());
        $this->assertSame([], $GLOBALS['bffrm_test_added_options'], 'control: nothing generated when a key already exists');
    }

    public function test_a_missing_key_is_generated_stored_non_autoloaded_and_returned(): void
    {
        $this->assertArrayNotHasKey('bffrm_ip_hmac_key', $GLOBALS['bffrm_test_options'], 'control: nothing stored yet');

        $key = (new Settings())->get_ip_hmac_key();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key, '32 random bytes as hex');
        $this->assertSame($key, $GLOBALS['bffrm_test_options']['bffrm_ip_hmac_key'], 'persisted');
        $this->assertSame([['bffrm_ip_hmac_key', $key, false]], $GLOBALS['bffrm_test_added_options'], 'added, not autoloaded');
    }

    /**
     * An option row that exists but holds '' (a value this code must treat
     * as "missing") makes add_option() refuse to write — the stub's
     * add_option(), like core's, refuses whenever the row exists at all,
     * value aside. This is exactly the shape a lost race leaves behind:
     * another process's add_option() landed first (even with some value),
     * so THIS call's own add_option() must fail the same way, and the
     * fallback path — read back what is actually stored, or fall back to
     * this call's own generated value only if even that read comes back
     * empty — is what must run instead of silently returning ''.
     */
    public function test_a_stored_empty_string_is_treated_as_missing_and_the_refused_write_falls_back_correctly(): void
    {
        $GLOBALS['bffrm_test_options']['bffrm_ip_hmac_key'] = '';

        $key = (new Settings())->get_ip_hmac_key();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
        $this->assertCount(1, $GLOBALS['bffrm_test_added_options'], 'control: add_option() was attempted');
        $this->assertFalse(
            array_key_exists($GLOBALS['bffrm_test_added_options'][0][0], $GLOBALS['bffrm_test_options'])
                && '' !== $GLOBALS['bffrm_test_options'][$GLOBALS['bffrm_test_added_options'][0][0]],
            'control: the write was refused (the stored value is still empty, not overwritten)'
        );
    }
}
