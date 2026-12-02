<?php
/**
 * Tools > BlueFairy Forms: the list, Add New, Edit and Delete, and the 1.2.0
 * save-time check (bffrm_validate_form_config): a config an add-on refuses is
 * not saved, the reasons are shown escaped, and the editor keeps what the
 * admin typed.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\Admin\FormsListPage;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/cache-stubs.php';

final class FormsListPageTest extends TestCase {

	private const VALID = '{"schema_version":"1.0","fields":[{"id":"a","type":"text","label":"A"}]}';

	protected function setUp(): void {
		$GLOBALS['wpdb']                   = new \BFFRM_Coverage_Wpdb();
		$GLOBALS['wpdb']->insert_id        = 12;
		$GLOBALS['bffrm_test_cache']       = []; // WPMAP-453: FormRepository::find() is now cached across requests.
		$GLOBALS['bffrm_test_caps']        = [ 'manage_options' => true ];
		$GLOBALS['bffrm_test_filters']     = [];
		$GLOBALS['bffrm_test_options']     = [];
		$GLOBALS['bffrm_test_scripts']     = [];
		$GLOBALS['bffrm_test_registered_scripts'] = [];
		$GLOBALS['bffrm_test_inline_scripts']     = [];
		$GLOBALS['bffrm_test_redirects']   = [];
		$GLOBALS['bffrm_test_code_editor'] = false;
		$_GET                              = [];
		$_POST                             = [];
	}

	protected function tearDown(): void {
		$_GET                          = [];
		$_POST                         = [];
		$GLOBALS['bffrm_test_caps']    = [];
		$GLOBALS['bffrm_test_filters'] = [];
	}

	/** Render the screen; return [output, redirect or null]. */
	private static function page(): array {
		ob_start();
		try {
			( new FormsListPage() )->render();
		} catch ( \BFFRM_Test_Redirect $r ) {
			ob_end_clean();
			return [ '', $r->getMessage() ];
		} catch ( \Throwable $e ) {
			ob_end_clean();
			throw $e;
		}
		return [ (string) ob_get_clean(), null ];
	}

	/** @return array<int, array<int, mixed>> The $wpdb->insert() calls into the forms table. */
	private static function form_inserts(): array {
		return array_values( array_filter( $GLOBALS['wpdb']->inserts, static fn ( array $i ): bool => 'wp_bffrm_forms' === $i[0] ) );
	}

	private static function refuse( string ...$reasons ): void {
		$GLOBALS['bffrm_test_filters']['bffrm_validate_form_config'][] = static fn ( array $errors ): array => array_merge( $errors, $reasons );
	}

	public function test_without_the_capability_the_screen_dies(): void {
		$GLOBALS['bffrm_test_caps'] = [];

		$this->expectException( \BFFRM_Test_Die::class );
		$this->expectExceptionMessage( 'You do not have permission to access this page.' );
		self::page();
	}

	public function test_the_list_and_its_notices(): void {
		$GLOBALS['wpdb']->results = [];
		[ $html ] = self::page();
		$this->assertStringContainsString( '<table class="wp-list-table"', $html );
		$this->assertStringContainsString( 'tools.php?page=bffrm-forms&amp;bffrm_action=new', $html );
		$this->assertStringNotContainsString( 'notice-success', $html );

		foreach ( [ 'created' => 'Form created.', 'updated' => 'Form updated.', 'deleted' => 'Form deleted.' ] as $msg => $text ) {
			$_GET = [ 'bffrm_msg' => $msg ];
			$this->assertStringContainsString( '<div class="notice notice-success is-dismissible"><p>' . $text . '</p></div>', self::page()[0] );
		}
		$_GET = [ 'bffrm_msg' => 'bogus' ];
		$this->assertStringNotContainsString( 'notice-success', self::page()[0] );
	}

	public function test_add_new_shows_the_starter_config_and_the_slug_field(): void {
		$GLOBALS['bffrm_test_code_editor'] = [ 'codemirror' => [ 'mode' => 'json' ] ];
		$_GET                              = [ 'bffrm_action' => 'new' ];

		[ $html ] = self::page();

		$this->assertStringContainsString( '<h2>New Form</h2>', $html );
		$this->assertStringContainsString( 'id="bffrm_slug"', $html );
		$this->assertStringContainsString( '<button>Create Form</button>', $html );
		$this->assertStringContainsString( '&quot;id&quot;: &quot;message&quot;', $html, 'the starter config, pretty-printed' );
		// WPMAP-473: the editor-init call is now a registered script's
		// inline body (wp_add_inline_script), not text inside $html.
		$this->assertStringNotContainsString( '<script>', $html, 'no bare inline <script> tag is printed from PHP any more' );
		$this->assertSame( 'jQuery(function ($) { wp.codeEditor.initialize(document.getElementById(\'bffrm_config\'), {"codemirror":{"mode":"json"}}); });', $GLOBALS['bffrm_test_inline_scripts']['code-editor'][0][0] ?? null );
		$this->assertSame( 'after', $GLOBALS['bffrm_test_inline_scripts']['code-editor'][0][1] ?? null );
		$this->assertSame( 'wp-theme-plugin-editor', $GLOBALS['bffrm_test_scripts'][0][0] );
	}

	public function test_a_valid_new_form_is_created(): void {
		$_GET  = [ 'bffrm_action' => 'new' ];
		$_POST = [ 'bffrm_save_form' => '1', 'bffrm_title' => 'Quote', 'bffrm_slug' => 'quote', 'bffrm_config' => self::VALID ];

		[ , $redirect ] = self::page();

		$this->assertSame( 'https://example.test/wp-admin/tools.php?page=bffrm-forms&bffrm_msg=created', $redirect );
		$row = self::form_inserts()[0][1];
		$this->assertSame( [ 'Quote', 'quote', self::VALID ], [ $row['title'], $row['slug'], $row['config_json'] ] );
	}

	public function test_invalid_json_on_add_new_is_not_saved_and_the_typing_is_kept(): void {
		$_GET  = [ 'bffrm_action' => 'new' ];
		$_POST = [ 'bffrm_save_form' => '1', 'bffrm_title' => 'Quote', 'bffrm_slug' => 'quote', 'bffrm_config' => '{oops' ];

		[ $html ] = self::page();

		$this->assertStringContainsString( 'Invalid JSON in config.', $html );
		$this->assertSame( [], self::form_inserts() );
		$this->assertStringContainsString( '>{oops</textarea>', $html );
		$this->assertStringContainsString( 'value="Quote"', $html );
		$this->assertStringContainsString( 'id="bffrm_slug" name="bffrm_slug" value="quote"', $html );
		$this->assertStringContainsString( '<h2>New Form</h2>', $html, 'still Add New, with a title typed' );
	}

	public function test_a_refused_new_config_is_not_saved_and_the_reasons_are_shown_escaped(): void {
		self::refuse( 'Field "b": show_if names a later field <a>.', '' );
		$GLOBALS['bffrm_test_filters']['bffrm_validate_form_config'][] = static fn ( array $e ): array => array_merge( $e, [ [ 'nested' ], 7 ] );
		$_GET  = [ 'bffrm_action' => 'new' ];
		$_POST = [ 'bffrm_save_form' => '1', 'bffrm_title' => 'Quote', 'bffrm_slug' => 'quote', 'bffrm_config' => self::VALID ];

		[ $html, $redirect ] = self::page();

		$this->assertNull( $redirect );
		$this->assertSame( [], self::form_inserts() );
		$this->assertStringContainsString(
			'<div class="notice notice-error" role="alert"><p>The form was not saved:</p><ul><li>Field &quot;b&quot;: show_if names a later field &lt;a&gt;.</li><li>7</li></ul></div>',
			$html,
			'escaped; an empty reason and a non-scalar are dropped'
		);
		$this->assertStringContainsString( '&quot;id&quot;: &quot;a&quot;', $html, 'the posted config, not the starter one' );
		$this->assertStringNotContainsString( '&quot;message&quot;', $html );
	}

	/**
	 * WPMAP-492: insert() returns 0 (nothing written) when the unique slug
	 * index refuses the row — the old code logged form.created and redirected
	 * as "Form created." regardless, telling the admin a form existed that
	 * did not.
	 */
	public function test_a_duplicate_slug_on_add_new_is_not_reported_as_created(): void {
		$GLOBALS['wpdb']->insert_id = 0;
		$_GET                       = [ 'bffrm_action' => 'new' ];
		$_POST                      = [ 'bffrm_save_form' => '1', 'bffrm_title' => 'Quote', 'bffrm_slug' => 'quote', 'bffrm_config' => self::VALID ];

		[ $html, $redirect ] = self::page();

		$this->assertNull( $redirect, 'no redirect — control: a genuine create (insert_id=12, set in setUp) does redirect, per test_a_valid_new_form_is_created' );
		$this->assertStringContainsString( 'could not be saved', $html );
		$this->assertStringContainsString( '&quot;id&quot;: &quot;a&quot;', $html, 'the posted config is kept, not the starter one' );
	}

	/**
	 * WPMAP-492: the matching gap in the edit path — update() can return
	 * false on a genuine write failure, which the old code also ignored
	 * before logging form.updated and redirecting as "Form updated."
	 */
	public function test_an_edit_that_fails_to_write_is_not_reported_as_updated(): void {
		$GLOBALS['wpdb']->row            = [ 'id' => 4, 'title' => 'Contact', 'slug' => 'contact', 'config_json' => '{}' ];
		$GLOBALS['wpdb']->update_result  = false;
		$_GET                             = [ 'bffrm_action' => 'edit', 'form_id' => '4' ];
		$_POST                            = [ 'bffrm_save_form' => '1', 'bffrm_title' => 'Contact us', 'bffrm_config' => self::VALID ];

		[ $html, $redirect ] = self::page();

		$this->assertNull( $redirect, 'no redirect — control: update_result=1 (the default) does redirect, per test_a_valid_edit_is_saved' );
		$this->assertStringContainsString( 'could not be saved', $html );
		$this->assertStringContainsString( 'value="Contact us"', $html, 'the typed title is kept' );
	}

	public function test_the_filter_receives_the_decoded_config_and_a_non_array_answer_saves(): void {
		$seen = null;
		$GLOBALS['bffrm_test_filters']['bffrm_validate_form_config'][] = static function ( array $errors, array $config ) use ( &$seen ): string {
			$seen = [ $errors, $config ];
			return 'not a list';
		};
		$_GET  = [ 'bffrm_action' => 'new' ];
		$_POST = [ 'bffrm_save_form' => '1', 'bffrm_title' => 'Quote', 'bffrm_slug' => 'quote', 'bffrm_config' => self::VALID ];

		[ , $redirect ] = self::page();

		$this->assertSame( [ [], json_decode( self::VALID, true ) ], $seen );
		$this->assertNotNull( $redirect, 'only a list of reasons refuses' );
	}

	public function test_add_new_without_a_title_or_slug_says_so_and_keeps_the_typing(): void {
		$_GET  = [ 'bffrm_action' => 'new' ];
		$_POST = [ 'bffrm_save_form' => '1', 'bffrm_title' => '', 'bffrm_slug' => 'quote', 'bffrm_config' => self::VALID ];

		[ $html ] = self::page();

		$this->assertSame( [], self::form_inserts() );
		$this->assertStringContainsString( '<div class="notice notice-error" role="alert"><p>Enter a title and a slug.</p></div>', $html );
		$this->assertStringContainsString( 'id="bffrm_slug" name="bffrm_slug" value="quote"', $html );
		$this->assertStringContainsString( '&quot;id&quot;: &quot;a&quot;', $html, 'the typed config, not the starter one' );
		$this->assertStringNotContainsString( '&quot;message&quot;', $html );
	}

	public function test_edit_a_form_that_does_not_exist(): void {
		$_GET = [ 'bffrm_action' => 'edit', 'form_id' => '4' ];

		$this->assertStringContainsString( '<div class="notice notice-error"><p>Form not found.</p></div>', self::page()[0] );
	}

	public function test_edit_shows_the_stored_form_without_a_slug_field(): void {
		$GLOBALS['wpdb']->row = [ 'id' => 4, 'title' => 'Contact', 'slug' => 'contact', 'config_json' => self::VALID ];
		$_GET                 = [ 'bffrm_action' => 'edit', 'form_id' => '4' ];

		[ $html ] = self::page();

		$this->assertStringContainsString( '<h2>Edit Form</h2>', $html );
		$this->assertStringNotContainsString( 'id="bffrm_slug"', $html );
		$this->assertStringContainsString( '<button>Update Form</button>', $html );
		$this->assertStringContainsString( '&quot;id&quot;: &quot;a&quot;', $html );
	}

	public function test_a_stored_config_that_is_not_json_is_shown_as_it_is(): void {
		$GLOBALS['wpdb']->row = [ 'id' => 4, 'title' => 'Contact', 'slug' => 'contact', 'config_json' => 'raw text' ];
		$_GET                 = [ 'bffrm_action' => 'edit', 'form_id' => '4' ];

		$this->assertStringContainsString( '>raw text</textarea>', self::page()[0] );
	}

	public function test_a_valid_edit_is_saved(): void {
		$GLOBALS['wpdb']->row = [ 'id' => 4, 'title' => 'Contact', 'slug' => 'contact', 'config_json' => '{}' ];
		$_GET                 = [ 'bffrm_action' => 'edit', 'form_id' => '4' ];
		$_POST                = [ 'bffrm_save_form' => '1', 'bffrm_title' => 'Contact us', 'bffrm_config' => self::VALID ];

		[ , $redirect ] = self::page();

		$this->assertSame( 'https://example.test/wp-admin/tools.php?page=bffrm-forms&bffrm_msg=updated', $redirect );
		$this->assertSame( [ 'title' => 'Contact us', 'config_json' => self::VALID ], array_intersect_key( $GLOBALS['wpdb']->updates[0][1], [ 'title' => 1, 'config_json' => 1 ] ) );
		$this->assertSame( [ 'id' => 4 ], $GLOBALS['wpdb']->updates[0][2] );
	}

	public function test_an_invalid_or_untitled_edit_is_not_saved_and_the_typing_is_kept(): void {
		$GLOBALS['wpdb']->row = [ 'id' => 4, 'title' => 'Contact', 'slug' => 'contact', 'config_json' => '{"fields":[]}' ];
		$_GET                 = [ 'bffrm_action' => 'edit', 'form_id' => '4' ];

		$_POST    = [ 'bffrm_save_form' => '1', 'bffrm_title' => 'Renamed', 'bffrm_config' => '{oops' ];
		[ $html ] = self::page();
		$this->assertStringContainsString( '<div class="notice notice-error" role="alert"><p>Invalid JSON in config.</p></div>', $html );
		$this->assertStringContainsString( '>{oops</textarea>', $html );
		$this->assertStringContainsString( 'value="Renamed"', $html, 'the new title is kept' );

		$_POST    = [ 'bffrm_save_form' => '1', 'bffrm_title' => '', 'bffrm_config' => self::VALID ];
		[ $html ] = self::page();
		$this->assertStringContainsString( '<div class="notice notice-error" role="alert"><p>Enter a title.</p></div>', $html );
		$this->assertStringNotContainsString( 'Invalid JSON', $html );
		$this->assertStringContainsString( '&quot;id&quot;: &quot;a&quot;', $html );
		$this->assertStringContainsString( 'value="Contact"', $html, 'an empty title shows the stored one' );

		$this->assertSame( [], $GLOBALS['wpdb']->updates );
	}

	public function test_a_refused_edit_is_not_saved_and_the_editor_keeps_the_posted_config(): void {
		self::refuse( 'Field "b": show_if names an unknown field "zz".' );
		$GLOBALS['wpdb']->row = [ 'id' => 4, 'title' => 'Contact', 'slug' => 'contact', 'config_json' => '{"fields":[]}' ];
		$_GET                 = [ 'bffrm_action' => 'edit', 'form_id' => '4' ];
		$_POST                = [ 'bffrm_save_form' => '1', 'bffrm_title' => 'Contact us', 'bffrm_config' => self::VALID ];

		[ $html, $redirect ] = self::page();

		$this->assertNull( $redirect );
		$this->assertSame( [], $GLOBALS['wpdb']->updates );
		$this->assertStringContainsString( '<li>Field &quot;b&quot;: show_if names an unknown field &quot;zz&quot;.</li>', $html );
		$this->assertStringContainsString( '<div class="notice notice-error" role="alert"><p>The form was not saved:</p>', $html );
		$this->assertStringContainsString( 'value="Contact us"', $html, 'the new title is kept too' );
		$this->assertStringContainsString( '&quot;id&quot;: &quot;a&quot;', $html );
		$this->assertStringNotContainsString( '&quot;fields&quot;: []', $html );
	}

	public function test_delete_needs_its_parameters_the_action_the_capability_and_the_nonce(): void {
		$_GET = [ 'bffrm_action' => 'delete', 'form_id' => '4' ];
		self::page();
		$_GET = [ 'bffrm_action' => 'remove', 'form_id' => '4', '_wpnonce' => 'nonce-bffrm_delete_form' ];
		self::page();
		$this->assertSame( [], $GLOBALS['wpdb']->updates, 'no nonce, or another action: nothing deleted' );

		$_GET = [ 'bffrm_action' => 'delete', 'form_id' => '4', '_wpnonce' => 'forged' ];
		try {
			self::page();
			$this->fail( 'a forged nonce must die' );
		} catch ( \BFFRM_Test_Die $die ) {
			$this->assertSame( 'Security check failed.', $die->getMessage() );
		}

		$_GET = [ 'bffrm_action' => 'delete', 'form_id' => '4', '_wpnonce' => 'nonce-bffrm_delete_form' ];
		[ , $redirect ] = self::page();
		$this->assertSame( 'https://example.test/wp-admin/tools.php?page=bffrm-forms&bffrm_msg=deleted', $redirect );
		$this->assertSame( [ 'status' => 'deleted' ], array_intersect_key( $GLOBALS['wpdb']->updates[0][1], [ 'status' => 1 ] ) );
	}

	/**
	 * WPMAP-469: the same delete, run through the admin_init entry point —
	 * proving it is wired to fire (and redirect) before any admin chrome
	 * would have been printed, not only from inside render().
	 */
	public function test_maybe_handle_delete_early_deletes_and_redirects_on_this_screen(): void {
		$_GET = [ 'page' => 'bffrm-forms', 'bffrm_action' => 'delete', 'form_id' => '4', '_wpnonce' => 'nonce-bffrm_delete_form' ];

		try {
			( new FormsListPage() )->maybe_handle_delete_early();
			$this->fail( 'a matching delete request must redirect (and so exit)' );
		} catch ( \BFFRM_Test_Redirect $r ) {
			$this->assertSame( 'https://example.test/wp-admin/tools.php?page=bffrm-forms&bffrm_msg=deleted', $r->getMessage() );
		}
		$this->assertSame( [ 'status' => 'deleted' ], array_intersect_key( $GLOBALS['wpdb']->updates[0][1], [ 'status' => 1 ] ) );
	}

	/**
	 * WPMAP-492: the same proof as test_maybe_handle_delete_early_deletes_and_redirects_on_this_screen,
	 * for the save path — it fires (and redirects) from admin_init, before
	 * any admin chrome, not only from inside render().
	 */
	public function test_maybe_handle_save_early_creates_and_redirects_on_this_screen(): void {
		$_GET  = [ 'page' => 'bffrm-forms', 'bffrm_action' => 'new' ];
		$_POST = [ 'bffrm_save_form' => '1', 'bffrm_title' => 'Quote', 'bffrm_slug' => 'quote', 'bffrm_config' => self::VALID ];

		try {
			( new FormsListPage() )->maybe_handle_save_early();
			$this->fail( 'a matching save request must redirect (and so exit)' );
		} catch ( \BFFRM_Test_Redirect $r ) {
			$this->assertSame( 'https://example.test/wp-admin/tools.php?page=bffrm-forms&bffrm_msg=created', $r->getMessage() );
		}
		$this->assertCount( 1, self::form_inserts() );
	}

	/**
	 * It must not run at all on every other admin screen — admin_init fires
	 * on all of them, and this one only acts on its own page.
	 */
	public function test_maybe_handle_save_early_does_nothing_on_a_different_screen(): void {
		$_GET  = [ 'page' => 'some-other-plugin', 'bffrm_action' => 'new' ];
		$_POST = [ 'bffrm_save_form' => '1', 'bffrm_title' => 'Quote', 'bffrm_slug' => 'quote', 'bffrm_config' => self::VALID ];

		( new FormsListPage() )->maybe_handle_save_early();

		$this->assertSame( [], self::form_inserts(), 'control: nothing created off this plugin\'s own screen' );
	}

	/**
	 * WPMAP-492's core point: once admin_init has already recorded a refused
	 * save's outcome, render() (invoked afterwards, in the same request, as
	 * the page callback) must show that outcome, not attempt the save again
	 * — a real add-on's bffrm_validate_form_config listener can have side
	 * effects (logging, an external call), so running it a second time for
	 * one submitted request is itself a defect, counted here directly.
	 */
	public function test_a_save_recorded_on_admin_init_is_not_attempted_again_by_render(): void {
		$calls = 0;
		$GLOBALS['bffrm_test_filters']['bffrm_validate_form_config'][] = static function ( array $errors ) use ( &$calls ): array {
			++$calls;
			return array_merge( $errors, [ 'refused' ] );
		};
		$_GET  = [ 'page' => 'bffrm-forms', 'bffrm_action' => 'new' ];
		$_POST = [ 'bffrm_save_form' => '1', 'bffrm_title' => 'Quote', 'bffrm_slug' => 'quote', 'bffrm_config' => self::VALID ];

		$page = new FormsListPage();
		$page->maybe_handle_save_early(); // admin_init: the filter refuses it, recorded, not inserted.

		ob_start();
		$page->render(); // the page callback: same instance, same request.
		$html = (string) ob_get_clean();

		$this->assertSame( 1, $calls, 'the validation filter ran once for this request, not once per call site' );
		$this->assertSame( [], self::form_inserts() );
		$this->assertStringContainsString( '<li>refused</li>', $html, 'render() still shows the recorded failure' );
	}

	/**
	 * It must not run at all on every other admin screen — admin_init
	 * fires on all of them, and this one only acts on its own page.
	 */
	public function test_maybe_handle_delete_early_does_nothing_on_a_different_screen(): void {
		$_GET = [ 'page' => 'some-other-plugin', 'bffrm_action' => 'delete', 'form_id' => '4', '_wpnonce' => 'nonce-bffrm_delete_form' ];

		( new FormsListPage() )->maybe_handle_delete_early();

		$this->assertSame( [], $GLOBALS['wpdb']->updates, 'control: nothing deleted off this plugin\'s own screen' );
	}

	public function test_handle_delete_refuses_a_user_without_the_capability(): void {
		$_GET   = [ 'bffrm_action' => 'delete', 'form_id' => '4', '_wpnonce' => 'nonce-bffrm_delete_form' ];
		$method = new \ReflectionMethod( FormsListPage::class, 'handle_delete' );
		$GLOBALS['bffrm_test_caps'] = [];

		$method->invoke( new FormsListPage() );

		$this->assertSame( [], $GLOBALS['wpdb']->updates );
	}

	public function test_create_edit_and_delete_end_the_request(): void {
		$common = '$GLOBALS["wpdb"] = new BFFRM_Coverage_Wpdb(); $GLOBALS["bffrm_test_caps"] = ["manage_options" => true];'
			. ' $GLOBALS["wpdb"]->row = ["id" => 4, "title" => "C", "slug" => "c", "config_json" => "{}"];'
			. ' $GLOBALS["wpdb"]->insert_id = 9;'; // WPMAP-492: insert() now checks insert_id; a genuine create needs a non-zero one.
		$cases  = [
			'create' => '$_GET = ["bffrm_action" => "new"]; $_POST = ["bffrm_save_form" => "1", "bffrm_title" => "Q", "bffrm_slug" => "q", "bffrm_config" => "{}"];',
			'edit'   => '$_GET = ["bffrm_action" => "edit", "form_id" => "4"]; $_POST = ["bffrm_save_form" => "1", "bffrm_title" => "Q", "bffrm_config" => "{}"];',
			'delete' => '$_GET = ["bffrm_action" => "delete", "form_id" => "4", "_wpnonce" => "nonce-bffrm_delete_form"];',
		];
		foreach ( $cases as $name => $request ) {
			[ $status, $out, $json ] = bffrm_probe( $common . $request . ' ob_start(); (new BlueFairy\Forms\Admin\FormsListPage())->render(); ob_end_clean();' );
			$this->assertSame( 0, $status, "$name: $out" );
			$this->assertStringNotContainsString( 'NOT-EXITED', $out, "$name exits after the redirect" );
			bffrm_probe_keep( $json );
		}
	}
}
