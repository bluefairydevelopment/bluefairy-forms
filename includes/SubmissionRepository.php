<?php
/**
 * SubmissionRepository class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms;

/**
 * CRUD operations for the bffrm_submissions table.
 * Also provides GDPR export and erase by email hash.
 */
class SubmissionRepository {

	/**
	 * The submissions table, with this site's prefix.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Resolve the table name for the current site.
	 */
	public function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'bffrm_submissions';
	}

	/**
	 * Insert a new submission row.
	 *
	 * @param array<string, mixed> $data The row's columns.
	 * @return int The new row's ID.
	 */
	public function insert( array $data ): int {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table,
			[
				'form_id'               => (int) ( $data['form_id'] ?? 0 ),
				'email'                 => isset( $data['email'] ) ? sanitize_email( (string) $data['email'] ) : null,
				'email_hash'            => $data['email_hash'] ?? null,
				'ip_hash'               => (string) ( $data['ip_hash'] ?? '' ),
				'user_agent_hash'       => $data['user_agent_hash'] ?? null,
				'user_id'               => isset( $data['user_id'] ) ? (int) $data['user_id'] : null,
				'status'                => sanitize_key( $data['status'] ?? 'new' ),
				'payload_plaintext'     => $data['payload_plaintext'] ?? null,
				'consent_text_snapshot' => $data['consent_text_snapshot'] ?? null,
				'consent_given_at'      => $data['consent_given_at'] ?? null,
			],
			[ '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ]
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Fetch a single submission by ID.
	 *
	 * @param int $id Submission ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM `{$this->table}` WHERE `id` = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Return the most recent submissions (for admin list).
	 *
	 * Selects only the columns the admin list renders. It previously used
	 * SELECT s.*, which pulled payload_plaintext (mediumtext),
	 * consent_text_snapshot (longtext) and — once Pro is active —
	 * payload_encrypted (mediumblob) for all 50 rows on every page load,
	 * none of which are displayed. This method has exactly one caller
	 * (SubmissionsListTable::prepare_items), so narrowing it is safe.
	 *
	 * @param int    $limit   Rows to return.
	 * @param int    $offset  Rows to skip.
	 * @param int    $form_id One form's submissions, or 0 for all forms.
	 * @param string $orderby Column to sort by: id or submitted_at (anything else: submitted_at).
	 * @param string $order ASC or DESC (anything else: DESC).
	 * @return array<int, array<string, mixed>>
	 */
	public function recent( int $limit = 200, int $offset = 0, int $form_id = 0, string $orderby = 'submitted_at', string $order = 'DESC' ): array {
		global $wpdb;

		// WPMAP-484: interpolated, not bound, so resolved against a fixed
		// list; anything else is the default (see FormRepository::all()).
		$orderby = in_array( $orderby, [ 'id', 'submitted_at' ], true ) ? $orderby : 'submitted_at';
		$order   = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';

		if ( $form_id > 0 ) {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT s.`id`, s.`form_id`, s.`email`, s.`status`, s.`submitted_at`, f.title AS form_title FROM `{$this->table}` s LEFT JOIN `{$wpdb->prefix}bffrm_forms` f ON f.id = s.form_id WHERE s.form_id = %d ORDER BY s.{$orderby} {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$form_id,
					$limit,
					$offset
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT s.`id`, s.`form_id`, s.`email`, s.`status`, s.`submitted_at`, f.title AS form_title FROM `{$this->table}` s LEFT JOIN `{$wpdb->prefix}bffrm_forms` f ON f.id = s.form_id ORDER BY s.{$orderby} {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$limit,
					$offset
				),
				ARRAY_A
			);
		}

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Count total submissions, optionally by form.
	 *
	 * WPMAP-460: with $cap, the scan reads at most $cap rows regardless of
	 * how large the table actually is, folding the true count down to
	 * $cap when it is reached — a form with hundreds of thousands of rows
	 * no longer re-scans all of them on every admin list page load just to
	 * report a page count, which only needs an exact answer below the cap
	 * anyway.
	 *
	 * @param int $form_id One form's submissions, or 0 for all forms.
	 * @param int $cap     0 for an exact count; otherwise the largest
	 *                     value this can return.
	 */
	public function count( int $form_id = 0, int $cap = 0 ): int {
		global $wpdb;

		$where = $form_id > 0 ? $wpdb->prepare( 'WHERE `form_id` = %d', $form_id ) : ''; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the %d is substituted here; embedded below as a literal integer, not user input.

		if ( $cap > 0 ) {
			return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT COUNT(*) FROM ( SELECT 1 FROM `{$this->table}` {$where} LIMIT %d ) t", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$cap
				)
			);
		}

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$this->table}` {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Update the status of a submission.
	 *
	 * @param int    $id     Submission ID.
	 * @param string $status The new status.
	 */
	public function update_status( int $id, string $status ): bool {
		global $wpdb;

		$result = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table,
			[ 'status' => sanitize_key( $status ) ],
			[ 'id' => $id ],
			[ '%s' ],
			[ '%d' ]
		);

		return false !== $result;
	}

	// ------------------------------------------------------------------ //
	// GDPR — Privacy export / erase
	// ------------------------------------------------------------------ //

	/**
	 * Export submissions matching an email hash.
	 *
	 * @param string $email_hash The hash of the requester's address.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_by_email_hash( string $email_hash ): array {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT `id`, `form_id`, `submitted_at`, `email`, `payload_plaintext`, `status` FROM `{$this->table}` WHERE `email_hash` = %s ORDER BY `submitted_at` DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$email_hash
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Erase all PII for submissions matching an email hash.
	 * Sets email and payload to null; keeps the row for audit integrity.
	 *
	 * @param string $email_hash The hash of the requester's address.
	 * @return int Rows anonymised.
	 */
	public function erase_by_email_hash( string $email_hash ): int {
		global $wpdb;

		/**
		 * Before the matching rows are anonymised (their email_hash is
		 * cleared here, so this is the last moment they can be found). An
		 * add-on that stores submission data elsewhere erases it now: Forms
		 * Pro's encrypted copy of the payload stayed decryptable on an
		 * "erased" row until 1.1.9.
		 *
		 * @param string $email_hash The hash the rows are matched on.
		 */
		do_action( 'bffrm_before_erase_submissions', $email_hash );

		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE `{$this->table}` SET `email` = NULL, `email_hash` = NULL, `ip_hash` = NULL, `user_agent_hash` = NULL, `payload_plaintext` = NULL, `consent_text_snapshot` = NULL, `status` = 'erased' WHERE `email_hash` = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$email_hash
			)
		);

		return is_int( $result ) ? $result : 0;
	}
}
