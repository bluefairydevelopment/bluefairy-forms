<?php
/**
 * Plugin::boot(): every hook it adds, in order, with the exact callback,
 * priority and argument count; and what each closure it registers does when
 * WordPress calls it (the block, the shortcode, the audit prune, the nonce
 * endpoint, a new network site, WP-CLI, the admin menu) (WPMAP-441).
 *
 * Each test runs in its own process: the plugin's constants (BFFRM_DIR and
 * the rest) and WP_CLI are defined per test, and Plugin is a singleton.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

require_once dirname(__DIR__) . '/cache-stubs.php';

use BlueFairy\Forms\Admin\AdminMenu;
use BlueFairy\Forms\Admin\FormsListPage;
use BlueFairy\Forms\Cli\CliCommands;
use BlueFairy\Forms\GdprHandler;
use BlueFairy\Forms\Mailer;
use BlueFairy\Forms\PageCache;
use BlueFairy\Forms\Plugin;
use BlueFairy\Forms\Settings;
use BlueFairy\Forms\SubmissionHandler;
use BlueFairy\Forms\TokenEndpoint;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PluginBootTest extends TestCase
{
    private const URL = 'https://example.test/wp-content/plugins/bluefairy-forms/';

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        defined('BFFRM_DIR') || define('BFFRM_DIR', $root . '/');
        defined('BFFRM_URL') || define('BFFRM_URL', self::URL);
        defined('BFFRM_VERSION') || define('BFFRM_VERSION', '9.9.9');
        defined('BFFRM_FILE') || define('BFFRM_FILE', $root . '/bluefairy-forms.php');

        $GLOBALS['wpdb']                  = new \BFFRM_Coverage_Wpdb();
        $GLOBALS['bffrm_test_cache']      = []; // WPMAP-453: FormRepository::find() is now cached across requests.
        $GLOBALS['bffrm_test_options']    = [];
        $GLOBALS['bffrm_test_added']      = [];
        $GLOBALS['bffrm_test_shortcodes'] = [];
        $GLOBALS['bffrm_test_blocks']     = [];
        $GLOBALS['bffrm_test_styles']     = [];
        $GLOBALS['bffrm_test_cli']        = [];
        $GLOBALS['bffrm_test_filters']    = [];
        $GLOBALS['bffrm_test_caps']       = [];
    }

    /** The hooks boot() added, callbacks described: a Closure, or [class, method]. */
    private static function hooks(): array
    {
        return array_map(
            static function (array $hook): array {
                $cb      = $hook[2];
                $hook[2] = $cb instanceof \Closure ? 'Closure' : [is_object($cb[0]) ? get_class($cb[0]) : $cb[0], $cb[1]];
                return $hook;
            },
            $GLOBALS['bffrm_test_added']
        );
    }

    /** The callback boot() hooked on $tag. */
    private static function hooked(string $tag): mixed
    {
        foreach ($GLOBALS['bffrm_test_added'] as $hook) {
            if ($tag === $hook[1]) {
                return $hook[2];
            }
        }
        self::fail('nothing hooked on ' . $tag);
    }

    private static function private_property(object $object, string $name): mixed
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }

    public function test_instance_is_one_plugin_holding_one_settings(): void
    {
        $plugin = Plugin::instance();

        $this->assertSame($plugin, Plugin::instance());
        $this->assertInstanceOf(Settings::class, $plugin->get_settings());
        $this->assertSame($plugin->get_settings(), Plugin::instance()->get_settings());
    }

    public function test_boot_on_the_front_end_adds_every_hook_in_order(): void
    {
        Plugin::instance()->boot();

        $this->assertSame(
            [
                ['action', 'init', 'Closure', 10, 1],
                ['action', 'bffrm_prune_audit_log', 'Closure', 10, 1],
                // WPMAP-496: the admin notification is sent by cron, with the two IDs.
                ['action', 'bffrm_notify_admin', [Mailer::class, 'notify_admin_scheduled'], 10, 2],
                ['action', 'admin_post_bffrm_submit', [SubmissionHandler::class, 'handle'], 10, 1],
                ['action', 'admin_post_nopriv_bffrm_submit', [SubmissionHandler::class, 'handle'], 10, 1],
                ['action', 'wp_ajax_bffrm_nonce', 'Closure', 10, 1],
                ['filter', 'sanitize_option_bffrm_settings', [Settings::class, 'keep_own_keys'], PHP_INT_MAX, 3],
                ['action', 'template_redirect', [PageCache::class, 'maybe_bypass'], 0, 1],
                ['action', 'rest_api_init', [TokenEndpoint::class, 'routes'], 10, 1],
                ['filter', 'wp_privacy_personal_data_exporters', [GdprHandler::class, 'register_exporter'], 10, 1],
                ['filter', 'wp_privacy_personal_data_erasers', [GdprHandler::class, 'register_eraser'], 10, 1],
                ['action', 'wp_initialize_site', 'Closure', 10, 1],
            ],
            self::hooks(),
            'no admin menu off the admin, no CLI command outside WP-CLI'
        );
        $this->assertSame(['bluefairy_form'], array_keys($GLOBALS['bffrm_test_shortcodes']));
        $this->assertSame([], $GLOBALS['bffrm_test_cli']);

        $added = $GLOBALS['bffrm_test_added'];
        $this->assertSame($added[3][2][0], $added[4][2][0], 'one handler serves visitors and users');
        $this->assertSame($added[9][2][0], $added[10][2][0], 'one privacy handler');
        $settings = Plugin::instance()->get_settings();
        $this->assertSame($settings, self::private_property($added[3][2][0], 'settings'), 'the handler uses the plugin\'s settings');
        $this->assertSame($settings, self::private_property($added[8][2][0], 'settings'), 'so does the token endpoint');
        $this->assertSame($settings, self::private_property($added[2][2][0], 'settings'), 'so does the cron-run mailer (WPMAP-496)');
    }

    public function test_the_block_is_registered_from_its_block_json_on_init(): void
    {
        Plugin::instance()->boot();

        (self::hooked('init'))();

        $this->assertSame([BFFRM_DIR . 'build/blocks/form/block.json'], $GLOBALS['bffrm_test_blocks']);
    }

    public function test_the_shortcode_renders_the_form_and_enqueues_its_style(): void
    {
        Plugin::instance()->boot();
        $GLOBALS['wpdb']->row = ['id' => '5', 'config_json' => '{"fields":[]}'];
        $seen                 = [];
        $GLOBALS['bffrm_test_filters']['bffrm_before_render_form'][] = static function (string $html, int $form_id) use (&$seen): string {
            $seen[] = $form_id;
            return '<form id="f' . $form_id . '"></form>';
        };

        $html = ($GLOBALS['bffrm_test_shortcodes']['bluefairy_form'])(['id' => '5', 'other' => 'x']);

        $this->assertSame('<form id="f5"></form>', $html, 'Renderer::render_form()\'s output, returned');
        $this->assertSame([5], $seen);
        $this->assertSame([['bffrm-form', self::URL . 'build/blocks/form/style.css', [], '9.9.9']], $GLOBALS['bffrm_test_styles']);
    }

    public function test_the_shortcode_without_a_form_id_renders_nothing(): void
    {
        Plugin::instance()->boot();
        $shortcode = $GLOBALS['bffrm_test_shortcodes']['bluefairy_form'];

        $this->assertSame('', $shortcode(''), 'no attributes at all (WordPress passes "")');
        $this->assertSame('', $shortcode(['id' => '0']));
        $this->assertSame('', $shortcode(['id' => 'abc']));
        $this->assertSame([], $GLOBALS['bffrm_test_styles'], 'and enqueues nothing');
    }

    /**
     * WPMAP-477: a slug, where the form it names stays reachable across
     * dev/staging/production migrations the way a numeric ID does not, is
     * preferred over an id="" given alongside it.
     */
    public function test_the_shortcode_resolves_a_slug_to_the_forms_id(): void
    {
        Plugin::instance()->boot();
        // resolve_id() looks the form up by slug; render_form() then looks
        // the resolved ID up again by id — both queries need an answer.
        $GLOBALS['wpdb']->row = static function (string $query) {
            return str_contains($query, "`slug` = 'contact'") || str_contains($query, '`id` = 5')
                ? ['id' => '5', 'config_json' => '{"fields":[]}']
                : null;
        };
        $GLOBALS['bffrm_test_filters']['bffrm_before_render_form'][] = static fn (string $html, int $form_id): string => '<form id="f' . $form_id . '"></form>';

        $html = ($GLOBALS['bffrm_test_shortcodes']['bluefairy_form'])(['id' => '999', 'slug' => 'contact']);

        $this->assertSame('<form id="f5"></form>', $html, 'the slug resolved form, not the unrelated id given alongside it');
    }

    public function test_the_shortcode_renders_nothing_for_a_slug_that_matches_no_form(): void
    {
        Plugin::instance()->boot();
        $GLOBALS['wpdb']->row = null;

        $this->assertSame('', ($GLOBALS['bffrm_test_shortcodes']['bluefairy_form'])(['id' => '5', 'slug' => 'gone']), 'a stale slug does not silently fall back to the id');
        $this->assertSame([], $GLOBALS['bffrm_test_styles']);
    }

    public function test_the_shortcode_enqueues_no_style_in_ajax(): void
    {
        $this->assert_no_style_but_the_form(static function (): void {
            $GLOBALS['bffrm_test_doing_ajax'] = true;
        });
    }

    public function test_the_shortcode_enqueues_no_style_under_wp_cli(): void
    {
        $this->assert_no_style_but_the_form(static function (): void {
            define('WP_CLI', false);
        });
    }

    public function test_the_shortcode_enqueues_no_style_in_a_rest_request(): void
    {
        $this->assert_no_style_but_the_form(static function (): void {
            define('REST_REQUEST', true);
        });
    }

    private function assert_no_style_but_the_form(callable $context): void
    {
        Plugin::instance()->boot();
        $context();
        $GLOBALS['wpdb']->row = ['id' => '5', 'config_json' => '{}'];
        $GLOBALS['bffrm_test_filters']['bffrm_before_render_form'][] = static fn (): string => '<form></form>';

        $this->assertSame('<form></form>', ($GLOBALS['bffrm_test_shortcodes']['bluefairy_form'])(['id' => 5]));
        $this->assertSame([], $GLOBALS['bffrm_test_styles']);
    }

    public function test_the_cron_event_prunes_the_audit_log(): void
    {
        Plugin::instance()->boot();

        // WPMAP-457: prune() now loops batches until one deletes nothing;
        // answer 1 once, then 0, so the loop ends after a single batch.
        $calls                        = 0;
        $GLOBALS['wpdb']->query_result = static function () use (&$calls) {
            return 0 === $calls++ ? 1 : 0;
        };

        (self::hooked('bffrm_prune_audit_log'))();

        $this->assertSame([
            'DELETE FROM `wp_bffrm_audit_log` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 90 DAY) LIMIT 1000',
            'DELETE FROM `wp_bffrm_audit_log` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 90 DAY) LIMIT 1000',
        ], $GLOBALS['wpdb']->queries);
    }

    public function test_the_nonce_endpoint_refuses_a_user_without_manage_options(): void
    {
        Plugin::instance()->boot();

        try {
            (self::hooked('wp_ajax_bffrm_nonce'))();
            $this->fail('wp_die() was not called');
        } catch (\BFFRM_Test_Die $die) {
            $this->assertSame(['', 403], [$die->getMessage(), $die->title]);
        }
    }

    public function test_the_nonce_endpoint_answers_an_administrator_with_a_nonce_for_the_action(): void
    {
        Plugin::instance()->boot();
        $GLOBALS['bffrm_test_caps'] = ['manage_options' => true];
        $_POST['nonce_action']      = ' bffrm_submit_3 ';

        try {
            (self::hooked('wp_ajax_bffrm_nonce'))();
            $this->fail('wp_send_json_success() was not called');
        } catch (\BFFRM_Test_Json $json) {
            $now = time();
            $this->assertContains($json->data, [substr(md5('bffrm_submit_3' . $now), 0, 10), substr(md5('bffrm_submit_3' . ($now - 1)), 0, 10)], 'wp_create_nonce() for the trimmed action');
        } finally {
            $_POST = [];
        }
    }

    public function test_a_new_network_site_gets_its_tables_on_that_site(): void
    {
        $GLOBALS['bffrm_test_switches'] = [];
        eval('
            function switch_to_blog($id) { $GLOBALS["bffrm_test_switches"][] = ["switch", $id]; $GLOBALS["wpdb"]->prefix = "wp_" . $id . "_"; return true; }
            function restore_current_blog() { $GLOBALS["bffrm_test_switches"][] = ["restore", count($GLOBALS["bffrm_test_dbdelta"] ?? [])]; $GLOBALS["wpdb"]->prefix = "wp_"; return true; }
        ');
        Plugin::instance()->boot();

        (self::hooked('wp_initialize_site'))(new \WP_Site('7'));

        $this->assertSame([['switch', 7], ['restore', 4]], $GLOBALS['bffrm_test_switches'], 'switched to the new site, the four tables made there, then back');
        $this->assertStringStartsWith('CREATE TABLE `wp_7_bffrm_forms`', $GLOBALS['bffrm_test_dbdelta'][0]);
        $this->assertStringStartsWith('CREATE TABLE `wp_7_bffrm_audit_log`', $GLOBALS['bffrm_test_dbdelta'][3]);
    }

    public function test_under_wp_cli_the_commands_are_registered(): void
    {
        define('WP_CLI', true);

        Plugin::instance()->boot();

        $this->assertSame([['add_command', 'bluefairy-forms', CliCommands::class]], $GLOBALS['bffrm_test_cli']);
    }

    /**
     * WPMAP-466: the free+Pro handshake is boot() firing bffrm_loaded once
     * everything above it is wired, carrying its own version — not an
     * add-on polling plugins_loaded's hook-priority ordering.
     */
    public function test_boot_fires_bffrm_loaded_with_the_version_once_everything_is_wired(): void
    {
        $GLOBALS['bffrm_test_did'] = [];

        Plugin::instance()->boot();

        $this->assertSame([['bffrm_loaded', ['9.9.9']]], $GLOBALS['bffrm_test_did']);
    }

    public function test_in_the_admin_the_menu_is_registered_with_the_plugins_settings(): void
    {
        $GLOBALS['bffrm_test_is_admin'] = true;

        Plugin::instance()->boot();

        $admin = array_slice(self::hooks(), 12);
        $this->assertSame(
            [
                ['action', 'admin_menu', [AdminMenu::class, 'add_menu'], 10, 1],
                // WPMAP-469: the delete handler also runs on admin_init, before any
                // admin chrome, so a redirect from it can never race headers already sent.
                ['action', 'admin_init', [FormsListPage::class, 'maybe_handle_delete_early'], 10, 1],
                // WPMAP-492: the save handler, same reasoning — and the same
                // FormsListPage instance add_menu() registers for the page
                // callback, so the save outcome recorded here carries through.
                ['action', 'admin_init', [FormsListPage::class, 'maybe_handle_save_early'], 10, 1],
                ['action', 'admin_notices', [AdminMenu::class, 'maybe_render_antispam_notice'], 10, 1],
                // WPMAP-473: the editor init moved out of a bare <script> tag into
                // wp_add_inline_script(), which needs its own enqueue hook.
                ['action', 'admin_enqueue_scripts', [AdminMenu::class, 'maybe_enqueue_antispam_notice_script'], 10, 1],
                ['action', 'wp_ajax_bffrm_dismiss_notice', [AdminMenu::class, 'ajax_dismiss_notice'], 10, 1],
                ['filter', 'plugin_action_links_bluefairy-forms/bluefairy-forms.php', [AdminMenu::class, 'add_upgrade_link'], 10, 1],
            ],
            $admin
        );
        $menu = $GLOBALS['bffrm_test_added'][12][2][0];
        $this->assertSame(Plugin::instance()->get_settings(), self::private_property($menu, 'settings'));
    }
}
