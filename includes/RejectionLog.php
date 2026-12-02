<?php
/**
 * RejectionLog class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms;

/**
 * Refused submissions, as SubmissionHandler records them (WPMAP-152): audit
 * log rows with action "submission.rejected", the form id and a reason code.
 * No field values and no addresses are stored. Kept as long as the audit log
 * (audit_retention_days, 90 by default; pruned daily).
 */
final class RejectionLog {

	/**
	 * Short enough that a just-logged refusal shows up on the next page
	 * load most admins will actually make, long enough that the panel's
	 * query (WPMAP-461) runs once a minute at most, however many times
	 * the submissions screen is opened in the meantime.
	 */
	private const CACHE_TTL_SECONDS = 60;

	/**
	 * The most recent refusals, newest first.
	 *
	 * Cached in a short transient (WPMAP-461): this panel renders on every
	 * load of the submissions screen, and the query behind it is still a
	 * real cost even with an index (idx_action_subject) — not one worth
	 * paying again for an admin who reloads the screen, or pages through
	 * the submissions list above it, within the same minute.
	 *
	 * @param int $limit   Rows to return (at least 1).
	 * @param int $form_id One form's refusals, or 0 for every form's.
	 * @return array<int, array{at: string, form_id: int, reason: string, field: string}>
	 */
	public static function recent( int $limit = 50, int $form_id = 0 ): array {
		$limit     = max( 1, $limit );
		$cache_key = 'bffrm_rejections_' . $limit . '_' . $form_id;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		$table = esc_sql( $wpdb->prefix . 'bffrm_audit_log' );
		$where = $form_id > 0 ? $wpdb->prepare( ' AND `subject_id` = %d', $form_id ) : '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT UNIX_TIMESTAMP(`created_at`) AS `ts`, `metadata` FROM `{$table}` WHERE `action` = 'submission.rejected'{$where} ORDER BY `id` DESC LIMIT %d", $limit ), ARRAY_A );

		$out = [];
		foreach ( $rows as $row ) {
			$meta  = json_decode( (string) ( $row['metadata'] ?? '' ), true );
			$meta  = is_array( $meta ) ? $meta : [];
			$out[] = [
				// The column is filled by the database in ITS time zone; the
				// epoch makes the screen's "UTC" true whatever that zone is.
				'at'      => gmdate( 'Y-m-d H:i:s', (int) ( $row['ts'] ?? 0 ) ),
				'form_id' => (int) ( $meta['form_id'] ?? 0 ),
				'reason'  => (string) ( $meta['reason'] ?? '' ),
				'field'   => (string) ( $meta['field'] ?? '' ),
			];
		}

		set_transient( $cache_key, $out, self::CACHE_TTL_SECONDS );

		return $out;
	}

	/**
	 * What a reason code means, for the admin screen.
	 *
	 * @param string $reason The reason code SubmissionHandler logged.
	 */
	public static function label( string $reason ): string {
		if ( str_starts_with( $reason, 'addon:' ) ) {
			/* translators: %s: the code an add-on (Forms Pro) gave */
			return sprintf( __( 'Refused by an add-on (%s)', 'bluefairy-forms' ), substr( $reason, 6 ) );
		}

		return match ( $reason ) {
			'timetrap_expired'  => __( 'Page open over a day (or served from a cache): visitor asked to send again', 'bluefairy-forms' ),
			'nonce'             => __( 'Expired or invalid security token: visitor asked to send again', 'bluefairy-forms' ),
			'nonce_missing'     => __( 'No security token', 'bluefairy-forms' ),
			'timetrap_fast'     => __( 'Spam: sent faster than the minimum time', 'bluefairy-forms' ),
			'timetrap_missing'  => __( 'Spam: no time token', 'bluefairy-forms' ),
			'timetrap_tampered' => __( 'Spam: altered time token', 'bluefairy-forms' ),
			'honeypot'          => __( 'Spam: hidden field filled', 'bluefairy-forms' ),
			'antispam'          => __( 'Spam: refused by BlueFairy Anti-Spam', 'bluefairy-forms' ),
			'rate_limit'        => __( 'Too many submissions from one address', 'bluefairy-forms' ),
			'validation'        => __( 'A field did not validate', 'bluefairy-forms' ),
			'consent'           => __( 'Consent box not ticked', 'bluefairy-forms' ),
			'closed'            => __( 'Forms switched off (Settings)', 'bluefairy-forms' ),
			'form_missing'      => __( 'No such form', 'bluefairy-forms' ),
			'config'            => __( 'The form\'s configuration is not valid', 'bluefairy-forms' ),
			default             => $reason,
		};
	}
}
