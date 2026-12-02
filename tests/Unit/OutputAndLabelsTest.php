<?php
/**
 * What the visitor and the administrator are shown: the built-in spam
 * fields' HTML, every refusal reason's label, the erasure report, and the
 * paths that send or show nothing (no recipient, no HMAC key, a token that
 * does not decode) (WPMAP-441).
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\GdprHandler;
use BlueFairy\Forms\Mailer;
use BlueFairy\Forms\RejectionLog;
use BlueFairy\Forms\Settings;
use BlueFairy\Forms\SpamChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class OutputAndLabelsTest extends TestCase
{
    private const KEY = 'test-hmac-key-0123456789abcdef';

    /** SpamChecker::FIELD_POOL, in order. */
    private const POOL = ['website2', 'address_confirm', 'phone_verify', 'url_field', 'email_confirm2', 'contact_url', 'homepage_field', 'site_address'];

    protected function setUp(): void
    {
        $GLOBALS['wpdb']                 = new \BFFRM_Coverage_Wpdb();
        $GLOBALS['bffrm_test_options']   = ['bffrm_ip_hmac_key' => self::KEY];
        $GLOBALS['bffrm_test_filters']   = [];
        $GLOBALS['bffrm_test_actions']   = [];
        $GLOBALS['bffrm_test_did']       = [];
        $GLOBALS['bffrm_test_mail']      = [];
        $GLOBALS['bffrm_test_logged_in'] = false;
    }

    protected function tearDown(): void
    {
        $GLOBALS['bffrm_test_filters'] = [];
        $GLOBALS['bffrm_test_actions'] = [];
    }

    // ------------------------------------------------------------------ //
    // SpamChecker: the built-in fields
    // ------------------------------------------------------------------ //

    public function test_the_built_in_fields_are_the_honeypot_then_the_time_token(): void
    {
        $name = self::POOL[hexdec(substr(hash_hmac('sha256', 'bffrm_7', self::KEY), 0, 8)) % count(self::POOL)];

        ob_start();
        (new SpamChecker(new Settings()))->render_fields('bffrm_7');
        $html = (string) ob_get_clean();

        $honeypot = '<div class="bfas-hp-wrap" aria-hidden="true">'
            . '<label for="bfas_' . $name . '">Leave this field empty</label>'
            . '<input type="text" id="bfas_' . $name . '" name="' . $name . '" value="" class="bfas-hp-field" aria-hidden="true" tabindex="-1" autocomplete="off">'
            . '</div>';
        $this->assertStringStartsWith($honeypot . '<input type="hidden" name="bffrm_tk_bffrm_7" value="', $html);
        $this->assertSame(1, preg_match('/value="([^"]+)">$/', $html, $m));
        [$nonce, $ts, $hmac] = explode('|', (string) base64_decode($m[1], true));
        $this->assertSame(hash_hmac('sha256', $nonce . ':' . $ts . ':bffrm_7', self::KEY), $hmac, 'the rendered token is signed with the site key');
    }

    public function test_with_the_honeypot_switched_off_only_the_time_token_is_rendered(): void
    {
        $GLOBALS['bffrm_test_options']['bffrm_settings'] = ['honeypot_enabled' => false];

        ob_start();
        (new SpamChecker(new Settings()))->render_fields('bffrm_7');
        $html = (string) ob_get_clean();

        $this->assertStringStartsWith('<input type="hidden" name="bffrm_tk_bffrm_7" value="', $html);
        $this->assertStringNotContainsString('bfas-hp-wrap', $html);
    }

    /**
     * WPMAP-471 made Settings::get_ip_hmac_key() generate and persist a key
     * on first need rather than returning '' until activation ran — so a
     * site with no key stored yet still gets a time token, generating its
     * key right there (WPMAP-494: this used to be "no key -> no token",
     * which that fix made impossible).
     */
    public function test_a_site_with_no_hmac_key_stored_yet_still_gets_a_time_token(): void
    {
        $GLOBALS['bffrm_test_options'] = ['bffrm_settings' => ['honeypot_enabled' => false]];
        $checker                       = new SpamChecker(new Settings());

        ob_start();
        $checker->render_fields('bffrm_7');
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('name="bffrm_tk_bffrm_7"', $html);
        $this->assertNotNull($checker->timetrap_token('bffrm_7'));
        $this->assertNotSame('', $GLOBALS['bffrm_test_options']['bffrm_ip_hmac_key'] ?? '', 'the key is now stored, not left empty');
    }

    public function test_a_token_that_is_not_base64_or_not_three_parts_is_tampered(): void
    {
        $checker = new SpamChecker(new Settings());

        $this->assertSame('timetrap_tampered', $checker->reason(['bffrm_tk_bffrm_7' => '***'], 'bffrm_7', '', ''));
        $this->assertSame('timetrap_tampered', $checker->reason(['bffrm_tk_bffrm_7' => base64_encode('only|two')], 'bffrm_7', '', ''));
        $this->assertSame('timetrap_missing', $checker->reason([], 'bffrm_7', '', ''), 'control: the field absent is a different reason');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_with_anti_spam_delegated_no_fresh_fields_are_offered(): void
    {
        define('BFAS_VERSION', '1.1.4');
        $GLOBALS['bffrm_test_actions']['bluefairy_antispam_render_fields'] = [static function (): void {}];
        $GLOBALS['bffrm_test_filters']['bluefairy_antispam_check']         = [static fn (bool $spam): bool => $spam];

        $this->assertSame([], (new SpamChecker(new Settings()))->fresh_fields('bffrm_7'));
    }

    public function test_control_without_anti_spam_fresh_fields_carry_a_token(): void
    {
        $this->assertSame(['bffrm_tk_bffrm_7'], array_keys((new SpamChecker(new Settings()))->fresh_fields('bffrm_7')));
    }

    // ------------------------------------------------------------------ //
    // RejectionLog labels
    // ------------------------------------------------------------------ //

    /** @return array<string, array{0: string, 1: string}> */
    public static function reasons(): array
    {
        return [
            'timetrap_expired'  => ['timetrap_expired', 'Page open over a day (or served from a cache): visitor asked to send again'],
            'nonce'             => ['nonce', 'Expired or invalid security token: visitor asked to send again'],
            'nonce_missing'     => ['nonce_missing', 'No security token'],
            'timetrap_fast'     => ['timetrap_fast', 'Spam: sent faster than the minimum time'],
            'timetrap_missing'  => ['timetrap_missing', 'Spam: no time token'],
            'timetrap_tampered' => ['timetrap_tampered', 'Spam: altered time token'],
            'honeypot'          => ['honeypot', 'Spam: hidden field filled'],
            'antispam'          => ['antispam', 'Spam: refused by BlueFairy Anti-Spam'],
            'rate_limit'        => ['rate_limit', 'Too many submissions from one address'],
            'validation'        => ['validation', 'A field did not validate'],
            'consent'           => ['consent', 'Consent box not ticked'],
            'closed'            => ['closed', 'Forms switched off (Settings)'],
            'form_missing'      => ['form_missing', 'No such form'],
            'config'            => ['config', "The form's configuration is not valid"],
            'unknown code'      => ['something_new', 'something_new'],
            'add-on'            => ['addon:captcha', 'Refused by an add-on (captcha)'],
        ];
    }

    #[DataProvider('reasons')]
    public function test_each_reason_code_has_its_label(string $reason, string $label): void
    {
        $this->assertSame($label, RejectionLog::label($reason));
    }

    // ------------------------------------------------------------------ //
    // Mailer and GdprHandler
    // ------------------------------------------------------------------ //

    public function test_no_recipient_left_after_the_filter_sends_nothing(): void
    {
        $GLOBALS['bffrm_test_options']['admin_email'] = 'admin@example.test';
        (new Mailer(new Settings()))->notify_admin(['id' => 1, 'title' => 'Contact'], ['name' => 'Jane'], 5);
        $this->assertSame('admin@example.test', $GLOBALS['bffrm_test_mail'][0]['to'] ?? null, 'control: with a recipient it is sent');

        $GLOBALS['bffrm_test_mail']                                       = [];
        $GLOBALS['bffrm_test_filters']['bffrm_notification_recipients'][] = static fn (): array => ['', ' <> '];
        (new Mailer(new Settings()))->notify_admin(['id' => 1, 'title' => 'Contact'], ['name' => 'Jane'], 5);

        $this->assertSame([], $GLOBALS['bffrm_test_mail']);
    }

    /** WPMAP-482: an add-on reads the submission from the filter's fourth argument, not a global. */
    public function test_the_recipients_filter_receives_the_submission_payload(): void
    {
        $GLOBALS['bffrm_test_options']['admin_email'] = 'admin@example.test';
        $seen                                         = null;
        $GLOBALS['bffrm_test_filters']['bffrm_notification_recipients'][] = static function (array $to, int $id, array $form, array $payload = []) use (&$seen): array {
            $seen = [$id, $form['title'], $payload];
            return $to;
        };

        (new Mailer(new Settings()))->notify_admin(['id' => 4, 'title' => 'Contact'], ['name' => 'Jane'], 5);

        $this->assertSame([4, 'Contact', ['name' => 'Jane']], $seen);
        $this->assertArrayNotHasKey('bffrmp_current_payload', $GLOBALS, 'no add-on-prefixed global is set any more');
    }

    public function test_erasure_reports_the_rows_anonymised(): void
    {
        $GLOBALS['wpdb']->query_result = 3;

        $this->assertSame(
            ['items_removed' => 3, 'items_retained' => 0, 'messages' => ['3 form submission(s) anonymised.'], 'done' => true],
            (new GdprHandler())->erase_user_data(' Jane@Example.TEST ')
        );
        $hash = hash_hmac('sha256', 'jane@example.test', self::KEY);
        $this->assertStringEndsWith("WHERE `email_hash` = '" . $hash . "'", end($GLOBALS['wpdb']->queries), 'matched on the keyed hash of the trimmed, lower-cased address');
    }

    public function test_erasure_with_nothing_to_erase_has_no_message(): void
    {
        $GLOBALS['wpdb']->query_result = 0;

        $this->assertSame(['items_removed' => 0, 'items_retained' => 0, 'messages' => [], 'done' => true], (new GdprHandler())->erase_user_data('nobody@example.test'));
    }

    /**
     * WPMAP-471 made Settings::get_ip_hmac_key() generate and persist a key
     * on first need, so a privacy request on a site with no key stored yet
     * still matches against an HMAC'd address, not a plain SHA-256
     * (WPMAP-494: the plain-SHA256 fallback this used to exercise is gone,
     * being dead code once that fix landed — the key it reads back here is
     * exactly the one export_user_data() itself just generated).
     */
    public function test_a_site_with_no_hmac_key_stored_yet_still_matches_the_address_on_an_hmac(): void
    {
        $GLOBALS['bffrm_test_options'] = [];
        $GLOBALS['wpdb']->results      = [];
        $GLOBALS['wpdb']->query_result = false;
        $gdpr                          = new GdprHandler();

        $this->assertSame(['data' => [], 'done' => true], $gdpr->export_user_data('Jane@example.test'));
        $key  = $GLOBALS['bffrm_test_options']['bffrm_ip_hmac_key'] ?? '';
        $this->assertNotSame('', $key, 'the key is now stored, not left empty');
        $hash = hash_hmac('sha256', 'jane@example.test', $key);
        $this->assertStringContainsString("WHERE `email_hash` = '" . $hash . "'", $GLOBALS['wpdb']->queries[0]);

        $this->assertSame(0, $gdpr->erase_user_data('Jane@example.test')['items_removed'], 'a failed query erased nothing');
        $this->assertStringEndsWith("WHERE `email_hash` = '" . $hash . "'", $GLOBALS['wpdb']->queries[1], 'the same stored key, not a freshly generated one');
    }
}
