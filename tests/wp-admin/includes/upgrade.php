<?php
/**
 * Test fixture at core's path: Installer::install_tables() requires
 * ABSPATH . 'wp-admin/includes/upgrade.php' (ABSPATH is tests/) for
 * dbDelta(). Here dbDelta() records each statement in
 * $GLOBALS['bffrm_test_dbdelta'].
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

// phpcs:ignoreFile -- test fixture.

if ( ! function_exists( 'dbDelta' ) ) {
	function dbDelta( $queries = '', $execute = true ) {
		$GLOBALS['bffrm_test_dbdelta'][] = $queries;
		return [];
	}
}
