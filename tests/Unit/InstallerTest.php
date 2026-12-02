<?php
/**
 * Installer: the four tables exactly as dbDelta() must see them (two-space
 * column lines), the v2 to v3 migration, the first-activation seeds (settings,
 * the non-autoloaded HMAC key, the Contact form, the daily prune) and that a
 * re-run after an update repeats none of them (WPMAP-441).
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

require_once dirname(__DIR__) . '/cache-stubs.php';

use BlueFairy\Forms\Installer;
use BlueFairy\Forms\Settings;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class InstallerTest extends TestCase
{
    private const COLLATE = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';

    private \BFFRM_Coverage_Wpdb $db;

    protected function setUp(): void
    {
        $this->db                            = new \BFFRM_Coverage_Wpdb();
        $GLOBALS['wpdb']                     = $this->db;
        $GLOBALS['bffrm_test_options']       = [];
        $GLOBALS['bffrm_test_added_options'] = [];
        $GLOBALS['bffrm_test_dbdelta']       = [];
        $GLOBALS['bffrm_test_cron']          = [];
        $GLOBALS['bffrm_test_scheduled']     = [];
    }

    public function test_install_tables_hands_dbdelta_the_four_tables(): void
    {
        $this->db->prefix = 'wp_3_';

        (new Installer())->install_tables();

        $c = self::COLLATE;
        $this->assertSame(
            [
                "CREATE TABLE `wp_3_bffrm_forms` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(64) NOT NULL,
  `title` varchar(191) NOT NULL,
  `config_json` longtext NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `created_at` datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY  (id),
  UNIQUE KEY uq_slug (slug),
  KEY idx_status (status)
) {$c};",
                "CREATE TABLE `wp_3_bffrm_submissions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `form_id` bigint(20) unsigned NOT NULL,
  `submitted_at` datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `email` varchar(191) DEFAULT NULL,
  `email_hash` char(64) DEFAULT NULL,
  `ip_hash` char(64) DEFAULT NULL,
  `user_agent_hash` char(64) DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'new',
  `payload_plaintext` mediumtext DEFAULT NULL,
  `consent_text_snapshot` longtext DEFAULT NULL,
  `consent_given_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY idx_form_status_submitted (form_id,status,submitted_at),
  KEY idx_form_submitted (form_id,submitted_at),
  KEY idx_email_hash (email_hash),
  KEY idx_ip_hash (ip_hash),
  KEY idx_submitted_at (submitted_at)
) ROW_FORMAT=DYNAMIC {$c};",
                "CREATE TABLE `wp_3_bffrm_rate_limits` (
  `ip_hash` char(64) NOT NULL,
  `form_id` bigint(20) unsigned NOT NULL,
  `window_key` varchar(20) NOT NULL,
  `count` int(10) unsigned NOT NULL DEFAULT 0,
  `expires_at` datetime(6) NOT NULL,
  PRIMARY KEY  (ip_hash,form_id,window_key),
  KEY idx_expires (expires_at)
) {$c};",
                "CREATE TABLE `wp_3_bffrm_audit_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `action` varchar(64) NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `subject_type` varchar(32) DEFAULT NULL,
  `subject_id` bigint(20) unsigned DEFAULT NULL,
  `metadata` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY  (id),
  KEY idx_subject (subject_type,subject_id),
  KEY idx_actor (actor_id),
  KEY idx_created_at (created_at),
  KEY idx_action_subject (action,subject_id,id)
) {$c};",
            ],
            $GLOBALS['bffrm_test_dbdelta']
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_first_activation_migrates_seeds_and_schedules(): void
    {
        define('BFFRM_DB_VERSION', '4');
        $this->db->var = '0'; // No Contact form yet.
        $before        = time();

        (new Installer())->activate();

        $this->assertCount(4, $GLOBALS['bffrm_test_dbdelta'], 'the tables');
        $this->assertSame(
            [
                'ALTER TABLE `wp_bffrm_submissions` MODIFY COLUMN `ip_hash` char(64) DEFAULT NULL',
                "SELECT COUNT(*) FROM `wp_bffrm_forms` WHERE slug = 'contact'",
            ],
            $this->db->queries,
            'an install below revision 3 gets the nullable ip_hash; then the Contact form is looked for'
        );

        $added = $GLOBALS['bffrm_test_added_options'];
        $this->assertSame(['bffrm_settings', Settings::defaults(), 'yes'], $added[0], 'the full defaults, autoloaded');
        $this->assertSame('bffrm_ip_hmac_key', $added[1][0]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $added[1][1], '32 random bytes as hex');
        $this->assertFalse($added[1][2], 'not autoloaded');
        $this->assertCount(2, $added);

        $this->assertSame(
            [[
                'wp_bffrm_forms',
                [
                    'slug'        => 'contact',
                    'title'       => 'Contact',
                    'config_json' => '{"schema_version":"1.0","submit_label":"Send Message","success_message":"Thank you! Your message has been sent.","fields":[{"id":"name","type":"text","label":"Your Name","required":true},{"id":"email","type":"email","label":"Email Address","required":true},{"id":"message","type":"textarea","label":"Message","required":true}]}',
                    'status'      => 'active',
                ],
                ['%s', '%s', '%s', '%s'],
            ]],
            $this->db->inserts
        );

        $this->assertCount(1, $GLOBALS['bffrm_test_scheduled']);
        [$at, $recurrence, $hook] = $GLOBALS['bffrm_test_scheduled'][0];
        $this->assertSame(['daily', 'bffrm_prune_audit_log'], [$recurrence, $hook]);
        $this->assertGreaterThanOrEqual($before + 3600, $at, 'first run an hour from now');
        $this->assertLessThanOrEqual(time() + 3600, $at);

        $this->assertSame('4', $GLOBALS['bffrm_test_options']['bffrm_db_version']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_re_run_after_an_update_repeats_no_migration_seed_or_schedule(): void
    {
        define('BFFRM_DB_VERSION', '4');
        $GLOBALS['bffrm_test_options'] = [
            'bffrm_db_version'  => '3',
            'bffrm_settings'    => ['enabled' => false],
            'bffrm_ip_hmac_key' => 'existing-key',
        ];
        $GLOBALS['bffrm_test_cron'] = ['bffrm_prune_audit_log' => 1790000000];
        $this->db->var              = '1'; // The Contact form exists.

        (new Installer())->activate();

        $this->assertCount(4, $GLOBALS['bffrm_test_dbdelta'], 'dbDelta still runs: it adds what a new revision brings');
        $this->assertSame([], $this->db->queries, 'no ALTER at revision 3, and the Contact form is not even looked for');
        $this->assertSame([], $GLOBALS['bffrm_test_added_options']);
        $this->assertSame([], $this->db->inserts);
        $this->assertSame([], $GLOBALS['bffrm_test_scheduled']);
        $this->assertSame(['enabled' => false], $GLOBALS['bffrm_test_options']['bffrm_settings']);
        $this->assertSame('existing-key', $GLOBALS['bffrm_test_options']['bffrm_ip_hmac_key']);
        $this->assertSame('4', $GLOBALS['bffrm_test_options']['bffrm_db_version']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_an_update_does_not_re_seed_a_contact_form_the_site_deleted(): void
    {
        define('BFFRM_DB_VERSION', '4');
        $GLOBALS['bffrm_test_options'] = ['bffrm_db_version' => '2']; // An old but present revision.
        $this->db->var                 = '0'; // The owner hard-deleted the Contact form.

        (new Installer())->activate();

        $this->assertSame([], $this->db->inserts, 'the deleted Contact form stays deleted');
        $this->assertSame('4', $GLOBALS['bffrm_test_options']['bffrm_db_version'], 'the update itself still completes');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_deactivation_unschedules_the_prune(): void
    {
        $GLOBALS['bffrm_test_cleared'] = [];
        eval('function wp_clear_scheduled_hook($hook, $args = []) { $GLOBALS["bffrm_test_cleared"][] = [$hook, $args]; return 1; }');

        (new Installer())->deactivate();

        $this->assertSame([['bffrm_prune_audit_log', []]], $GLOBALS['bffrm_test_cleared']);
    }
}
