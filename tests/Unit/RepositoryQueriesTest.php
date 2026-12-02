<?php
/**
 * The forms and submissions repositories, the rate limiter's prune and the
 * audit log's switched-off retention: the exact SQL each sends, the exact
 * columns and formats each writes, and what each returns for the answers
 * $wpdb can give (WPMAP-441).
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\AuditLogger;
use BlueFairy\Forms\FormRepository;
use BlueFairy\Forms\RateLimiter;
use BlueFairy\Forms\SubmissionRepository;
use PHPUnit\Framework\TestCase;

final class RepositoryQueriesTest extends TestCase
{
    private \BFFRM_Coverage_Wpdb $db;

    protected function setUp(): void
    {
        $this->db                                 = new \BFFRM_Coverage_Wpdb();
        $GLOBALS['wpdb']                          = $this->db;
        $GLOBALS['bffrm_test_cache']               = []; // WPMAP-453: FormRepository::find() is now cached across requests.
        $GLOBALS['bffrm_test_options']             = [];
        $GLOBALS['bffrm_test_actions']             = [];
        $GLOBALS['bffrm_test_single_scheduled']    = [];
        unset($GLOBALS['bffrm_test_rand']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['bffrm_test_rand']);
    }

    // ------------------------------------------------------------------ //
    // FormRepository
    // ------------------------------------------------------------------ //

    public function test_find_by_slug_reads_one_active_form_by_slug(): void
    {
        $this->db->row = ['id' => '3', 'slug' => 'contact'];

        $this->assertSame(['id' => '3', 'slug' => 'contact'], (new FormRepository())->find_by_slug('contact'));
        $this->assertSame(["SELECT `id` FROM `wp_bffrm_forms` WHERE `slug` = 'contact' AND `status` = 'active' LIMIT 1"], $this->db->queries);

        $this->db->row = null;
        $this->assertNull((new FormRepository())->find_by_slug('gone'));
    }

    /**
     * WPMAP-453: a second find() for the same ID, in what the object cache
     * represents as the same request or a later one within its TTL, does
     * not repeat the query — the gap TokenEndpoint hits on every anonymous
     * page view that shows a form, looking up the very form the page's own
     * render already looked up (on an separate request it cannot share
     * anything else with).
     */
    public function test_find_is_cached_so_a_repeat_lookup_does_not_query_again(): void
    {
        $this->db->row = ['id' => '6', 'slug' => 'contact'];
        $repo          = new FormRepository();

        $this->assertSame(['id' => '6', 'slug' => 'contact'], $repo->find(6));
        $this->assertCount(1, $this->db->queries, 'control: the first call does query');

        $this->db->row = ['id' => '6', 'slug' => 'changed-since'];
        $this->assertSame(['id' => '6', 'slug' => 'contact'], $repo->find(6), 'the cached answer, not a fresh query');
        $this->assertCount(1, $this->db->queries, 'still one query');
    }

    /**
     * A form ID with no active row is cached too — TokenEndpoint gets this
     * answer for a deleted or never-existing form just as often as a real
     * one, and it costs the same query to produce.
     */
    public function test_a_miss_is_cached_too(): void
    {
        $this->db->row = null;
        $repo          = new FormRepository();

        $this->assertNull($repo->find(404));
        $this->assertCount(1, $this->db->queries);

        $this->db->row = ['id' => '404', 'slug' => 'now-exists'];
        $this->assertNull($repo->find(404), 'still the cached miss');
        $this->assertCount(1, $this->db->queries);
    }

    /**
     * update() and delete() both invalidate the cached row they just wrote,
     * so the next find() for that ID queries again rather than handing back
     * what is now a stale answer.
     */
    public function test_update_invalidates_the_cached_row(): void
    {
        $this->db->row = ['id' => '6', 'title' => 'Old'];
        $repo          = new FormRepository();
        $repo->find(6);

        $repo->update(6, ['title' => 'New']);
        $this->db->row = ['id' => '6', 'title' => 'New'];
        $this->assertSame(['id' => '6', 'title' => 'New'], $repo->find(6));
        $this->assertCount(2, $this->db->queries, 'the row was re-queried, not served stale from the cache');
    }

    public function test_delete_invalidates_the_cached_row(): void
    {
        $this->db->row = ['id' => '6', 'title' => 'Still here'];
        $repo          = new FormRepository();
        $repo->find(6);

        $repo->delete(6);
        $this->db->row = null; // delete() is a soft delete: find() no longer sees it as active.
        $this->assertNull($repo->find(6));
        $this->assertCount(2, $this->db->queries, 'the row was re-queried, not served stale from the cache');
    }

    /**
     * WPMAP-477: resolve_id() turns a shortcode/block's id="" and slug=""
     * attributes into the single numeric ID render_form() needs, slug
     * preferred — a numeric ID is only valid within one environment, so
     * content migrated between dev/staging/production under one must not
     * silently fall back to a different form there.
     */
    public function test_resolve_id_prefers_a_slug_over_an_id(): void
    {
        $this->db->row = ['id' => '9', 'slug' => 'contact'];

        $this->assertSame(9, FormRepository::resolve_id(5, 'contact'), 'the slug wins, not the id given alongside it');
    }

    public function test_resolve_id_falls_back_to_the_id_when_there_is_no_slug(): void
    {
        $this->assertSame(5, FormRepository::resolve_id(5, ''));
        $this->assertSame([], $this->db->queries, 'no slug given: no lookup at all');
    }

    public function test_resolve_id_is_zero_for_a_slug_that_matches_no_active_form_even_with_an_id(): void
    {
        $this->db->row = null;

        $this->assertSame(0, FormRepository::resolve_id(5, 'gone'), 'a stale slug does not silently fall back to the id');
    }

    public function test_all_lists_the_admin_columns_newest_first_with_limit_and_offset(): void
    {
        $this->db->results = [['id' => '2'], ['id' => '1']];

        $this->assertSame([['id' => '2'], ['id' => '1']], (new FormRepository())->all(20, 40));
        $this->assertSame(['SELECT `id`, `slug`, `title`, `status`, `created_at`, `updated_at` FROM `wp_bffrm_forms` WHERE `status` <> \'deleted\' ORDER BY `id` DESC LIMIT 20 OFFSET 40'], $this->db->queries);

        $this->db->results = null;
        $this->assertSame([], (new FormRepository())->all(), 'no rows (a failed query) is an empty list');
        $this->assertStringEndsWith('LIMIT 200 OFFSET 0', end($this->db->queries), 'defaults: 200 from the start');
    }

    public function test_count_counts_every_form(): void
    {
        $this->db->var = '7';

        $this->assertSame(7, (new FormRepository())->count());
        $this->assertSame(["SELECT COUNT(*) FROM `wp_bffrm_forms` WHERE `status` <> 'deleted'"], $this->db->queries);
    }

    public function test_insert_sanitises_each_column_and_returns_the_new_id(): void
    {
        $this->db->insert_id = 12;

        $id = (new FormRepository())->insert(['slug' => 'Sign Up!', 'title' => '  Sign up  ', 'config_json' => '{"fields":[]}', 'status' => 'Draft']);

        $this->assertSame(12, $id);
        $this->assertSame(
            [['wp_bffrm_forms', ['slug' => 'signup', 'title' => 'Sign up', 'config_json' => '{"fields":[]}', 'status' => 'draft'], ['%s', '%s', '%s', '%s']]],
            $this->db->inserts
        );
    }

    public function test_insert_defaults_an_empty_config_and_active_status(): void
    {
        (new FormRepository())->insert([]);

        $this->assertSame(['slug' => '', 'title' => '', 'config_json' => '{}', 'status' => 'active'], $this->db->inserts[0][1]);
    }

    public function test_update_writes_only_the_columns_given(): void
    {
        $repo = new FormRepository();

        $this->assertTrue($repo->update(4, ['title' => ' New ', 'config_json' => '{"a":1}', 'status' => 'Inactive', 'slug' => 'ignored']));
        $this->assertSame(
            ['wp_bffrm_forms', ['title' => 'New', 'config_json' => '{"a":1}', 'status' => 'inactive'], ['id' => 4], ['%s', '%s', '%s'], ['%d']],
            $this->db->updates[0]
        );

        $this->assertTrue($repo->update(4, ['status' => 'active']));
        $this->assertSame([['status' => 'active'], ['%s']], [$this->db->updates[1][1], $this->db->updates[1][3]]);
    }

    public function test_update_with_nothing_to_write_sends_no_query(): void
    {
        $this->assertFalse((new FormRepository())->update(4, ['slug' => 'not-updatable']));
        $this->assertSame([], $this->db->updates);
    }

    public function test_update_and_delete_report_a_failed_query(): void
    {
        $this->db->update_result = false;
        $this->assertFalse((new FormRepository())->update(4, ['title' => 'x']));
        $this->assertFalse((new FormRepository())->delete(4));

        $this->db->update_result = 0; // Zero rows changed is not a failure.
        $this->assertTrue((new FormRepository())->delete(4));
    }

    public function test_delete_is_a_soft_delete(): void
    {
        $this->assertTrue((new FormRepository())->delete(9));
        $this->assertSame([['wp_bffrm_forms', ['status' => 'deleted'], ['id' => 9], ['%s'], ['%d']]], $this->db->updates);
    }

    // ------------------------------------------------------------------ //
    // SubmissionRepository
    // ------------------------------------------------------------------ //

    public function test_insert_writes_every_column_in_order_with_its_format(): void
    {
        $this->db->insert_id = 31;

        $id = (new SubmissionRepository())->insert([
            'form_id'               => '5',
            'email'                 => 'jane@example.test',
            'email_hash'            => 'eh',
            'ip_hash'               => 'ih',
            'user_agent_hash'       => 'uh',
            'user_id'               => '2',
            'status'                => 'NEW',
            'payload_plaintext'     => '{"name":"Jane"}',
            'consent_text_snapshot' => 'I agree',
            'consent_given_at'      => '2026-11-28 10:00:00',
        ]);

        $this->assertSame(31, $id);
        $this->assertSame([[
            'wp_bffrm_submissions',
            [
                'form_id'               => 5,
                'email'                 => 'jane@example.test',
                'email_hash'            => 'eh',
                'ip_hash'               => 'ih',
                'user_agent_hash'       => 'uh',
                'user_id'               => 2,
                'status'                => 'new',
                'payload_plaintext'     => '{"name":"Jane"}',
                'consent_text_snapshot' => 'I agree',
                'consent_given_at'      => '2026-11-28 10:00:00',
            ],
            ['%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s'],
        ]], $this->db->inserts);
    }

    public function test_insert_of_a_bare_row_keeps_nulls_and_an_empty_ip_hash(): void
    {
        (new SubmissionRepository())->insert([]);

        $this->assertSame(
            ['form_id' => 0, 'email' => null, 'email_hash' => null, 'ip_hash' => '', 'user_agent_hash' => null, 'user_id' => null, 'status' => 'new', 'payload_plaintext' => null, 'consent_text_snapshot' => null, 'consent_given_at' => null],
            $this->db->inserts[0][1]
        );
    }

    public function test_recent_selects_the_list_columns_for_one_form_or_all(): void
    {
        $this->db->results = [['id' => '8']];
        $repo              = new SubmissionRepository();

        $this->assertSame([['id' => '8']], $repo->recent(50, 100, 3));
        $this->assertSame([['id' => '8']], $repo->recent(50, 0));
        $this->assertSame([
            "SELECT s.`id`, s.`form_id`, s.`email`, s.`status`, s.`submitted_at`, f.title AS form_title FROM `wp_bffrm_submissions` s LEFT JOIN `wp_bffrm_forms` f ON f.id = s.form_id WHERE s.form_id = 3 ORDER BY s.submitted_at DESC LIMIT 50 OFFSET 100",
            "SELECT s.`id`, s.`form_id`, s.`email`, s.`status`, s.`submitted_at`, f.title AS form_title FROM `wp_bffrm_submissions` s LEFT JOIN `wp_bffrm_forms` f ON f.id = s.form_id ORDER BY s.submitted_at DESC LIMIT 50 OFFSET 0",
        ], $this->db->queries);

        $this->db->results = null;
        $this->assertSame([], $repo->recent(), 'a failed query is an empty list');
        $this->assertStringEndsWith('LIMIT 200 OFFSET 0', end($this->db->queries));
    }

    public function test_count_counts_one_form_or_all(): void
    {
        $this->db->var = static fn (string $q): string => str_contains($q, 'form_id') ? '4' : '10';
        $repo          = new SubmissionRepository();

        $this->assertSame(4, $repo->count(6));
        $this->assertSame(10, $repo->count());
        $this->assertSame(['SELECT COUNT(*) FROM `wp_bffrm_submissions` WHERE `form_id` = 6', 'SELECT COUNT(*) FROM `wp_bffrm_submissions` '], $this->db->queries);
    }

    /**
     * WPMAP-460: with a cap, the scan itself is bounded (a LIMIT inside
     * the subquery, not just the answer folded down afterwards) — a form
     * with hundreds of thousands of rows must not cost a full table scan
     * just to report a page count.
     */
    public function test_count_with_a_cap_bounds_the_scan_itself(): void
    {
        $this->db->var = '10000';
        $repo          = new SubmissionRepository();

        $this->assertSame(10000, $repo->count(6, 10000));
        $this->assertSame(
            ['SELECT COUNT(*) FROM ( SELECT 1 FROM `wp_bffrm_submissions` WHERE `form_id` = 6 LIMIT 10000 ) t'],
            $this->db->queries
        );
    }

    public function test_update_status_sanitises_the_status_and_reports_failure(): void
    {
        $repo = new SubmissionRepository();

        $this->assertTrue($repo->update_status(11, 'Read!'));
        $this->assertSame([['wp_bffrm_submissions', ['status' => 'read'], ['id' => 11], ['%s'], ['%d']]], $this->db->updates);

        $this->db->update_result = false;
        $this->assertFalse($repo->update_status(11, 'read'));
    }

    // ------------------------------------------------------------------ //
    // RateLimiter and AuditLogger
    // ------------------------------------------------------------------ //

    public function test_one_request_in_a_hundred_prunes_expired_rate_limit_rows(): void
    {
        $this->db->var = '1';

        $GLOBALS['bffrm_test_rand'] = 2;
        (new RateLimiter(5))->is_limited('hash', 3);
        $this->assertCount(2, $this->db->queries, 'control: upsert and read-back only');

        $GLOBALS['bffrm_test_rand'] = 1;
        $this->assertFalse((new RateLimiter(5))->is_limited('hash', 3));
        $this->assertSame('DELETE FROM `wp_bffrm_rate_limits` WHERE `expires_at` < UTC_TIMESTAMP() LIMIT 500', end($this->db->queries));
        $this->assertCount(5, $this->db->queries);
    }

    public function test_audit_retention_of_zero_days_prunes_nothing(): void
    {
        $GLOBALS['bffrm_test_options']['bffrm_settings'] = ['audit_retention_days' => 0];

        $this->assertSame(0, (new AuditLogger())->prune());
        $this->assertSame([], $this->db->queries);

        $GLOBALS['bffrm_test_options']['bffrm_settings'] = ['audit_retention_days' => 30];
        $calls                                           = 0;
        // WPMAP-457: prune() now loops batches until one deletes nothing;
        // answer 6 once, then 0, so the loop ends after a single batch.
        $this->db->query_result = static function () use (&$calls) {
            return 0 === $calls++ ? 6 : 0;
        };
        $this->assertSame(6, (new AuditLogger())->prune(), 'control: a retention window prunes, returning the rows deleted');
        $this->assertSame([
            'DELETE FROM `wp_bffrm_audit_log` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 30 DAY) LIMIT 1000',
            'DELETE FROM `wp_bffrm_audit_log` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 30 DAY) LIMIT 1000',
        ], $this->db->queries, 'a second batch confirms nothing more to delete, then the loop stops');
        $this->assertSame([], $GLOBALS['bffrm_test_single_scheduled'], 'the backlog drained in this run: nothing to reschedule');
    }

    /**
     * WPMAP-457: a backlog bigger than one batch is drained within the
     * same run (not just one capped DELETE per daily tick), and if the
     * batch cap is reached while still deleting rows, a follow-up run is
     * booked soon rather than waiting for tomorrow's tick.
     */
    public function test_a_backlog_of_several_batches_drains_in_one_run(): void
    {
        $GLOBALS['bffrm_test_options']['bffrm_settings'] = ['audit_retention_days' => 30];
        $calls                                           = 0;
        // Three full batches, then nothing: the backlog drains inside
        // this run without hitting the batch cap, so nothing reschedules.
        $this->db->query_result = static function () use (&$calls) {
            return ++$calls <= 3 ? 1000 : 0;
        };

        $this->assertSame(3000, (new AuditLogger())->prune(), 'the total across every batch this run made');
        $this->assertCount(4, $this->db->queries, 'three full batches, plus the confirming empty one');
        $this->assertSame([], $GLOBALS['bffrm_test_single_scheduled'], 'drained within the batch cap: nothing to reschedule');
    }

    /**
     * When every batch this run tries still deletes a full 1000 rows (the
     * batch cap is reached, not a natural "nothing left" stop), a backlog
     * likely remains — a follow-up run is booked rather than silently
     * leaving it for tomorrow.
     */
    public function test_a_backlog_still_full_at_the_batch_cap_reschedules_a_follow_up_run(): void
    {
        $GLOBALS['bffrm_test_options']['bffrm_settings'] = ['audit_retention_days' => 30];
        $this->db->query_result                          = 1000; // every batch still full

        (new AuditLogger())->prune();

        $this->assertCount(1, $GLOBALS['bffrm_test_single_scheduled'], 'a follow-up run is booked');
        $this->assertSame('bffrm_prune_audit_log', $GLOBALS['bffrm_test_single_scheduled'][0][1]);
        $this->assertGreaterThan(time(), $GLOBALS['bffrm_test_single_scheduled'][0][0], 'soon, not on tomorrow\'s daily tick');
    }
}
