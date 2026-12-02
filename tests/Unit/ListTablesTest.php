<?php
/**
 * The forms and submissions list tables: their columns, what each cell
 * prints (escaped), the rows and pagination they load, and the two guards
 * each file runs when it is first loaded (a direct request exits; core's
 * WP_List_Table is required when it is not loaded yet) (WPMAP-441).
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\Admin\FormsListTable;
use BlueFairy\Forms\Admin\SubmissionsListTable;
use BlueFairy\Forms\FormRepository;
use BlueFairy\Forms\SubmissionRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListTablesTest extends TestCase
{
    private \BFFRM_Coverage_Wpdb $db;

    protected function setUp(): void
    {
        $this->db                    = new \BFFRM_Coverage_Wpdb();
        $GLOBALS['wpdb']             = $this->db;
        $GLOBALS['bffrm_test_cache'] = []; // WPMAP-453: FormRepository::find() is now cached across requests.
        unset($GLOBALS['bffrm_test_pagenum']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['bffrm_test_pagenum']);
        $_GET = [];
        $_GET = [];
    }

    private static function sortable(object $table): array
    {
        return (new \ReflectionMethod($table, 'get_sortable_columns'))->invoke($table);
    }

    // ------------------------------------------------------------------ //
    // FormsListTable
    // ------------------------------------------------------------------ //

    public function test_the_forms_table_is_set_up_for_forms(): void
    {
        $table = new FormsListTable(new FormRepository());

        $this->assertSame(['singular' => 'form', 'plural' => 'forms', 'ajax' => false], $table->_args);
        $this->assertSame(
            ['id' => 'ID', 'title' => 'Title', 'shortcode' => 'Shortcode', 'slug' => 'Slug', 'status' => 'Status', 'created_at' => 'Created', 'actions' => 'Actions'],
            $table->get_columns()
        );
        $this->assertSame(
            ['id' => ['id', true], 'title' => ['title', false], 'status' => ['status', false], 'created_at' => ['created_at', false]],
            self::sortable($table)
        );
    }

    public function test_the_forms_table_loads_every_form(): void
    {
        $this->db->results = [['id' => '2', 'title' => 'B'], ['id' => '1', 'title' => 'A']];
        $table             = new FormsListTable(new FormRepository());

        $table->prepare_items();

        $this->assertSame([['id' => '2', 'title' => 'B'], ['id' => '1', 'title' => 'A']], $table->items);
        $this->assertSame([$table->get_columns(), [], self::sortable($table)], $table->_column_headers);
        $this->assertStringEndsWith('LIMIT 200 OFFSET 0', $this->db->queries[0]);
    }

    public function test_the_forms_table_cells(): void
    {
        $table = new FormsListTable(new FormRepository());
        $row   = ['id' => '7', 'title' => 'Tea & <Cake>', 'slug' => 'tea', 'status' => 'active'];

        $this->assertSame('Tea &amp; &lt;Cake&gt;', $table->column_default($row, 'title'));
        $this->assertSame('', $table->column_default($row, 'missing'));
        $this->assertSame('<code>[bluefairy_form id="7"]</code>', $table->column_shortcode($row));
        $this->assertSame('<code>[bluefairy_form id="0"]</code>', $table->column_shortcode([]));
        $this->assertSame('<a href="https://example.test/wp-admin/tools.php?page=bffrm-submissions&amp;form_id=7">View Submissions</a>', $table->column_actions($row));
        $this->assertSame('<span class="bffrm-status-active">active</span>', $table->column_status($row));
        $this->assertSame('<span class="bffrm-status-inactive">deleted</span>', $table->column_status(['status' => 'deleted']));
        $this->assertSame('<span class="bffrm-status-inactive"></span>', $table->column_status([]));

        $edit   = 'https://example.test/wp-admin/tools.php?page=bffrm-forms&amp;bffrm_action=edit&amp;form_id=7';
        $delete = 'https://example.test/wp-admin/tools.php?page=bffrm-forms&amp;bffrm_action=delete&amp;form_id=7&amp;_wpnonce=nonce-bffrm_delete_form';
        $this->assertSame(
            '<strong><a href="' . $edit . '">Tea &amp; &lt;Cake&gt;</a></strong>'
            . '<div class="row-actions">'
            . '<a href="' . $edit . '">Edit</a>'
            . ' | '
            . '<a href="' . $delete . '" class="submitdelete" onclick="return confirm(\'Delete this form?\')">Delete</a>'
            . '</div>',
            $table->column_title($row)
        );
    }

    // ------------------------------------------------------------------ //
    // SubmissionsListTable
    // ------------------------------------------------------------------ //

    public function test_the_submissions_table_is_set_up_for_submissions(): void
    {
        $table = new SubmissionsListTable(new SubmissionRepository());

        $this->assertSame(['singular' => 'submission', 'plural' => 'submissions', 'ajax' => false], $table->_args);
        $this->assertSame(
            ['id' => 'ID', 'form_title' => 'Form', 'submitted_at' => 'Submitted At', 'email' => 'Email', 'status' => 'Status', 'view' => 'View'],
            $table->get_columns()
        );
        $this->assertSame(['submitted_at' => ['submitted_at', true], 'id' => ['id', false]], self::sortable($table));
    }

    /** @return array<string, array{0: int, 1: int, 2: string, 3: int}> */
    public static function pages(): array
    {
        return [
            'page 1 of all forms, 120 rows' => [1, 0, '120', 3],
            'page 3 of form 4, 101 rows'    => [3, 4, '101', 3],
            'no rows'                       => [1, 0, '0', 0],
        ];
    }

    #[DataProvider('pages')]
    public function test_the_submissions_table_loads_a_page_of_fifty(int $page, int $form_id, string $total, int $pages): void
    {
        $GLOBALS['bffrm_test_pagenum'] = $page;
        $this->db->results             = [['id' => '9']];
        $this->db->var                 = $total;
        $table                         = new SubmissionsListTable(new SubmissionRepository(), $form_id);

        $table->prepare_items();

        $this->assertSame([['id' => '9']], $table->items);
        $this->assertSame(['total_items' => (int) $total, 'per_page' => 50, 'total_pages' => $pages], $table->pagination_args);
        $this->assertSame([$table->get_columns(), [], self::sortable($table)], $table->_column_headers);
        $this->assertStringEndsWith('LIMIT 50 OFFSET ' . (($page - 1) * 50), $this->db->queries[0]);
        $this->assertSame($form_id > 0, str_contains($this->db->queries[0], 'WHERE s.form_id = ' . $form_id), 'rows of the table\'s form');
        $this->assertSame($form_id > 0, str_contains($this->db->queries[1], 'WHERE `form_id` = ' . $form_id), 'and its count');
    }

    public function test_the_submissions_table_cells(): void
    {
        $table = new SubmissionsListTable(new SubmissionRepository());

        $this->assertSame('Tea &amp; Cake', $table->column_default(['form_title' => 'Tea & Cake'], 'form_title'));
        $this->assertSame('', $table->column_default([], 'form_title'));
        $this->assertSame('jane&amp;co@example.test', $table->column_email(['email' => 'jane&co@example.test']));
        $this->assertSame('<em>(no email)</em>', $table->column_email(['email' => '']));
        $this->assertSame('<em>(no email)</em>', $table->column_email([]));
        $this->assertSame('<span class="bffrm-status-erased">erased</span>', $table->column_status(['status' => 'erased']));
        $this->assertSame('<span class="bffrm-status-new">new</span>', $table->column_status([]), 'no status reads as new');
        $this->assertSame('<span class="bffrm-status-badscript">bad &quot;script&quot;</span>', $table->column_status(['status' => 'bad "script"']), 'the class is sanitised, the text escaped');
        $this->assertSame('<a href="https://example.test/wp-admin/tools.php?page=bffrm-submissions&amp;submission_id=12">View</a>', $table->column_view(['id' => '12']));
    }

    // ------------------------------------------------------------------ //
    // Loading the files
    // ------------------------------------------------------------------ //

    /** @return array<string, array{0: string}> */
    public static function table_files(): array
    {
        return [
            'FormsListTable'       => ['includes/Admin/FormsListTable.php'],
            'SubmissionsListTable' => ['includes/Admin/SubmissionsListTable.php'],
        ];
    }

    #[DataProvider('table_files')]
    public function test_a_direct_request_for_the_file_exits_before_declaring_anything(string $file): void
    {
        [$status, $output, $json] = bffrm_load_probe(dirname(__DIR__, 2) . '/' . $file, '');

        $this->assertSame([0, ''], [$status, $output], 'exited, silently, at the ABSPATH guard');
        bffrm_probe_keep($json);
    }

    #[DataProvider('table_files')]
    public function test_loading_the_file_requires_cores_list_table_when_missing(string $file): void
    {
        [$status, $output, $json] = bffrm_load_probe(dirname(__DIR__, 2) . '/' . $file, dirname(__DIR__) . '/');

        $this->assertSame([0, 'NOT-EXITED WP_List_Table'], [$status, $output], 'loaded, with WP_List_Table from ABSPATH/wp-admin/includes/');
        bffrm_probe_keep($json);
    }

    // ------------------------------------------------------------------ //
    // WPMAP-484 (L6): the sortable headers sort
    // ------------------------------------------------------------------ //

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function forms_sorting(): array
    {
        return [
            'created, ascending'            => ['created_at', 'asc', 'ORDER BY `created_at` ASC LIMIT'],
            'id, upper-case direction'      => ['id', 'DESC', 'ORDER BY `id` DESC LIMIT'],
            'title, no direction: DESC'     => ['title', '', 'ORDER BY `title` DESC LIMIT'],
            'unlisted column: default'      => ['slug', 'asc', 'ORDER BY `id` ASC LIMIT'],
            'injection: default column'     => ['id; SELECT SLEEP(9)', 'asc', 'ORDER BY `id` ASC LIMIT'],
            'bad direction: DESC'           => ['created_at', 'sideways', 'ORDER BY `created_at` DESC LIMIT'],
            'nothing sent: the old default' => ['', '', 'ORDER BY `id` DESC LIMIT'],
        ];
    }

    #[DataProvider('forms_sorting')]
    public function test_the_forms_table_sorts_by_a_sortable_header_only(string $orderby, string $order, string $expected): void
    {
        $_GET = ['orderby' => $orderby, 'order' => $order];

        (new FormsListTable(new FormRepository()))->prepare_items();

        $this->assertStringContainsString($expected, $this->db->queries[0]);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function submissions_sorting(): array
    {
        return [
            'id, ascending'                 => ['id', 'asc', 'ORDER BY s.id ASC LIMIT'],
            'submitted, ascending'          => ['submitted_at', 'ASC', 'ORDER BY s.submitted_at ASC LIMIT'],
            'unlisted column: default'      => ['email', 'asc', 'ORDER BY s.submitted_at ASC LIMIT'],
            'injection: default column'     => ['id; SELECT SLEEP(9)', 'desc', 'ORDER BY s.submitted_at DESC LIMIT'],
            'bad direction: DESC'           => ['id', 'sideways', 'ORDER BY s.id DESC LIMIT'],
            'nothing sent: the old default' => ['', '', 'ORDER BY s.submitted_at DESC LIMIT'],
        ];
    }

    #[DataProvider('submissions_sorting')]
    public function test_the_submissions_table_sorts_by_a_sortable_header_only(string $orderby, string $order, string $expected): void
    {
        $_GET = ['orderby' => $orderby, 'order' => $order];

        (new SubmissionsListTable(new SubmissionRepository()))->prepare_items();
        $all = $this->db->queries[0];
        $this->db->queries = [];
        (new SubmissionsListTable(new SubmissionRepository(), 5))->prepare_items();

        $this->assertStringContainsString($expected, $all, 'all forms');
        $this->assertStringContainsString($expected, $this->db->queries[0], 'one form');
    }

    public function test_other_callers_of_the_repositories_keep_the_old_order(): void
    {
        (new FormRepository())->all();
        (new SubmissionRepository())->recent();
        (new SubmissionRepository())->recent(10, 0, 3);

        $this->assertStringContainsString('ORDER BY `id` DESC LIMIT 200', $this->db->queries[0]);
        $this->assertStringContainsString('ORDER BY s.submitted_at DESC LIMIT 200', $this->db->queries[1]);
        $this->assertStringContainsString('ORDER BY s.submitted_at DESC LIMIT 10', $this->db->queries[2]);
    }
}
