<?php
/**
 * wp bluefairy-forms list-forms and doctor: exactly what each prints for a
 * healthy install, a broken one and an empty one (WPMAP-441).
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\Cli\CliCommands;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class CliCommandsTest extends TestCase
{
    private const FORMS = [
        ['id' => '3', 'slug' => 'b', 'title' => 'B', 'status' => 'active', 'created_at' => '2026-11-02', 'updated_at' => '2026-11-02'],
        ['id' => '1', 'slug' => 'a', 'title' => 'A', 'status' => 'active', 'created_at' => '2026-11-01', 'updated_at' => '2026-11-01'],
    ];

    private \BFFRM_Coverage_Wpdb $db;

    protected function setUp(): void
    {
        $this->db                      = new \BFFRM_Coverage_Wpdb();
        $GLOBALS['wpdb']               = $this->db;
        $GLOBALS['bffrm_test_cli']     = [];
        $GLOBALS['bffrm_test_options'] = [];
    }

    public function test_list_forms_hands_the_rows_to_the_formatter(): void
    {
        $this->db->results = self::FORMS;

        (new CliCommands())->list_forms([], ['format' => 'json']);
        (new CliCommands())->list_forms([], []);

        $fields = ['id', 'title', 'slug', 'status', 'created_at'];
        $this->assertSame([['format_items', 'json', self::FORMS, $fields], ['format_items', 'table', self::FORMS, $fields]], $GLOBALS['bffrm_test_cli'], 'json as asked; table by default');
        $this->assertStringEndsWith('LIMIT 500 OFFSET 0', $this->db->queries[0]);
    }

    public function test_list_forms_prints_ids_itself_space_separated(): void
    {
        $this->db->results = self::FORMS;

        ob_start();
        (new CliCommands())->list_forms([], ['format' => 'ids']);
        $this->assertSame('3 1', (string) ob_get_clean());
        $this->assertSame([], $GLOBALS['bffrm_test_cli'], 'not through the formatter, which prints "Array"');
    }

    public function test_list_forms_with_no_forms_says_so(): void
    {
        $this->db->results = [];

        (new CliCommands())->list_forms([], ['format' => 'ids']);

        $this->assertSame([['line', 'No forms found.']], $GLOBALS['bffrm_test_cli']);
    }

    public function test_doctor_on_a_healthy_install(): void
    {
        $this->db->var = static fn (string $q): string => str_starts_with($q, 'SHOW TABLES') ? (string) preg_replace("/^SHOW TABLES LIKE '(.*)'$/", '$1', $q) : '2';
        $GLOBALS['bffrm_test_options'] = ['bffrm_ip_hmac_key' => str_repeat('a', 64), 'bffrm_settings' => ['enabled' => true]];

        (new CliCommands())->doctor([], []);

        $this->assertSame(
            [
                ['line', 'BlueFairy Forms — Doctor Report'],
                ['line', '================================'],
                ['success', 'Table exists: wp_bffrm_forms'],
                ['success', 'Table exists: wp_bffrm_submissions'],
                ['success', 'Table exists: wp_bffrm_rate_limits'],
                ['success', 'Table exists: wp_bffrm_audit_log'],
                ['success', 'HMAC key is set (64 chars).'],
                ['success', 'Settings option is present.'],
                ['warning', 'BlueFairy Anti-Spam not active — using built-in fallback spam protection.'],
                ['line', 'Forms in database: 2'],
                ['line', ''],
                ['success', 'All checks passed.'],
            ],
            $GLOBALS['bffrm_test_cli']
        );
        $this->assertSame("SHOW TABLES LIKE 'wp_bffrm_forms'", $this->db->queries[0]);
        $this->assertSame("SELECT COUNT(*) FROM `wp_bffrm_forms` WHERE `status` <> 'deleted'", end($this->db->queries));
    }

    public function test_doctor_on_a_broken_install_names_each_problem_without_exiting(): void
    {
        $this->db->var = static fn (string $q): ?string => str_contains($q, 'rate_limits') ? 'wp_bffrm_rate_limits' : (str_starts_with($q, 'SHOW') ? null : '0');

        (new CliCommands())->doctor([], []);

        $this->assertSame(
            [
                ['line', 'BlueFairy Forms — Doctor Report'],
                ['line', '================================'],
                ['error', 'Table MISSING: wp_bffrm_forms', false],
                ['error', 'Table MISSING: wp_bffrm_submissions', false],
                ['success', 'Table exists: wp_bffrm_rate_limits'],
                ['error', 'Table MISSING: wp_bffrm_audit_log', false],
                ['error', 'HMAC key is missing. Run wp plugin deactivate bluefairy-forms && wp plugin activate bluefairy-forms to regenerate.', false],
                ['error', 'Settings option is missing.', false],
                ['warning', 'BlueFairy Anti-Spam not active — using built-in fallback spam protection.'],
                ['line', 'Forms in database: 0'],
                ['line', ''],
                ['warning', 'Some checks failed — see errors above.'],
            ],
            $GLOBALS['bffrm_test_cli']
        );
    }

    /** @return array<string, array{0: string}> */
    public static function single_failures(): array
    {
        return [
            'one table missing' => ['table'],
            'no HMAC key'       => ['key'],
            'no settings'       => ['settings'],
        ];
    }

    #[DataProvider('single_failures')]
    public function test_any_one_failed_check_alone_fails_the_summary(string $broken): void
    {
        $this->db->var = static fn (string $q): string => str_starts_with($q, 'SHOW TABLES')
            ? ('table' === $broken && str_contains($q, 'audit_log') ? '' : (string) preg_replace("/^SHOW TABLES LIKE '(.*)'$/", '$1', $q))
            : '1';
        $GLOBALS['bffrm_test_options'] = array_filter([
            'bffrm_ip_hmac_key' => 'key' === $broken ? null : 'k',
            'bffrm_settings'    => 'settings' === $broken ? null : [],
        ], static fn ($v): bool => null !== $v);

        (new CliCommands())->doctor([], []);

        $this->assertSame(1, count(array_filter($GLOBALS['bffrm_test_cli'], static fn (array $c): bool => 'error' === $c[0])), 'control: exactly the one check failed');
        $this->assertSame(['warning', 'Some checks failed — see errors above.'], end($GLOBALS['bffrm_test_cli']));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_doctor_reports_anti_spam_when_it_is_active(): void
    {
        define('BFAS_VERSION', '1.1.4');

        (new CliCommands())->doctor([], []);

        $this->assertContains(['success', 'BlueFairy Anti-Spam is active — enhanced spam protection enabled.'], $GLOBALS['bffrm_test_cli']);
        $this->assertNotContains(['warning', 'BlueFairy Anti-Spam not active — using built-in fallback spam protection.'], $GLOBALS['bffrm_test_cli']);
    }
}
