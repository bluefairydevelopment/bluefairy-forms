<?php
/**
 * FormsListPage class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms\Admin;

use BlueFairy\Forms\AuditLogger;
use BlueFairy\Forms\FormRepository;

/**
 * Tools > BlueFairy Forms — forms list and inline create/delete.
 */
class FormsListPage {

	/**
	 * Whether a save attempt for this request has already run — either from
	 * maybe_handle_save_early() on admin_init, or from here — so a save is
	 * never attempted twice for one request (WPMAP-492). The two call sites
	 * share one FormsListPage instance per request (wired in AdminMenu), so
	 * this flag and save_failure below carry state from the admin_init call
	 * to the page callback's render().
	 *
	 * @var bool
	 */
	private bool $save_attempted = false;

	/**
	 * The reason(s) a save attempted on this request was refused, and what
	 * was posted, for render_new_form()/render_edit_form() to show — set by
	 * try_save_form() instead of echoing directly, since admin_init (where a
	 * save now runs first, see maybe_handle_save_early()) is too early to
	 * print anything into the page.
	 *
	 * Title is null only for an edit refused for an empty title, where the
	 * editor keeps showing the stored title rather than the empty typing
	 * (matching the pre-WPMAP-492 behaviour).
	 *
	 * @var array{errors: string[], use_list: bool, title: string|null, slug?: string, config: string}|null
	 */
	private ?array $save_failure = null;

	/**
	 * The Tools > BlueFairy Forms screen: the list, Add New or Edit.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bluefairy-forms' ) );
		}

		$repo  = new FormRepository();
		$table = new FormsListTable( $repo );
		$table->prepare_items();

		// Handle delete and save actions. Both are safe no-ops here when
		// maybe_handle_save_early()/maybe_handle_delete_early() already
		// handled this request on admin_init: a success already redirected
		// (and so exited) before render() was ever reached, and try_save_form()
		// guards against running the save logic itself a second time.
		$this->handle_delete();
		$this->try_save_form();

		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'BlueFairy Forms', 'bluefairy-forms' ); ?></h1>
			<a href="<?php echo esc_url( admin_url( 'tools.php?page=bffrm-forms&bffrm_action=new' ) ); ?>" class="page-title-action">
				<?php esc_html_e( 'Add New', 'bluefairy-forms' ); ?>
			</a>
			<hr class="wp-header-end">

			<?php $this->render_notices(); ?>

			<?php
			if ( isset( $_GET['bffrm_action'] ) && 'new' === $_GET['bffrm_action'] ) { // phpcs:ignore WordPress.Security.NonceVerification
				$this->render_new_form();
			} elseif ( isset( $_GET['bffrm_action'] ) && 'edit' === $_GET['bffrm_action'] && isset( $_GET['form_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				$this->render_edit_form( (int) $_GET['form_id'], $repo ); // phpcs:ignore WordPress.Security.NonceVerification
			} else {
				$table->display();
			}
			?>
		</div>
		<?php
	}

	/**
	 * The success notice named by bffrm_msg after a redirect.
	 */
	private function render_notices(): void {
		if ( ! empty( $_GET['bffrm_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$msg      = sanitize_key( (string) $_GET['bffrm_msg'] ); // phpcs:ignore WordPress.Security.NonceVerification
			$messages = [
				'created' => __( 'Form created.', 'bluefairy-forms' ),
				'updated' => __( 'Form updated.', 'bluefairy-forms' ),
				'deleted' => __( 'Form deleted.', 'bluefairy-forms' ),
			];
			if ( isset( $messages[ $msg ] ) ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $messages[ $msg ] ) . '</p></div>';
			}
		}
	}

	/**
	 * The Add New screen: show the editor, with what was posted and why it
	 * was refused if try_save_form() (already run, from render() or from
	 * admin_init) recorded a failure for this request.
	 */
	private function render_new_form(): void {
		if ( null !== $this->save_failure ) {
			$this->render_save_error( $this->save_failure['errors'], $this->save_failure['use_list'] );
			$this->render_form_editor( $this->save_failure['title'], $this->save_failure['slug'] ?? '', $this->save_failure['config'], true );
			return;
		}
		$this->render_form_editor( null, null, null, true );
	}

	/**
	 * The Edit screen: show the editor, with what was posted and why it was
	 * refused if try_save_form() (already run, from render() or from
	 * admin_init) recorded a failure for this request.
	 *
	 * @param int            $form_id Form being edited.
	 * @param FormRepository $repo    Where forms are stored.
	 */
	private function render_edit_form( int $form_id, FormRepository $repo ): void {
		$form = $repo->find( $form_id );

		if ( null === $form ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Form not found.', 'bluefairy-forms' ) . '</p></div>';
			return;
		}

		$title_shown = $form['title'];
		$config_json = $form['config_json'];

		if ( null !== $this->save_failure ) {
			$this->render_save_error( $this->save_failure['errors'], $this->save_failure['use_list'] );
			if ( null !== $this->save_failure['title'] ) {
				$title_shown = $this->save_failure['title'];
			}
			$config_json = $this->save_failure['config'];
		}

		$this->render_form_editor( $title_shown, $form['slug'] ?? '', $config_json, false );
	}

	/**
	 * Run a posted save for this request, at most once (WPMAP-492): called
	 * both from maybe_handle_save_early() on admin_init — so a successful
	 * save's wp_safe_redirect() happens before core has sent the admin
	 * header, the same headers-already-sent risk class WPMAP-469 fixed for
	 * delete — and from render(), as a safe no-op double-check for any
	 * context that calls render() without first running admin_init (as the
	 * unit tests do). A refused save's reason and posted values are kept in
	 * save_failure for render_new_form()/render_edit_form() to show, rather
	 * than printed here directly, since admin_init is too early to print
	 * into the page, and so the save itself never runs a second time once
	 * try_save_form() has already recorded an outcome for this request.
	 */
	private function try_save_form(): void {
		if ( $this->save_attempted || empty( $_POST['bffrm_save_form'] ) ) {
			return;
		}
		$this->save_attempted = true;

		$is_new  = isset( $_GET['bffrm_action'] ) && 'new' === $_GET['bffrm_action']; // phpcs:ignore WordPress.Security.NonceVerification
		$is_edit = isset( $_GET['bffrm_action'], $_GET['form_id'] ) && 'edit' === $_GET['bffrm_action']; // phpcs:ignore WordPress.Security.NonceVerification

		if ( ! $is_new && ! $is_edit ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'bffrm_save_form' );

		$title  = sanitize_text_field( wp_unslash( (string) ( $_POST['bffrm_title'] ?? '' ) ) );
		$config = wp_unslash( (string) ( $_POST['bffrm_config'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, validated via json_decode() below

		if ( $is_new ) {
			$this->save_new_form( $title, sanitize_key( wp_unslash( (string) ( $_POST['bffrm_slug'] ?? '' ) ) ), $config );
		} else {
			$this->save_edit_form( (int) $_GET['form_id'], $title, $config ); // phpcs:ignore WordPress.Security.NonceVerification
		}
	}

	/**
	 * Create a new form, or record why it was refused.
	 *
	 * @param string $title  Posted title.
	 * @param string $slug   Posted slug.
	 * @param string $config Posted config_json.
	 */
	private function save_new_form( string $title, string $slug, string $config ): void {
		if ( ! $title || ! $slug ) {
			$this->save_failure = [
				'errors'   => [ __( 'Enter a title and a slug.', 'bluefairy-forms' ) ],
				'use_list' => false,
				'title'    => $title,
				'slug'     => $slug,
				'config'   => $config,
			];
			return;
		}

		$decoded = json_decode( $config, true );
		if ( ! is_array( $decoded ) ) {
			$this->save_failure = [
				'errors'   => [ __( 'Invalid JSON in config.', 'bluefairy-forms' ) ],
				'use_list' => false,
				'title'    => $title,
				'slug'     => $slug,
				'config'   => $config,
			];
			return;
		}

		$errors = $this->config_errors( $decoded );
		if ( [] !== $errors ) {
			$this->save_failure = [
				'errors'   => $errors,
				'use_list' => true,
				'title'    => $title,
				'slug'     => $slug,
				'config'   => $config,
			];
			return;
		}

		$repo = new FormRepository();
		$id   = $repo->insert(
			[
				'title'       => $title,
				'slug'        => $slug,
				'config_json' => $config,
			]
		);

		if ( 0 === $id ) {
			// WPMAP-492: insert() returns 0 (nothing written) when the slug
			// is already taken — the unique index refuses the row. Reporting
			// success here, as the code used to, told the admin a form was
			// created when it was not.
			$this->save_failure = [
				'errors'   => [ __( 'The form could not be saved. That slug may already be in use.', 'bluefairy-forms' ) ],
				'use_list' => false,
				'title'    => $title,
				'slug'     => $slug,
				'config'   => $config,
			];
			return;
		}

		( new AuditLogger() )->log( 'form.created', [ 'id' => $id ], get_current_user_id(), 'form', $id );
		wp_safe_redirect( admin_url( 'tools.php?page=bffrm-forms&bffrm_msg=created' ) );
		exit;
	}

	/**
	 * Update an existing form, or record why it was refused.
	 *
	 * @param int    $form_id Form being edited.
	 * @param string $title   Posted title.
	 * @param string $config  Posted config_json.
	 */
	private function save_edit_form( int $form_id, string $title, string $config ): void {
		if ( ! $title ) {
			// title is deliberately null, not '': an empty typed title shows
			// the form's stored title, not a blank field, matching the
			// pre-WPMAP-492 behaviour.
			$this->save_failure = [
				'errors'   => [ __( 'Enter a title.', 'bluefairy-forms' ) ],
				'use_list' => false,
				'title'    => null,
				'config'   => $config,
			];
			return;
		}

		$decoded = json_decode( $config, true );
		if ( ! is_array( $decoded ) ) {
			$this->save_failure = [
				'errors'   => [ __( 'Invalid JSON in config.', 'bluefairy-forms' ) ],
				'use_list' => false,
				'title'    => $title,
				'config'   => $config,
			];
			return;
		}

		$errors = $this->config_errors( $decoded );
		if ( [] !== $errors ) {
			$this->save_failure = [
				'errors'   => $errors,
				'use_list' => true,
				'title'    => $title,
				'config'   => $config,
			];
			return;
		}

		$repo    = new FormRepository();
		$updated = $repo->update(
			$form_id,
			[
				'title'       => $title,
				'config_json' => $config,
			]
		);

		if ( ! $updated ) {
			// WPMAP-492: the same "don't report success on failure" fix as
			// save_new_form() above, for the matching gap in update().
			$this->save_failure = [
				'errors'   => [ __( 'The form could not be saved.', 'bluefairy-forms' ) ],
				'use_list' => false,
				'title'    => $title,
				'config'   => $config,
			];
			return;
		}

		( new AuditLogger() )->log( 'form.updated', [ 'id' => $form_id ], get_current_user_id(), 'form', $form_id );
		wp_safe_redirect( admin_url( 'tools.php?page=bffrm-forms&bffrm_msg=updated' ) );
		exit;
	}

	/**
	 * Ask add-ons whether a config may be saved: one plain-text reason per
	 * problem, empty when it may be saved.
	 *
	 * BlueFairy Forms itself accepts any valid JSON. The
	 * bffrm_validate_form_config filter lets an add-on refuse a config it
	 * cannot run (Forms Pro refuses a show_if rule that names an unknown or a
	 * later field), so the form is not saved and the admin sees why.
	 *
	 * @param array<mixed> $config Decoded config_json about to be saved.
	 * @return string[]
	 */
	private function config_errors( array $config ): array {
		/**
		 * Filter the reasons a form config must not be saved.
		 *
		 * @param string[]     $errors One plain-text message per problem; empty to save.
		 * @param array<mixed> $config Decoded config_json.
		 */
		$errors = apply_filters( 'bffrm_validate_form_config', [], $config );
		return array_values( array_filter( array_map( 'strval', is_array( $errors ) ? array_filter( $errors, 'is_scalar' ) : [] ), static fn( string $message ): bool => '' !== $message ) );
	}

	/**
	 * Print a save failure's reason(s): a single message as its own notice,
	 * or (when $use_list, i.e. from config_errors()) a heading with one list
	 * item per reason — the same two shapes the old inline code printed.
	 *
	 * @param string[] $messages Reasons the save was refused; already deduped.
	 * @param bool     $use_list Whether to render as a list (config_errors()) or a single line.
	 */
	private function render_save_error( array $messages, bool $use_list ): void {
		if ( [] === $messages ) {
			return;
		}

		if ( ! $use_list ) {
			echo '<div class="notice notice-error" role="alert"><p>' . esc_html( $messages[0] ) . '</p></div>';
			return;
		}

		echo '<div class="notice notice-error" role="alert"><p>' . esc_html__( 'The form was not saved:', 'bluefairy-forms' ) . '</p><ul>';
		foreach ( $messages as $message ) {
			echo '<li>' . esc_html( $message ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * The form editor: title, slug (new forms only) and the JSON config.
	 *
	 * @param string|null $title       Title to show, or null for an empty field.
	 * @param string|null $slug        Slug to show (new forms only).
	 * @param string|null $config_json Config to show; null or "" shows the starter config.
	 * @param bool        $is_new      True on Add New (slug field, "Create Form").
	 */
	private function render_form_editor( ?string $title, ?string $slug, ?string $config_json, bool $is_new ): void {
		// Pretty-print JSON for the editor.
		$config_pretty = '';
		if ( $config_json ) {
			$decoded       = json_decode( $config_json, true );
			$config_pretty = is_array( $decoded )
				? (string) wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE )
				: $config_json;
		} else {
			$default       = [
				'schema_version'  => '1.0',
				'submit_label'    => 'Send',
				'success_message' => 'Thank you! Your message has been sent.',
				'fields'          => [
					[
						'id'       => 'name',
						'type'     => 'text',
						'label'    => 'Your Name',
						'required' => true,
					],
					[
						'id'       => 'email',
						'type'     => 'email',
						'label'    => 'Email Address',
						'required' => true,
					],
					[
						'id'       => 'message',
						'type'     => 'textarea',
						'label'    => 'Message',
						'required' => true,
					],
				],
			];
			$config_pretty = (string) wp_json_encode( $default, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
		}

		// Enqueue WP bundled CodeMirror.
		$cm_settings = wp_enqueue_code_editor( [ 'type' => 'application/json' ] );
		wp_enqueue_script( 'wp-theme-plugin-editor' );
		wp_enqueue_style( 'wp-codemirror' );

		// WPMAP-473: a registered script's inline body, not a bare <script>
		// tag printed from PHP — Plugin Check flags the latter on sight.
		// 'code-editor' is the handle wp_enqueue_code_editor() just
		// registered and enqueued above (false when syntax highlighting is
		// off for the user, matching the empty() check below).
		if ( ! empty( $cm_settings ) ) {
			wp_add_inline_script(
				'code-editor',
				'jQuery(function ($) { wp.codeEditor.initialize(document.getElementById(\'bffrm_config\'), '
				. wp_json_encode( $cm_settings ) . '); });',
				'after'
			);
		}

		?>
		<h2><?php echo ! $is_new ? esc_html__( 'Edit Form', 'bluefairy-forms' ) : esc_html__( 'New Form', 'bluefairy-forms' ); ?></h2>
		<form method="post" action="">
			<?php wp_nonce_field( 'bffrm_save_form' ); ?>
			<input type="hidden" name="bffrm_save_form" value="1">

			<table class="form-table">
				<tr>
					<th><label for="bffrm_title"><?php esc_html_e( 'Title', 'bluefairy-forms' ); ?></label></th>
					<td><input type="text" id="bffrm_title" name="bffrm_title" value="<?php echo esc_attr( (string) ( $title ?? '' ) ); ?>" class="regular-text" required></td>
				</tr>
				<?php if ( $is_new ) : // The slug is set only on create. ?>
				<tr>
					<th><label for="bffrm_slug"><?php esc_html_e( 'Slug', 'bluefairy-forms' ); ?></label></th>
					<td><input type="text" id="bffrm_slug" name="bffrm_slug" value="<?php echo esc_attr( (string) ( $slug ?? '' ) ); ?>" class="regular-text" required pattern="[a-z0-9\-]+"></td>
				</tr>
				<?php endif; ?>
				<tr>
					<th><label for="bffrm_config"><?php esc_html_e( 'Form Config (JSON)', 'bluefairy-forms' ); ?></label></th>
					<td>
						<textarea id="bffrm_config" name="bffrm_config" rows="30" class="large-text code"><?php echo esc_textarea( $config_pretty ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Edit the form configuration as JSON. Fields: id, type, label, required, placeholder, pattern, minlength, maxlength, options.', 'bluefairy-forms' ); ?></p>
					</td>
				</tr>
			</table>

			<?php submit_button( ! $is_new ? __( 'Update Form', 'bluefairy-forms' ) : __( 'Create Form', 'bluefairy-forms' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Run handle_delete() on admin_init, before WordPress prints any admin
	 * chrome, instead of only from inside render() (WPMAP-469). render()
	 * is a page callback, invoked after core has already sent the admin
	 * header; a host with small or no output buffering would fail the
	 * wp_safe_redirect() call there with "headers already sent". This is
	 * scoped to this one screen and is purely additive: handle_delete()
	 * already returns harmlessly on any request that doesn't match, so
	 * calling it here and leaving the call inside render() is a safe
	 * no-op double-check, not a behaviour change, for every other case.
	 */
	public function maybe_handle_delete_early(): void {
		if ( ( $_GET['page'] ?? '' ) !== 'bffrm-forms' ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- which screen this is, not a state change; a strict string compare against a literal containing no slash-affected characters, never output, queried or used as a path; the nonce is verified inside handle_delete().
			return;
		}

		$this->handle_delete();
	}

	/**
	 * Run try_save_form() on admin_init, before WordPress prints any admin
	 * chrome — the WPMAP-469 fix applied to the save path too (WPMAP-492):
	 * render_new_form()/render_edit_form() called the save logic from inside
	 * render(), the Tools screen's page callback, invoked after core has
	 * already sent the admin header. A successful save's wp_safe_redirect()
	 * there risks the same "headers already sent" failure on a host with
	 * small or no output buffering. This instance is shared with the one
	 * render() runs on (wired in AdminMenu), so try_save_form()'s own guard
	 * stops the save from running a second time once this has already
	 * handled it.
	 */
	public function maybe_handle_save_early(): void {
		if ( ( $_GET['page'] ?? '' ) !== 'bffrm-forms' ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- which screen this is, not a state change; a strict string compare against a literal containing no slash-affected characters, never output, queried or used as a path; the nonce is verified inside try_save_form().
			return;
		}

		$this->try_save_form();
	}

	/**
	 * Delete a form from the list's Delete link (capability, then nonce).
	 */
	private function handle_delete(): void {
		if (
			! isset( $_GET['bffrm_action'], $_GET['form_id'], $_GET['_wpnonce'] ) // phpcs:ignore WordPress.Security.NonceVerification
			|| 'delete' !== (string) $_GET['bffrm_action'] // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- only compared with a literal; the nonce is verified below
		) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_GET['_wpnonce'] ) ), 'bffrm_delete_form' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'bluefairy-forms' ) );
		}

		$form_id = (int) $_GET['form_id'];
		$repo    = new FormRepository();
		$repo->delete( $form_id );

		( new AuditLogger() )->log( 'form.deleted', [ 'id' => $form_id ], get_current_user_id(), 'form', $form_id );

		wp_safe_redirect( admin_url( 'tools.php?page=bffrm-forms&bffrm_msg=deleted' ) );
		exit;
	}
}
