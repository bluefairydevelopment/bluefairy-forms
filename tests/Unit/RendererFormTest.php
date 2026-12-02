<?php
/**
 * Renderer::render_form(): the whole form as a visitor gets it, every field
 * type, the error and success states, and the 1.2.0 field-wrapper attribute
 * filter (bffrm_field_wrapper_attributes). Each test runs in its own process
 * because the render reads the BFFRM_URL and BFFRM_VERSION constants.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Tests\Unit;

use BlueFairy\Forms\Renderer;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class RendererFormTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/cache-stubs.php';
		defined( 'BFFRM_URL' ) || define( 'BFFRM_URL', 'https://example.test/wp-content/plugins/bluefairy-forms/' );
		defined( 'BFFRM_VERSION' ) || define( 'BFFRM_VERSION', '1.2.0' );
		$GLOBALS['wpdb']                 = new \BFFRM_Coverage_Wpdb();
		$GLOBALS['bffrm_test_cache']     = []; // WPMAP-453: FormRepository::find() is now cached across requests.
		$GLOBALS['bffrm_test_options']   = [];
		$GLOBALS['bffrm_test_filters']   = [];
		$GLOBALS['bffrm_test_scripts']   = [];
		$_GET                            = [];
		$_SERVER['REQUEST_URI']          = '/contact/';
		$GLOBALS['bffrm_test_logged_in'] = false;
	}

	/**
	 * Render form 3 with this config.
	 *
	 * @param array<string, mixed> $config Form config.
	 */
	private static function render( array $config ): string {
		$GLOBALS['wpdb']->row = [ 'id' => 3, 'config_json' => (string) json_encode( $config ) ];
		// WPMAP-453: each call simulates a distinct page view (a fresh
		// request in production), not a second read within the same one —
		// bust find()'s cache for form 3 so it sees this call's config,
		// the way a real request, with its own empty object cache, would.
		wp_cache_delete( 'form_3', \BlueFairy\Forms\FormRepository::CACHE_GROUP );
		return Renderer::render_form( 3 );
	}

	/** The wrapper element of field $id. */
	private static function wrapper( string $html, string $id ): string {
		self::assertSame( 1, preg_match( '/<div[^>]*>(?=<label for="bffrm_field_' . $id . '[">_])/', $html, $m ), "wrapper of $id" );
		return $m[0];
	}

	public function test_no_form_or_an_unreadable_config_renders_nothing(): void {
		$this->assertSame( '', Renderer::render_form( 3 ) );

		$GLOBALS['wpdb']->row = [ 'id' => 3, 'config_json' => '{nope' ];
		$this->assertSame( '', Renderer::render_form( 3 ) );
	}

	public function test_an_add_on_can_replace_the_form(): void {
		$GLOBALS['bffrm_test_filters']['bffrm_before_render_form'][] = static fn ( string $html, int $id, array $config ): string => "closed $id " . count( $config['fields'] );

		$this->assertSame( 'closed 3 1', self::render( [ 'fields' => [ [ 'id' => 'a', 'type' => 'text' ] ] ] ) );
		$this->assertSame( [], $GLOBALS['bffrm_test_scripts'], 'no token script for a replaced form' );
	}

	/** WPMAP-484 (L2): a closed message must not be page-cached past the form opening. */
	public function test_a_replaced_form_is_still_marked_uncacheable(): void {
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ), 'control: not yet marked' );
		$GLOBALS['bffrm_test_filters']['bffrm_before_render_form'][] = static fn (): string => 'closed';

		$this->assertSame( 'closed', self::render( [ 'fields' => [] ] ) );

		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	public function test_without_an_add_on_the_wrapper_is_exactly_as_before(): void {
		$html = self::render( [ 'fields' => [ [ 'id' => 'name', 'type' => 'text', 'label' => 'Name' ], [ 'id' => 'msg', 'type' => 'textarea', 'label' => 'Message' ] ] ] );

		$this->assertSame( '<div class="bffrm-field bffrm-field-text">', self::wrapper( $html, 'name' ) );
		$this->assertSame( '<div class="bffrm-field bffrm-field-textarea">', self::wrapper( $html, 'msg' ) );
	}

	public function test_an_add_on_adds_wrapper_attributes_escaped(): void {
		$GLOBALS['bffrm_test_filters']['bffrm_field_wrapper_attributes'][] = static function ( array $attrs, array $field, array $config, int $form_id ): array {
			$attrs['data-bffrm-field'] = $field['id'];
			$attrs['data-rule']        = '{"field":"a","equals":"x\"y"}';
			$attrs['data-form']        = $form_id;
			$attrs['data-count']       = count( $config['fields'] );
			return $attrs;
		};

		$html = self::render( [ 'fields' => [ [ 'id' => 'a', 'type' => 'text' ], [ 'id' => 'b', 'type' => 'email' ] ] ] );

		$this->assertSame(
			'<div class="bffrm-field bffrm-field-email" data-bffrm-field="b" data-rule="{&quot;field&quot;:&quot;a&quot;,&quot;equals&quot;:&quot;x\&quot;y&quot;}" data-form="3" data-count="2">',
			self::wrapper( $html, 'b' )
		);
	}

	public function test_unsafe_attribute_names_and_values_are_dropped(): void {
		$GLOBALS['bffrm_test_filters']['bffrm_field_wrapper_attributes'][] = static fn ( array $attrs ): array => $attrs + [
			'onclick'           => 'alert(1)',
			'ONMOUSEOVER'       => 'alert(2)',
			'"><script>'        => 'x',
			'Data-OK'           => 'yes',
			'data-list'         => [ 'a' ],
			'data-obj'          => new \stdClass(),
			'data-null'         => null,
			'data-float'        => 1.5,
			'aria-describedby'  => 'help',
			'x:y'               => 'ns',
			''                  => 'empty',
		];

		$html = self::render( [ 'fields' => [ [ 'id' => 'a', 'type' => 'text' ] ] ] );

		$this->assertSame( '<div class="bffrm-field bffrm-field-text" script="x" data-ok="yes" data-float="1.5" aria-describedby="help" x:y="ns">', self::wrapper( $html, 'a' ) );
	}

	public function test_a_filter_that_returns_no_array_leaves_a_bare_wrapper(): void {
		$GLOBALS['bffrm_test_filters']['bffrm_field_wrapper_attributes'][] = static fn (): string => 'class="x"';

		$this->assertSame( '<div>', self::wrapper( self::render( [ 'fields' => [ [ 'id' => 'a', 'type' => 'text' ] ] ] ), 'a' ) );
	}

	public function test_every_field_type_renders_its_control(): void {
		$GLOBALS['bffrm_test_filters']['bffrm_field_types'][] = static fn ( array $types ): array => array_merge( $types, [ 'file' ] );
		$html = self::render(
			[
				'consent_text' => 'I agree <strong>to this</strong>',
				'submit_label' => 'Go',
				'fields'       => [
					[ 'id' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true, 'placeholder' => 'You', 'pattern' => '[A-Z].*', 'minlength' => 2, 'maxlength' => 40 ],
					[ 'id' => 'msg', 'type' => 'textarea', 'label' => 'Msg', 'required' => true, 'minlength' => 5, 'maxlength' => 500 ],
					[ 'id' => 'reason', 'type' => 'select', 'label' => 'Reason', 'required' => true, 'options' => [ 'sales', 'support' ] ],
					[ 'id' => 'size', 'type' => 'radio', 'label' => 'Size', 'required' => true, 'options' => [ 'S', 'M' ] ],
					[ 'id' => 'ok', 'type' => 'checkbox', 'label' => 'OK', 'required' => true ],
					[ 'id' => 'cv', 'type' => 'file', 'label' => 'CV', 'required' => true, 'accept' => '.pdf' ],
					[ 'id' => 'plain', 'type' => 'email', 'label' => 'Email' ],
				],
			]
		);

		$this->assertStringContainsString( '<label for="bffrm_field_name">Name<span class="bffrm-required" aria-hidden="true"> *</span></label><input id="bffrm_field_name" type="text" name="name" placeholder="You" pattern="[A-Z].*" minlength="2" maxlength="40" required aria-required="true">', $html );
		$this->assertStringContainsString( '<textarea id="bffrm_field_msg" name="msg" placeholder="" required aria-required="true" minlength="5" maxlength="500"></textarea>', $html );
		$this->assertStringContainsString( '<select id="bffrm_field_reason" name="reason" required aria-required="true"><option value="">— Select —</option><option value="sales">sales</option><option value="support">support</option></select>', $html );
		$this->assertStringContainsString( '<label class="bffrm-radio-label"><input type="radio" id="bffrm_field_size_1" name="size" value="M" required aria-required="true"> M</label>', $html );
		$this->assertStringContainsString( '<label class="bffrm-checkbox-label"><input type="checkbox" id="bffrm_field_ok" name="ok" value="1" required aria-required="true"> OK</label>', $html );
		$this->assertStringContainsString( '<input type="file" id="bffrm_field_cv" name="cv" accept=".pdf" required aria-required="true">', $html );
		$this->assertStringContainsString( '<input id="bffrm_field_plain" type="email" name="plain" placeholder="">', $html );
		$this->assertStringContainsString( 'enctype="multipart/form-data"', $html, 'a file field makes the form multipart' );
		$this->assertStringContainsString( '<input type="checkbox" name="bffrm_consent" value="1" required>', $html );
		$this->assertStringContainsString( 'I agree <strong>to this</strong>', $html );
		$this->assertStringContainsString( 'Go', $html );
		$this->assertStringContainsString( 'data-bffrm-tokens="https://example.test/wp-json/bffrm/v1/tokens/3"', $html );
		// WPMAP-453: form-tokens.js reads this to tell a freshly rendered
		// page from a stale cached copy, and skip its fetch for the former.
		$this->assertMatchesRegularExpression( '/data-bffrm-rendered="\d+"/', $html );
		[ , $rendered ] = [ null, (int) preg_replace( '/.*data-bffrm-rendered="(\d+)".*/s', '$1', $html ) ];
		$this->assertEqualsWithDelta( time(), $rendered, 5, 'the time this render actually happened, not a stored value' );
		$this->assertSame( [ [ 'bffrm-form-tokens', 'https://example.test/wp-content/plugins/bluefairy-forms/assets/js/form-tokens.js', [], '1.2.0', [ 'in_footer' => true, 'strategy' => 'defer' ] ] ], $GLOBALS['bffrm_test_scripts'] );
		$this->assertContains( 'file', Renderer::get_supported_types() );
	}

	public function test_a_radio_group_is_named_by_its_question_and_a_checkbox_is_labelled_once(): void {
		$html = self::render(
			[
				'fields' => [
					[ 'id' => 'size', 'type' => 'radio', 'label' => 'Size', 'options' => [ 'S', 'M' ] ],
					[ 'id' => 'ok', 'type' => 'checkbox', 'label' => 'I agree', 'required' => true ],
					[ 'id' => 'name', 'type' => 'text', 'label' => 'Name' ],
				],
			]
		);

		$this->assertStringContainsString( '<div class="bffrm-field bffrm-field-radio" role="radiogroup" aria-labelledby="bffrm_label_3_size"><label id="bffrm_label_3_size">Size</label>', $html );
		$this->assertStringNotContainsString( 'for="bffrm_field_size"', $html, 'no label points at a control that does not exist' );
		$this->assertStringContainsString( '<div class="bffrm-field bffrm-field-checkbox"><label aria-hidden="true">I agree<span class="bffrm-required" aria-hidden="true"> *</span></label><label class="bffrm-checkbox-label"><input type="checkbox" id="bffrm_field_ok"', $html );
		$this->assertStringContainsString( '<div class="bffrm-field bffrm-field-text"><label for="bffrm_field_name">Name</label>', $html, 'control: other fields keep label for=' );
	}

	public function test_a_validation_error_names_the_field_by_its_label(): void {
		$config = [ 'fields' => [ [ 'id' => 'budget', 'type' => 'number', 'label' => 'Budget & timing' ], [ 'id' => 'plain', 'type' => 'text' ] ] ];

		$_GET = [ 'bffrm_error' => 'validation', 'field' => 'budget' ];
		$this->assertStringContainsString( 'Please check the &quot;Budget &amp; timing&quot; field and try again.', self::render( $config ), 'the label, escaped once' );

		$_GET = [ 'bffrm_error' => 'validation', 'field' => 'plain' ];
		$this->assertStringContainsString( 'Please check the &quot;plain&quot; field and try again.', self::render( $config ), 'no label: the id' );

		$_GET = [ 'bffrm_error' => 'validation', 'field' => 'gone' ];
		$this->assertStringContainsString( 'Please check the &quot;gone&quot; field and try again.', self::render( $config ), 'not a field of the form: the id' );
	}

	public function test_a_form_without_file_fields_is_not_multipart_and_no_script_is_queued_for_ajax(): void {
		$GLOBALS['bffrm_test_doing_ajax'] = true;

		$html = self::render( [ 'fields' => [ [ 'id' => 'a', 'type' => 'text' ] ] ] );

		$this->assertStringNotContainsString( 'multipart', $html );
		$this->assertStringContainsString( 'Send', $html, 'default submit label' );
		$this->assertSame( [], $GLOBALS['bffrm_test_scripts'] );
	}

	public function test_the_success_state_replaces_the_form(): void {
		$_GET['bffrm_success'] = '1';

		$this->assertSame( '<div class="bffrm-success" role="alert">Thank you! Your message has been sent.</div>', self::render( [ 'fields' => [] ] ) );
		$this->assertSame( '<div class="bffrm-success" role="alert">Got it &amp; thanks</div>', self::render( [ 'fields' => [], 'success_message' => 'Got it & thanks' ] ) );
	}

	public function test_each_error_code_has_its_message(): void {
		$messages = [
			'nonce_fail' => 'This form had expired, so your message was not sent. The form is ready again: please send it once more.',
			'expired'    => 'This page was open for too long, so your message was not sent. The form is ready again: please send it once more.',
			'rate_limit' => 'Too many submissions. Please wait a minute and try again.',
			'spam'       => 'Your submission was flagged as spam. Please try again.',
			'consent'    => 'Please tick the consent box to send this form.',
			'closed'     => 'This form is not accepting submissions at the moment.',
			'validation' => 'Please check the form fields and try again.',
			'other'      => 'An error occurred. Please try again.',
		];
		foreach ( $messages as $code => $message ) {
			$_GET = [ 'bffrm_error' => $code ];
			$this->assertMatchesRegularExpression( '#<div class="bffrm-error" role="alert">\s*' . preg_quote( htmlspecialchars( $message, ENT_QUOTES ), '#' ) . '\s*</div>#', self::render( [ 'fields' => [] ] ), $code );
		}

		$_GET = [ 'bffrm_error' => 'validation', 'field' => 'email' ];
		$this->assertStringContainsString( 'Please check the &quot;email&quot; field and try again.', self::render( [ 'fields' => [] ] ) );

		$GLOBALS['bffrm_test_filters']['bffrm_error_message'][] = static fn ( string $msg, string $code ): string => "add-on says $code";
		$_GET = [ 'bffrm_error' => 'captcha' ];
		$this->assertStringContainsString( 'add-on says captcha', self::render( [ 'fields' => [] ] ) );
	}
}
