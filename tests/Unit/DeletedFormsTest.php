<?php
/**
 * A deleted form is kept (its submissions still point at it) but it is out
 * of service: it is not served, and it no longer appears in the forms list,
 * the WP-CLI list or the form count.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\FormRepository;
use PHPUnit\Framework\TestCase;

final class DeletedFormsTest extends TestCase {

	private \BFFRM_Coverage_Wpdb $db;

	protected function setUp(): void {
		$this->db                    = new \BFFRM_Coverage_Wpdb();
		$GLOBALS['wpdb']             = $this->db;
		$GLOBALS['bffrm_test_cache'] = []; // WPMAP-453: FormRepository::find() is now cached across requests.
	}

	public function test_the_list_leaves_deleted_forms_out(): void {
		( new FormRepository() )->all( 20, 40 );

		$this->assertSame( [ "SELECT `id`, `slug`, `title`, `status`, `created_at`, `updated_at` FROM `wp_bffrm_forms` WHERE `status` <> 'deleted' ORDER BY `id` DESC LIMIT 20 OFFSET 40" ], $this->db->queries );
	}

	public function test_the_count_leaves_deleted_forms_out(): void {
		( new FormRepository() )->count();

		$this->assertSame( [ "SELECT COUNT(*) FROM `wp_bffrm_forms` WHERE `status` <> 'deleted'" ], $this->db->queries );
	}
}
