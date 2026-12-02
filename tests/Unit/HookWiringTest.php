<?php
/**
 * What each component's register() hooks, exactly (tag, callback, priority,
 * arguments), and what those callbacks then do: the late settings
 * sanitiser, the page-cache bypass on template_redirect, the token route,
 * and the privacy exporter and eraser (WPMAP-441).
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

require_once dirname(__DIR__) . '/cache-stubs.php';

use BlueFairy\Forms\GdprHandler;
use BlueFairy\Forms\PageCache;
use BlueFairy\Forms\Settings;
use BlueFairy\Forms\TokenEndpoint;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class HookWiringTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['bffrm_test_added']   = [];
        $GLOBALS['bffrm_test_routes']  = [];
        $GLOBALS['bffrm_test_options'] = [];
        $GLOBALS['bffrm_test_nocache'] = 0;
        $GLOBALS['bffrm_test_cache']   = []; // WPMAP-453: FormRepository::find() is now cached across requests.
        unset($GLOBALS['bffrm_test_singular'], $GLOBALS['bffrm_test_queried']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['bffrm_test_singular'], $GLOBALS['bffrm_test_queried']);
    }

    public function test_settings_hooks_its_late_sanitiser_last_with_three_arguments(): void
    {
        Settings::register();

        $this->assertSame(
            [['filter', 'sanitize_option_bffrm_settings', [Settings::class, 'keep_own_keys'], PHP_INT_MAX, 3]],
            $GLOBALS['bffrm_test_added']
        );
    }

    public function test_settings_defaults_are_every_own_key_with_its_default(): void
    {
        $this->assertSame(
            [
                'enabled'                  => true,
                'notification_email'       => '',
                'rate_limit_max'           => 5,
                'min_time_seconds'         => 3,
                'trusted_proxies'          => '',
                'remove_data_on_uninstall' => false,
                'honeypot_enabled'         => true,
                'audit_retention_days'     => 90,
            ],
            Settings::defaults()
        );
    }

    public function test_page_cache_bypass_runs_first_on_template_redirect(): void
    {
        PageCache::register();

        $this->assertSame(
            [['action', 'template_redirect', [PageCache::class, 'maybe_bypass'], 0, 1]],
            $GLOBALS['bffrm_test_added']
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_no_bypass_off_a_single_post_or_without_a_post_or_without_a_form(): void
    {
        $GLOBALS['bffrm_test_singular'] = false;
        $GLOBALS['bffrm_test_queried']  = new \WP_Post('[bluefairy_form id="1"]');
        PageCache::maybe_bypass();
        $this->assertFalse(defined('DONOTCACHEPAGE'), 'an archive is not a post with a form');

        $GLOBALS['bffrm_test_singular'] = true;
        $GLOBALS['bffrm_test_queried']  = new \stdClass();
        PageCache::maybe_bypass();
        $this->assertFalse(defined('DONOTCACHEPAGE'), 'a queried object that is not a post');

        $GLOBALS['bffrm_test_queried'] = new \WP_Post('Just words.');
        PageCache::maybe_bypass();
        $this->assertFalse(defined('DONOTCACHEPAGE'), 'a post without a form');
        $this->assertSame(0, $GLOBALS['bffrm_test_nocache']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_single_post_with_a_form_is_not_page_cached(): void
    {
        $GLOBALS['bffrm_test_singular'] = true;
        $GLOBALS['bffrm_test_queried']  = new \WP_Post('<!-- wp:bluefairy/forms {"formId":2} /-->');

        $this->assertFalse(defined('DONOTCACHEPAGE'), 'control');
        PageCache::maybe_bypass();
        $this->assertTrue(defined('DONOTCACHEPAGE') && DONOTCACHEPAGE);
    }

    public function test_token_endpoint_registers_its_route_on_rest_api_init(): void
    {
        $endpoint = new TokenEndpoint(new Settings());
        $endpoint->register();

        $this->assertSame([['action', 'rest_api_init', [$endpoint, 'routes'], 10, 1]], $GLOBALS['bffrm_test_added']);
        $this->assertSame($endpoint, $GLOBALS['bffrm_test_added'][0][2][0], 'this instance, not another');
    }

    public function test_the_token_route_is_a_public_get_with_a_positive_integer_form_id(): void
    {
        $endpoint = new TokenEndpoint(new Settings());
        $endpoint->routes();

        $this->assertSame(
            [[
                'bffrm/v1',
                '/tokens/(?P<form_id>\d+)',
                [
                    'methods'             => 'GET',
                    'callback'            => [$endpoint, 'tokens'],
                    'permission_callback' => '__return_true',
                    'args'                => [
                        'form_id' => [
                            'type'     => 'integer',
                            'minimum'  => 1,
                            'required' => true,
                        ],
                    ],
                ],
            ]],
            $GLOBALS['bffrm_test_routes']
        );
    }

    public function test_the_token_url_is_the_route_for_the_form(): void
    {
        $this->assertSame('https://example.test/wp-json/bffrm/v1/tokens/42', TokenEndpoint::url(42));
    }

    public function test_the_privacy_exporter_and_eraser_are_added_to_cores_lists(): void
    {
        $gdpr = new GdprHandler();

        $this->assertSame(
            [
                'other'             => ['exporter_friendly_name' => 'Other'],
                'bffrm_submissions' => [
                    'exporter_friendly_name' => 'BlueFairy Forms Submissions',
                    'callback'               => [$gdpr, 'export_user_data'],
                ],
            ],
            $gdpr->register_exporter(['other' => ['exporter_friendly_name' => 'Other']])
        );
        $this->assertSame(
            [
                'other'             => ['eraser_friendly_name' => 'Other'],
                'bffrm_submissions' => [
                    'eraser_friendly_name' => 'BlueFairy Forms Submissions',
                    'callback'             => [$gdpr, 'erase_user_data'],
                ],
            ],
            $gdpr->register_eraser(['other' => ['eraser_friendly_name' => 'Other']])
        );
    }
}
