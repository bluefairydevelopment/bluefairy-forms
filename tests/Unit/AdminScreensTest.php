<?php
/**
 * The admin side: the menu pages and who may open them, the plugin-row
 * link, the Anti-Spam notice and its dismissal, the settings page's save
 * path, and the submissions screen (list, one form, refusals, one
 * submission) (WPMAP-441).
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

require_once dirname(__DIR__) . '/cache-stubs.php';

use BlueFairy\Forms\Admin\AdminMenu;
use BlueFairy\Forms\Admin\FormsListPage;
use BlueFairy\Forms\Admin\SettingsPage;
use BlueFairy\Forms\Admin\SubmissionsListPage;
use BlueFairy\Forms\Settings;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class AdminScreensTest extends TestCase
{
    private const PRO_LINK = '<a href="https://wordpress.bluefairydevelopment.com/product/bluefairy-forms-pro/" target="_blank" rel="noopener noreferrer" style="font-weight:600;color:#1d4ed8;">Get Forms Pro</a>';

    private \BFFRM_Coverage_Wpdb $db;

    protected function setUp(): void
    {
        $this->db                         = new \BFFRM_Coverage_Wpdb();
        $GLOBALS['wpdb']                  = $this->db;
        $GLOBALS['bffrm_test_options']    = [];
        $GLOBALS['bffrm_test_caps']       = ['manage_options' => true];
        $GLOBALS['bffrm_test_pages']      = [];
        $GLOBALS['bffrm_test_transients'] = [];
        $GLOBALS['bffrm_test_actions']    = [];
        $GLOBALS['bffrm_test_filters']    = [];
        $GLOBALS['bffrm_test_did']        = [];
        $GLOBALS['bffrm_test_ajax_referer'] = [];
        $_GET                             = [];
        $_POST                            = [];
    }

    protected function tearDown(): void
    {
        $_GET                          = [];
        $_POST                         = [];
        $GLOBALS['bffrm_test_actions'] = [];
        $GLOBALS['bffrm_test_filters'] = [];
    }

    private static function capture(callable $render): string
    {
        ob_start();
        try {
            $render();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    private function assert_dies(callable $render, string $message, mixed $title = '', mixed $args = []): void
    {
        ob_start();
        try {
            $render();
            $this->fail('wp_die() was not called');
        } catch (\BFFRM_Test_Die $die) {
            $this->assertSame([$message, $title, $args], [$die->getMessage(), $die->title, $die->args]);
        } finally {
            $output = (string) ob_get_clean();
        }
        $this->assertSame('', $output, 'nothing rendered before refusing');
    }

    // ------------------------------------------------------------------ //
    // AdminMenu
    // ------------------------------------------------------------------ //

    public function test_the_plugin_row_offers_forms_pro_first(): void
    {
        $this->assertSame([self::PRO_LINK, '<a href="x">Settings</a>'], (new AdminMenu(new Settings()))->add_upgrade_link(['<a href="x">Settings</a>']));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_with_forms_pro_active_the_plugin_row_is_left_alone(): void
    {
        define('BFFRMP_VERSION', '1.1.0');

        $this->assertSame(['<a href="x">Settings</a>'], (new AdminMenu(new Settings()))->add_upgrade_link(['<a href="x">Settings</a>']));
    }

    public function test_the_three_pages_sit_under_tools_for_manage_options(): void
    {
        $settings = new Settings();
        (new AdminMenu($settings))->add_menu();

        $pages = $GLOBALS['bffrm_test_pages'];
        $this->assertSame(
            [
                ['tools.php', 'BlueFairy Forms', 'BlueFairy Forms', 'manage_options', 'bffrm-forms', [FormsListPage::class, 'render']],
                ['tools.php', 'BlueFairy Forms — Submissions', 'BF Forms — Submissions', 'manage_options', 'bffrm-submissions', [SubmissionsListPage::class, 'render']],
                ['tools.php', 'BlueFairy Forms — Settings', 'BF Forms — Settings', 'manage_options', 'bffrm-settings', [SettingsPage::class, 'render']],
            ],
            array_map(static fn (array $p): array => [$p[0], $p[1], $p[2], $p[3], $p[4], [get_class($p[5][0]), $p[5][1]]], $pages)
        );
        $this->assertSame($settings, (new \ReflectionProperty(SettingsPage::class, 'settings'))->getValue($pages[2][5][0]), 'the settings page edits the menu\'s settings');
    }

    public function test_the_anti_spam_notice_carries_a_nonced_dismiss_url(): void
    {
        $html = self::capture([new AdminMenu(new Settings()), 'maybe_render_antispam_notice']);

        $this->assertSame(1, preg_match('#<div class="notice notice-warning is-dismissible bffrm-antispam-notice" data-dismiss-url="https://example.test/wp-admin/admin-ajax.php\?action=bffrm_dismiss_notice&amp;_wpnonce=([0-9a-f]{10})">#', $html, $m), $html);
        $now = time();
        $this->assertContains($m[1], [substr(md5('bffrm_dismiss_notice' . $now), 0, 10), substr(md5('bffrm_dismiss_notice' . ($now - 1)), 0, 10)], 'the nonce is for bffrm_dismiss_notice');
        $this->assertStringContainsString('<strong>Spam protection notice:</strong>', $html);
        $this->assertStringContainsString('install the free <a href="https://wordpress.org/plugins/bluefairy-antispam/" target="_blank" rel="noopener noreferrer">BlueFairy Anti-Spam</a> plugin.', $html);
        // WPMAP-473: the dismiss-click handler is no longer inline markup —
        // see test_the_notice_script_is_enqueued_with_its_inline_handler().
        $this->assertStringNotContainsString('<script>', $html, 'no bare inline <script> tag is printed from PHP any more');
    }

    /**
     * WPMAP-473: the dismiss-click handler moved from a bare <script> tag
     * printed from PHP to a registered script's inline body, shown under
     * the exact same condition as the notice itself.
     */
    public function test_the_notice_script_is_enqueued_with_its_inline_handler(): void
    {
        defined('BFFRM_VERSION') || define('BFFRM_VERSION', '9.9.9');
        $GLOBALS['bffrm_test_registered_scripts'] = [];
        $GLOBALS['bffrm_test_inline_scripts']     = [];
        $GLOBALS['bffrm_test_scripts']            = [];

        (new AdminMenu(new Settings()))->maybe_enqueue_antispam_notice_script();

        $this->assertSame('bffrm-antispam-notice', $GLOBALS['bffrm_test_registered_scripts'][0][0] ?? null);
        $this->assertContains('bffrm-antispam-notice', $GLOBALS['bffrm_test_scripts'][0] ?? [], 'enqueued, not just registered');
        $js = $GLOBALS['bffrm_test_inline_scripts']['bffrm-antispam-notice'][0][0] ?? '';
        $this->assertStringContainsString("fetch(url, { method: 'POST', credentials: 'same-origin' });", $js);
        $this->assertStringContainsString('.bffrm-antispam-notice', $js);
    }

    public function test_the_notice_script_is_not_enqueued_once_dismissed(): void
    {
        $GLOBALS['bffrm_test_inline_scripts']                                = [];
        $GLOBALS['bffrm_test_transients']['bffrm_antispam_notice_dismissed'] = '1';

        (new AdminMenu(new Settings()))->maybe_enqueue_antispam_notice_script();

        $this->assertSame([], $GLOBALS['bffrm_test_inline_scripts']);
    }

    public function test_the_notice_is_not_shown_to_a_non_administrator_or_once_dismissed(): void
    {
        $menu = new AdminMenu(new Settings());

        $GLOBALS['bffrm_test_caps'] = [];
        $this->assertSame('', self::capture([$menu, 'maybe_render_antispam_notice']));

        $GLOBALS['bffrm_test_caps']                                          = ['manage_options' => true];
        $GLOBALS['bffrm_test_transients']['bffrm_antispam_notice_dismissed'] = '1';
        $this->assertSame('', self::capture([$menu, 'maybe_render_antispam_notice']));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_notice_is_not_shown_with_anti_spam_active(): void
    {
        define('BFAS_VERSION', '1.1.4');

        $this->assertSame('', self::capture([new AdminMenu(new Settings()), 'maybe_render_antispam_notice']));
    }

    public function test_dismissing_needs_manage_options(): void
    {
        $GLOBALS['bffrm_test_caps'] = [];

        $this->assert_dies([new AdminMenu(new Settings()), 'ajax_dismiss_notice'], '', '', ['response' => 403]);
        $this->assertSame([], $GLOBALS['bffrm_test_ajax_referer'], 'refused before the nonce is read');
        $this->assertSame([], $GLOBALS['bffrm_test_transients']);
    }

    public function test_dismissing_checks_the_nonce_and_hides_the_notice_for_thirty_days(): void
    {
        try {
            (new AdminMenu(new Settings()))->ajax_dismiss_notice();
            $this->fail('wp_send_json_success() was not called');
        } catch (\BFFRM_Test_Json $json) {
            $this->assertNull($json->data);
        }

        $this->assertSame(['bffrm_dismiss_notice'], $GLOBALS['bffrm_test_ajax_referer']);
        $this->assertSame('1', $GLOBALS['bffrm_test_transients']['bffrm_antispam_notice_dismissed']);
        $this->assertSame(30 * 86400, $GLOBALS['bffrm_test_transient_ttl']['bffrm_antispam_notice_dismissed']);
    }

    // ------------------------------------------------------------------ //
    // SettingsPage
    // ------------------------------------------------------------------ //

    public function test_the_settings_page_needs_manage_options(): void
    {
        $GLOBALS['bffrm_test_caps'] = [];

        $this->assert_dies([new SettingsPage(new Settings()), 'render'], 'You do not have permission to access this page.');
    }

    public function test_posting_the_settings_page_saves_and_says_so(): void
    {
        $_POST = ['bffrm_save_settings' => '1', 'bffrm_rate_limit_max' => '12', 'bffrm_enabled' => '1'];

        $html = self::capture([new SettingsPage(new Settings()), 'render']);

        $this->assertStringStartsWith('<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>', $html);
        $this->assertSame(12, $GLOBALS['bffrm_test_options']['bffrm_settings']['rate_limit_max']);
        $this->assertStringContainsString('name="bffrm_rate_limit_max" value="12"', $html, 'the page shows what was just saved');
    }

    public function test_control_viewing_the_settings_page_saves_nothing(): void
    {
        $html = self::capture([new SettingsPage(new Settings()), 'render']);

        $this->assertStringNotContainsString('Settings saved.', $html);
        $this->assertArrayNotHasKey('bffrm_settings', $GLOBALS['bffrm_test_options']);
    }

    // ------------------------------------------------------------------ //
    // SubmissionsListPage
    // ------------------------------------------------------------------ //

    public function test_the_submissions_screen_needs_manage_options(): void
    {
        $GLOBALS['bffrm_test_caps'] = [];

        $this->assert_dies([new SubmissionsListPage(), 'render'], 'You do not have permission to access this page.');
    }

    public function test_the_list_of_all_forms_has_the_table_the_add_on_hook_and_no_refusals(): void
    {
        $this->db->results = static fn (string $q): array => str_contains($q, 'bffrm_submissions') ? [['id' => '1'], ['id' => '2']] : [];
        $this->db->var     = '2';

        $html = self::capture([new SubmissionsListPage(), 'render']);

        $this->assertStringContainsString('<h1>Form Submissions</h1>', $html);
        $this->assertStringNotContainsString('Showing submissions for', $html);
        $this->assertStringContainsString('<table class="wp-list-table" data-rows="2"></table>', $html, 'the list table, prepared');
        $this->assertSame([['bffrm_submissions_page_actions', [0]]], $GLOBALS['bffrm_test_did']);
        $this->assertStringContainsString('<h2 id="bffrm-rejected">Refused submissions</h2>', $html);
        $this->assertStringContainsString('Kept for 90 days.', $html);
        $this->assertStringContainsString('<p class="bffrm-rejected-none">None.</p>', $html);
        $this->assertStringNotContainsString('<table class="widefat striped bffrm-rejected">', $html);
    }

    public function test_one_forms_list_names_the_form_and_lists_its_refusals(): void
    {
        $_GET                                            = ['form_id' => '3'];
        $GLOBALS['bffrm_test_options']['bffrm_settings'] = ['audit_retention_days' => 30];
        $this->db->row                                   = ['id' => '3', 'title' => 'Contact & Co'];
        $this->db->var                                   = '0';
        $this->db->results                               = static fn (string $q): array => str_contains($q, 'submission.rejected') ? [
            ['ts' => '1791075600', 'metadata' => '{"form_id":3,"reason":"validation","field":"email"}'],
            ['ts' => '1791075540', 'metadata' => '{"form_id":3,"reason":"honeypot"}'],
        ] : [];

        $html = self::capture([new SubmissionsListPage(), 'render']);

        $this->assertStringContainsString('Showing submissions for: <strong>Contact &amp; Co</strong>', $html);
        $this->assertStringContainsString('<a href="https://example.test/wp-admin/tools.php?page=bffrm-submissions">View all</a>', $html);
        $this->assertSame([['bffrm_submissions_page_actions', [3]]], $GLOBALS['bffrm_test_did']);
        $this->assertStringContainsString('Kept for 30 days.', $html);
        $this->assertStringContainsString("`subject_id` = 3", implode("\n", $this->db->queries), 'the refusals of this form only');
        preg_match_all('#<tr data-reason="([a-z_]+)">\s*<td>([^<]*)</td>\s*<td>([^<]*)</td>\s*<td>([^<]*)</td>#', $html, $rows, PREG_SET_ORDER);
        $this->assertSame(
            [
                ['validation', gmdate('Y-m-d H:i:s', 1791075600), '3', 'A field did not validate (email)'],
                ['honeypot', gmdate('Y-m-d H:i:s', 1791075540), '3', 'Spam: hidden field filled'],
            ],
            array_map(static fn (array $r): array => array_slice($r, 1), $rows),
            'newest first; a refusal without a field has no brackets'
        );
        $this->assertStringNotContainsString('None.', $html);
    }

    public function test_a_form_id_for_no_form_names_nothing(): void
    {
        $_GET          = ['form_id' => '99'];
        $this->db->row = null;

        $html = self::capture([new SubmissionsListPage(), 'render']);

        $this->assertStringNotContainsString('Showing submissions for', $html);
        $this->assertSame([['bffrm_submissions_page_actions', [99]]], $GLOBALS['bffrm_test_did']);
    }

    public function test_an_unknown_submission_says_so(): void
    {
        $_GET          = ['submission_id' => '404'];
        $this->db->row = null;

        $this->assertSame('<div class="wrap"><p>Submission not found.</p></div>', self::capture([new SubmissionsListPage(), 'render']));
        $this->assertSame(['SELECT * FROM `wp_bffrm_submissions` WHERE `id` = 404 LIMIT 1'], $this->db->queries);
    }

    public function test_a_submission_with_consent_shows_the_consent_text_and_time(): void
    {
        $_GET          = ['submission_id' => '18'];
        $this->db->row = [
            'id' => '18', 'form_id' => '3', 'submitted_at' => '2026-11-28 09:00:00', 'email' => null, 'status' => 'new',
            'payload_plaintext' => '{"name":"Jane"}', 'consent_text_snapshot' => 'I agree <b>to</b> the terms', 'consent_given_at' => null,
        ];

        $html = self::capture([new SubmissionsListPage(), 'render']);

        $this->assertMatchesRegularExpression('#<th>Consent Text</th>\s*<td>I agree &lt;b&gt;to&lt;/b&gt; the terms</td>#', $html);
        $this->assertMatchesRegularExpression('#<th>Consent Given At</th>\s*<td>—</td>#', $html, 'no time recorded reads as a dash');
        $this->assertMatchesRegularExpression('#<th>Email</th>\s*<td>—</td>#', $html);
        $this->assertMatchesRegularExpression('#<th>name</th>\s*<td>Jane</td>#', $html);
    }

    public function test_a_submission_without_consent_has_no_consent_rows(): void
    {
        $_GET          = ['submission_id' => '19'];
        $this->db->row = ['id' => '19', 'form_id' => '3', 'submitted_at' => '2026-11-28 09:00:00', 'email' => 'jane@example.test', 'status' => 'new', 'payload_plaintext' => '{}', 'consent_text_snapshot' => ''];

        $html = self::capture([new SubmissionsListPage(), 'render']);

        $this->assertStringContainsString('Submission #19', $html, 'control: the screen rendered');
        $this->assertStringNotContainsString('Consent Text', $html);
    }
}
