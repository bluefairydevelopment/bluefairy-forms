<?php
/**
 * WPMAP-152: a page cache served the form with day-old tokens; the expired
 * time token was refused as SPAM and nothing recorded any refusal, so a site
 * lost every enquiry silently. An expired token now asks the visitor to send
 * again, and every refusal is logged with its reason (no field values).
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\Settings;
use BlueFairy\Forms\SpamChecker;
use BlueFairy\Forms\SubmissionHandler;
use PHPUnit\Framework\TestCase;

final class RejectionLogTest extends TestCase
{
    private const KEY = 'test-hmac-key-0123456789abcdef';

    protected function setUp(): void
    {
        $GLOBALS['wpdb']                 = new \BFFRM_Test_Wpdb();
        \BlueFairy\Forms\FormConfig::reset(); // WPMAP-464: config_json is decoded once per form id per request.
        $GLOBALS['bffrm_test_options']   = ['bffrm_ip_hmac_key' => self::KEY];
        $GLOBALS['bffrm_test_filters']   = [];
        $GLOBALS['bffrm_test_logged_in'] = false;
        $GLOBALS['bffrm_test_rows']      = [[
            'id'          => 4,
            'config_json' => (string) json_encode(['fields' => [['id' => 'name', 'type' => 'text', 'required' => true], ['id' => 'email', 'type' => 'email']]]),
        ]];
    }

    protected function tearDown(): void
    {
        $_POST = [];
        $GLOBALS['bffrm_test_options'] = [];
    }

    private static function token(int $age): string
    {
        return (string) (new SpamChecker(new Settings()))->timetrap_token('bffrm_4', time() - $age);
    }

    /** Post the form; return [where it was sent, the rejections logged]. */
    private static function submit(array $post): array
    {
        $_POST = $post + ['bffrm_form_id' => '4', 'bffrm_nonce' => 'nonce-bffrm_submit_4', 'name' => 'Dana Private', 'email' => 'dana@example.test'];
        try {
            (new SubmissionHandler(new Settings()))->handle();
            self::fail('handle() did not redirect');
        } catch (\BFFRM_Test_Redirect $r) {
            $logged = array_values(array_filter($GLOBALS['wpdb']->inserts, static fn ($i) => str_ends_with($i[0], 'bffrm_audit_log') && 'submission.rejected' === $i[1]['action']));
            return [$r->getMessage(), array_map(static fn ($i) => json_decode((string) $i[1]['metadata'], true), $logged)];
        }
    }

    public function test_a_day_old_token_is_not_spam_the_visitor_is_asked_to_send_again(): void
    {
        [$url, $logged] = self::submit(['bffrm_tk_bffrm_4' => self::token(25 * 3600)]);

        $this->assertStringContainsString('bffrm_error=expired', $url);
        $this->assertStringNotContainsString('bffrm_error=spam', $url);
        $this->assertSame([['form_id' => 4, 'reason' => 'timetrap_expired']], $logged);
    }

    public function test_each_spam_refusal_is_logged_with_its_reason(): void
    {
        $cases = [
            'timetrap_fast'     => ['bffrm_tk_bffrm_4' => self::token(0)],
            'timetrap_missing'  => [],
            'timetrap_tampered' => ['bffrm_tk_bffrm_4' => base64_encode('x|1|y')],
        ];
        foreach ($cases as $reason => $post) {
            $GLOBALS['wpdb'] = new \BFFRM_Test_Wpdb();
            [$url, $logged] = self::submit($post);
            $this->assertStringContainsString('bffrm_error=spam', $url, $reason);
            $this->assertSame([['form_id' => 4, 'reason' => $reason]], $logged, $reason);
        }
    }

    public function test_a_stale_nonce_and_a_closed_form_are_logged_too(): void
    {
        [$url, $logged] = self::submit(['bffrm_nonce' => 'nonce-from-yesterday']);
        $this->assertStringContainsString('bffrm_error=nonce_fail', $url);
        $this->assertSame([['form_id' => 4, 'reason' => 'nonce']], $logged);

        $GLOBALS['wpdb'] = new \BFFRM_Test_Wpdb();
        $GLOBALS['bffrm_test_options']['bffrm_settings'] = ['enabled' => false];
        [, $logged] = self::submit([]);
        $this->assertSame([['form_id' => 4, 'reason' => 'closed']], $logged);
    }

    public function test_the_log_holds_no_field_values_or_address(): void
    {
        $GLOBALS['wpdb'] = new \BFFRM_Test_Wpdb();
        self::submit(['bffrm_tk_bffrm_4' => self::token(25 * 3600)]);

        $row = json_encode($GLOBALS['wpdb']->inserts);
        $this->assertStringNotContainsString('Dana Private', (string) $row);
        $this->assertStringNotContainsString('dana@example.test', (string) $row);
        $this->assertStringContainsString('timetrap_expired', (string) $row, 'control: the row was written');
    }

    public function test_a_fresh_token_passes_the_time_trap(): void
    {
        $this->assertSame('', (new SpamChecker(new Settings()))->reason(['bffrm_tk_bffrm_4' => self::token(60)], 'bffrm_4', '192.0.2.1', ''));
        $this->assertSame(['bffrm_tk_bffrm_4'], array_keys((new SpamChecker(new Settings()))->fresh_fields('bffrm_4')));
    }

    /** WPMAP-465: audit rows written by n rejections via reject(), for one code. */
    private static function rejections(string $code, int $n, string $ip_hash, int $form_id = 4): int
    {
        $GLOBALS['wpdb'] = new \BFFRM_Test_Wpdb();
        $handler = new class(new Settings()) extends SubmissionHandler {
            public function go(string $code, string $ip_hash, int $form_id): void
            {
                $this->reject($code, 'r', $form_id, 'https://example.test/', [], $ip_hash);
            }
        };
        for ($i = 0; $i < $n; $i++) {
            try {
                $handler->go($code, $ip_hash, $form_id);
                self::fail('reject() did not redirect');
            } catch (\BFFRM_Test_Redirect $r) {
                self::assertStringContainsString('bffrm_error=' . $code, $r->getMessage(), 'always rejected, capped or not');
            }
        }
        return count(array_filter($GLOBALS['wpdb']->inserts, static fn ($i) => str_ends_with($i[0], 'bffrm_audit_log')));
    }

    public function test_flood_shaped_rejections_stop_being_audited_after_the_cap(): void
    {
        $GLOBALS['bffrm_test_cache'] = [];
        foreach (['rate_limit', 'spam', 'expired'] as $code) {
            $GLOBALS['bffrm_test_cache'] = [];
            $this->assertSame(20, self::rejections($code, 20, 'iphash-a'), $code . ': first 20 audited');
            $this->assertSame(0, self::rejections($code, 1, 'iphash-a'), $code . ': 21st not audited');
            $this->assertSame(0, self::rejections($code, 5, 'iphash-a'), $code . ': later ones not audited');
        }
    }

    public function test_the_cap_is_shared_by_the_three_codes_and_scoped_to_the_ip_and_form(): void
    {
        $GLOBALS['bffrm_test_cache'] = [];
        self::rejections('rate_limit', 10, 'iphash-a');
        self::rejections('spam', 10, 'iphash-a');
        $this->assertSame(0, self::rejections('expired', 1, 'iphash-a'), 'combined 20 reached');
        $this->assertSame(1, self::rejections('spam', 1, 'iphash-b'), 'other ip unaffected');
        $this->assertSame(1, self::rejections('spam', 1, 'iphash-a', 9), 'other form unaffected');
    }

    public function test_codes_outside_the_flood_set_are_never_capped(): void
    {
        $GLOBALS['bffrm_test_cache'] = [];
        self::rejections('spam', 25, 'iphash-a');
        foreach (['validation', 'consent', 'nonce_fail', 'config', 'addon_x'] as $code) {
            $this->assertSame(30, self::rejections($code, 30, 'iphash-a'), $code . ' still audited every time');
        }
    }

    public function test_handle_threads_the_ip_hash_so_a_real_flood_is_capped(): void
    {
        $GLOBALS['bffrm_test_cache'] = [];
        $audited = 0;
        for ($i = 0; $i < 25; $i++) {
            $GLOBALS['wpdb'] = new \BFFRM_Test_Wpdb(); // submit() reports the stub's cumulative inserts
            [, $logged] = self::submit([]);
            $audited += count($logged);
        }
        $this->assertSame(20, $audited, '25 flood-shaped posts from one address, 20 audited');
    }
}
