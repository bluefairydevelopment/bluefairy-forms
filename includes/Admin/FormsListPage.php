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
	 * The Tools > BlueFairy Forms screen: the list, Add New or Edit.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bluefairy-forms' ) );
		}

		$repo  = new FormRepository();
		$table = new FormsListTable( $repo );
		$table->prepare_items();

		// Handle delete action.
		$this->handle_delete();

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
	 * The Add New screen: create the form on a valid save, otherwise show the
	 * editor again (with what was posted, after a refused save).
	 */
	private function render_new_form(): void {
		$posted = null;

		if ( ! empty( $_POST['bffrm_save_form'] ) ) {
			check_admin_referer( 'bffrm_save_form' );

			$title  = sanitize_text_field( wp_unslash( (string) ( $_POST['bffrm_title'] ?? '' ) ) );
			$slug   = sanitize_key( wp_unslash( (string) ( $_POST['bffrm_slug'] ?? '' ) ) );
			$config = wp_unslash( (string) ( $_POST['bffrm_config'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, validated via json_decode() below

			if ( $title && $slug ) {
				// Validate JSON.
				$decoded = json_decode( $config, true );
				if ( ! is_array( $decoded ) ) {
					echo '<div class="notice notice-error" role="alert"><p>' . esc_html__( 'Invalid JSON in config.', 'bluefairy-forms' ) . '</p></div>';
				} elseif ( ! $this->refuse_config( $decoded ) ) {
					$repo = new FormRepository();
					$id   = $repo->insert(
						[
							'title'       => $title,
							'slug'        => $slug,
							'config_json' => $config,
						]
					);
					( new AuditLogger() )->log( 'form.created', [ 'id' => $id ], get_current_user_id(), 'form', $id );
					wp_safe_redirect( admin_url( 'tools.php?page=bffrm-forms&bffrm_msg=created' ) );
					exit;
				}
				$posted = [ $title, $slug, $config ];
			} else {
				echo '<div class="notice notice-error" role="alert"><p>' . esc_html__( 'Enter a title and a slug.', 'bluefairy-forms' ) . '</p></div>';
				$posted = [ $title, $slug, $config ];
			}
		}

		if ( null !== $posted ) {
			$this->render_form_editor( $posted[0], $posted[1], $posted[2], true );
			return;
		}
		$this->render_form_editor( null, null, null, true );
	}

	/**
	 * The Edit screen: update the form on a valid save, otherwise show the
	 * editor again (with what was posted, after a refused save).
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

		if ( ! empty( $_POST['bffrm_save_form'] ) ) {
			check_admin_referer( 'bffrm_save_form' );

			$title   = sanitize_text_field( wp_unslash( (string) ( $_POST['bffrm_title'] ?? '' ) ) );
			$config  = wp_unslash( (string) ( $_POST['bffrm_config'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, validated via json_decode() below
			$decoded = json_decode( $config, true );

			if ( ! $title ) {
				echo '<div class="notice notice-error" role="alert"><p>' . esc_html__( 'Enter a title.', 'bluefairy-forms' ) . '</p></div>';
				$config_json = $config;
			} elseif ( ! is_array( $decoded ) ) {
				echo '<div class="notice notice-error" role="alert"><p>' . esc_html__( 'Invalid JSON in config.', 'bluefairy-forms' ) . '</p></div>';
				$title_shown = $title;
				$config_json = $config;
			} elseif ( ! $this->refuse_config( $decoded ) ) {
				$repo->update(
					$form_id,
					[
						'title'       => $title,
						'config_json' => $config,
					]
				);
				( new AuditLogger() )->log( 'form.updated', [ 'id' => $form_id ], get_current_user_id(), 'form', $form_id );
				wp_safe_redirect( admin_url( 'tools.php?page=bffrm-forms&bffrm_msg=updated' ) );
				exit;
			} else {
				$title_shown = $title;
				$config_json = $config;
			}
		}

		$this->render_form_editor( $title_shown, $form['slug'] ?? '', $config_json, false );
	}

	/**
	 * Ask add-ons whether a config may be saved; print their reasons and
	 * return true when it may not.
	 *
	 * BlueFairy Forms itself accepts any valid JSON. The
	 * bffrm_validate_form_config filter lets an add-on refuse a config it
	 * cannot run (Forms Pro refuses a show_if rule that names an unknown or a
	 * later field), so the form is not saved and the admin sees why.
	 *
	 * @param array<mixed> $config Decoded config_json about to be saved.
	 */
	private function refuse_config( array $config ): bool {
		/**
		 * Filter the reasons a form config must not be saved.
		 *
		 * @param string[]     $errors One plain-text message per problem; empty to save.
		 * @param array<mixed> $config Decoded config_json.
		 */
		$errors = apply_filters( 'bffrm_validate_form_config', [], $config );
		$errors = array_values( array_filter( array_map( 'strval', is_array( $errors ) ? array_filter( $errors, 'is_scalar' ) : [] ), static fn( string $message ): bool => '' !== $message ) );
		if ( [] === $errors ) {
			return false;
		}

		echo '<div class="notice notice-error" role="alert"><p>' . esc_html__( 'The form was not saved:', 'bluefairy-forms' ) . '</p><ul>';
		foreach ( $errors as $error ) {
			echo '<li>' . esc_html( $error ) . '</li>';
		}
		echo '</ul></div>';

		return true;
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
		if ( ( $_GET['page'] ?? '' ) !== 'bffrm-forms' ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which screen this is, not a state change; the nonce is verified inside handle_delete().
			return;
		}

		$this->handle_delete();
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
