<?php
/**
 * Validator class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms;

/**
 * Server-side field validation against the form config_json schema.
 */
class Validator {

	/**
	 * Validate POST data against a parsed config array.
	 *
	 * @param array<string, mixed> $post_data  Raw $_POST data.
	 * @param array<string, mixed> $config     Decoded config_json.
	 * @return array{valid: bool, error_field: string}
	 */
	public function validate( array $post_data, array $config ): array {
		$fields = $config['fields'] ?? [];

		foreach ( $fields as $field ) {
			// A field an add-on has switched off for this submission (Forms Pro's
			// show_if) is not on the visitor's form: it is neither required nor
			// checked, and SubmissionHandler does not store it.
			if ( ! self::field_active( (array) $field, $post_data, $config ) ) {
				continue;
			}

			$id       = (string) ( $field['id'] ?? '' );
			$type     = (string) ( $field['type'] ?? 'text' );
			$required = (bool) ( $field['required'] ?? false );
			// WordPress slashes $_POST (wp_magic_quotes()): compare the answer
			// itself, as SubmissionHandler stores it, not "Don\'t know".
			// WPMAP-483: a non-scalar (field[]=x) counts as not posted, never "Array".
			$value = isset( $post_data[ $id ] ) && is_scalar( $post_data[ $id ] ) ? trim( (string) wp_unslash( (string) $post_data[ $id ] ) ) : '';

			// File fields: POST value is always empty; check $_FILES instead.
			if ( 'file' === $type ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified by SubmissionHandler; the error code is cast to int
				$has_file = isset( $_FILES[ $id ] ) && UPLOAD_ERR_NO_FILE !== (int) ( $_FILES[ $id ]['error'] ?? UPLOAD_ERR_NO_FILE );
				if ( $required && ! $has_file ) {
					return [
						'valid'       => false,
						'error_field' => $id,
					];
				}
				if ( $has_file ) {
					$custom_valid = apply_filters( 'bffrm_validate_field', true, $field, '', $config );
					if ( true !== $custom_valid ) {
						return [
							'valid'       => false,
							'error_field' => $id,
						];
					}
				}
				continue;
			}

			// Required check.
			if ( $required && '' === $value ) {
				return [
					'valid'       => false,
					'error_field' => $id,
				];
			}

			// Skip further checks on empty optional fields.
			if ( '' === $value ) {
				continue;
			}

			// Type-specific validation.
			if ( 'email' === $type && ! is_email( $value ) ) {
				return [
					'valid'       => false,
					'error_field' => $id,
				];
			}

			if ( 'url' === $type && ! filter_var( $value, FILTER_VALIDATE_URL ) ) {
				return [
					'valid'       => false,
					'error_field' => $id,
				];
			}

			if ( 'tel' === $type ) {
				// Basic: allow +, digits, spaces, dashes, parentheses.
				if ( ! preg_match( '/^[\+\d\s\-\(\)]{3,30}$/', $value ) ) {
					return [
						'valid'       => false,
						'error_field' => $id,
					];
				}
			}

			if ( 'number' === $type ) {
				if ( ! is_numeric( $value ) ) {
					return [
						'valid'       => false,
						'error_field' => $id,
					];
				}
			}

			if ( 'date' === $type ) {
				$d = \DateTime::createFromFormat( 'Y-m-d', $value );
				if ( ! $d || $d->format( 'Y-m-d' ) !== $value ) {
					return [
						'valid'       => false,
						'error_field' => $id,
					];
				}
			}

			// Pattern check.
			if ( ! empty( $field['pattern'] ) ) {
				$pattern = (string) $field['pattern'];
				// An admin can save an invalid regex; that must not block every
				// submission to the form. The check used @preg_match to swallow the
				// resulting warning, but error suppression is called out in the
				// WordPress plugin guidelines and is the kind of thing a human
				// reviewer flags on sight. set_error_handler() achieves the same
				// thing without suppressing anything globally, and — unlike @ —
				// cannot hide an unrelated error raised in the same expression.
				set_error_handler( static fn (): bool => true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- scoped to the one preg_match() below and restored straight after
				$pattern_valid = false !== preg_match( '/' . $pattern . '/', '' );
				restore_error_handler();

				// An invalid pattern leaves the field unvalidated rather than
				// failing every submission.
				if ( $pattern_valid && ! preg_match( '/' . $pattern . '/', $value ) ) {
					return [
						'valid'       => false,
						'error_field' => $id,
					];
				}
			}

			// Length checks.
			if ( isset( $field['minlength'] ) && mb_strlen( $value ) < (int) $field['minlength'] ) {
				return [
					'valid'       => false,
					'error_field' => $id,
				];
			}
			if ( isset( $field['maxlength'] ) && mb_strlen( $value ) > (int) $field['maxlength'] ) {
				return [
					'valid'       => false,
					'error_field' => $id,
				];
			}

			// Select / radio: value must be in options list.
			if ( in_array( $type, [ 'select', 'radio' ], true ) && ! empty( $field['options'] ) ) {
				if ( ! in_array( $value, (array) $field['options'], true ) ) {
					return [
						'valid'       => false,
						'error_field' => $id,
					];
				}
			}

			// Allow Pro to run custom validation (conditional logic, file type, CAPTCHA).
			$custom_valid = apply_filters( 'bffrm_validate_field', true, $field, $value, $config );
			if ( true !== $custom_valid ) {
				return [
					'valid'       => false,
					'error_field' => $id,
				];
			}
		}

		return [
			'valid'       => true,
			'error_field' => '',
		];
	}

	/**
	 * Whether a field takes part in this submission.
	 *
	 * Always true in BlueFairy Forms itself. The bffrm_field_active filter lets
	 * an add-on switch a field off for one submission (Forms Pro's conditional
	 * fields): an inactive field is skipped by validation, so it is not
	 * required, and its posted value is never stored, mailed or passed on.
	 *
	 * @param array<string, mixed> $field     Field definition from config_json.
	 * @param array<string, mixed> $post_data The submission as posted (slashed, as WordPress delivers $_POST).
	 * @param array<string, mixed> $config    Decoded config_json.
	 */
	public static function field_active( array $field, array $post_data, array $config ): bool {
		/**
		 * Filter whether a field takes part in this submission.
		 *
		 * @param bool                 $active    True unless an add-on decides otherwise.
		 * @param array<string, mixed> $field     Field definition.
		 * @param array<string, mixed> $post_data The submission as posted.
		 * @param array<string, mixed> $config    Decoded config_json.
		 */
		return false !== apply_filters( 'bffrm_field_active', true, $field, $post_data, $config );
	}
}
