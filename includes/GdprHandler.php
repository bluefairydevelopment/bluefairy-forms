<?php
/**
 * GdprHandler class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms;

/**
 * Registers WP privacy exporters and erasers for GDPR compliance.
 */
class GdprHandler {

	/**
	 * Register the data exporter.
	 *
	 * @param array<int|string, array<string, mixed>> $exporters The exporters registered so far, keyed by exporter id.
	 * @return array<int|string, array<string, mixed>>
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['bffrm_submissions'] = [
			'exporter_friendly_name' => __( 'BlueFairy Forms Submissions', 'bluefairy-forms' ),
			'callback'               => [ $this, 'export_user_data' ],
		];
		return $exporters;
	}

	/**
	 * Register the data eraser.
	 *
	 * @param array<int|string, array<string, mixed>> $erasers The erasers registered so far, keyed by eraser id.
	 * @return array<int|string, array<string, mixed>>
	 */
	public function register_eraser( array $erasers ): array {
		$erasers['bffrm_submissions'] = [
			'eraser_friendly_name' => __( 'BlueFairy Forms Submissions', 'bluefairy-forms' ),
			'callback'             => [ $this, 'erase_user_data' ],
		];
		return $erasers;
	}

	/**
	 * Export form submissions for the given email address.
	 *
	 * @param string $email_address The address the request is for.
	 * @param int    $page          Page of the request (all rows come in one page).
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export_user_data( string $email_address, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the signature WordPress's privacy exporter calls.
		// WPMAP-471 made get_ip_hmac_key() always return a key; WPMAP-494
		// removes the plain-hash fallback that was dead code once that landed.
		$settings   = new Settings();
		$email_hash = hash_hmac( 'sha256', strtolower( trim( $email_address ) ), $settings->get_ip_hmac_key() );

		$repo        = new SubmissionRepository();
		$submissions = $repo->find_by_email_hash( $email_hash );

		$export_items = [];

		foreach ( $submissions as $sub ) {
			$payload = [];
			foreach ( PayloadValue::for_display( $sub ) as $key => $val ) {
				$payload[] = [
					'name'  => esc_html( sanitize_text_field( (string) $key ) ),
					'value' => esc_html( sanitize_text_field( PayloadValue::format( $val ) ) ),
				];
			}

			$export_items[] = [
				'group_id'    => 'bffrm_submissions',
				'group_label' => __( 'BlueFairy Forms Submissions', 'bluefairy-forms' ),
				'item_id'     => 'bffrm-submission-' . (int) $sub['id'],
				'data'        => array_merge(
					[
						[
							'name'  => __( 'Form ID', 'bluefairy-forms' ),
							'value' => (int) $sub['form_id'],
						],
						[
							'name'  => __( 'Submitted At', 'bluefairy-forms' ),
							'value' => esc_html( (string) $sub['submitted_at'] ),
						],
						[
							'name'  => __( 'Email', 'bluefairy-forms' ),
							'value' => esc_html( (string) ( $sub['email'] ?? '' ) ),
						],
					],
					$payload
				),
			];
		}

		return [
			'data' => $export_items,
			'done' => true,
		];
	}

	/**
	 * Erase form submissions for the given email address.
	 *
	 * @param string $email_address The address the request is for.
	 * @param int    $page          Page of the request (all rows go in one page).
	 * @return array{items_removed: int, items_retained: int, messages: string[], done: bool}
	 */
	public function erase_user_data( string $email_address, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the signature WordPress's privacy eraser calls.
		// WPMAP-471 made get_ip_hmac_key() always return a key; WPMAP-494
		// removes the plain-hash fallback that was dead code once that landed.
		$settings   = new Settings();
		$email_hash = hash_hmac( 'sha256', strtolower( trim( $email_address ) ), $settings->get_ip_hmac_key() );

		$repo    = new SubmissionRepository();
		$removed = $repo->erase_by_email_hash( $email_hash );

		return [
			'items_removed'  => $removed,
			'items_retained' => 0,
			'messages'       => $removed > 0
				? [
					sprintf(
													/* translators: %d: number of submissions erased */
						__( '%d form submission(s) anonymised.', 'bluefairy-forms' ),
						$removed
					),
				]
				: [],
			'done'           => true,
		];
	}
}
