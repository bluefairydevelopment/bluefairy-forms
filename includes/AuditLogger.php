<?php
/**
 * AuditLogger class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms;

/**
 * Writes audit events to the bffrm_audit_log table.
 */
class AuditLogger {

	/**
	 * Object-cache group for the flood cap's counters (WPMAP-465).
	 */
	public const AUDIT_CAP_CACHE_GROUP = 'bffrm_audit_cap';

	/**
	 * Most flood-shaped rejections audited per (ip_hash, form_id) per window.
	 */
	public const AUDIT_CAP_MAX = 20;

	/**
	 * Length of the cap's window, in seconds.
	 */
	public const AUDIT_CAP_WINDOW = 600;

	/**
	 * The audit-log table, with this site's prefix.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Resolve the table name for the current site.
	 */
	public function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'bffrm_audit_log';
	}

	/**
	 * Count one flood-shaped rejection for this (ip_hash, form_id) and say
	 * whether it is past the cap, so the caller skips the audit INSERT
	 * (WPMAP-465). The counter keeps counting past the cap. Fixed 10-minute
	 * windows: the key carries the window number, so a continuous flood is
	 * audited again at the next window rather than never. Without a
	 * persistent object cache the counter does not survive the request, so
	 * nothing is ever capped and every rejection is audited, as before.
	 *
	 * @param string $ip_hash The HMAC of the client address.
	 * @param int    $form_id Form posted to, or 0.
	 */
	public static function over_flood_cap( string $ip_hash, int $form_id ): bool {
		$key   = substr( $ip_hash, 0, 32 ) . '_' . $form_id . '_' . (int) floor( time() / self::AUDIT_CAP_WINDOW );
		$count = (int) wp_cache_get( $key, self::AUDIT_CAP_CACHE_GROUP ) + 1;
		wp_cache_set( $key, $count, self::AUDIT_CAP_CACHE_GROUP, self::AUDIT_CAP_WINDOW );

		return $count > self::AUDIT_CAP_MAX;
	}

	/**
	 * Log an audit event.
	 *
	 * @param string               $action       E.g. 'submission.created', 'form.deleted'.
	 * @param array<string, mixed> $context      Additional context data stored as JSON.
	 * @param int|null             $actor_id     WP user ID (null = guest/system).
	 * @param string|null          $subject_type E.g. 'submission', 'form'.
	 * @param int|null             $subject_id   ID of the subject entity.
	 */
	public function log(
		string $action,
		array $context = [],
		?int $actor_id = null,
		?string $subject_type = null,
		?int $subject_id = null
	): void {
		global $wpdb;

		if ( null === $actor_id && is_user_logged_in() ) {
			$current_user_id = get_current_user_id();
			$actor_id        = 0 !== $current_user_id ? $current_user_id : null;
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table,
			[
				'action'       => sanitize_text_field( wp_unslash( $action ) ),
				'actor_id'     => $actor_id,
				'subject_type' => $subject_type ? sanitize_key( $subject_type ) : null,
				'subject_id'   => $subject_id,
				'metadata'     => ! empty( $context ) ? wp_json_encode( $context ) : null,
			],
			[ '%s', '%d', '%s', '%d', '%s' ]
		);
	}

	/**
	 * How long one prune() run keeps deleting batches before rescheduling
	 * the rest, and the hard cap on how many batches it runs regardless (a
	 * safety net against a clock that cannot be trusted, not the expected
	 * way the loop ends).
	 */
	private const PRUNE_TIME_BUDGET_SECONDS = 20;
	private const PRUNE_MAX_BATCHES         = 100;

	/**
	 * Delete audit rows older than the configured retention window.
	 *
	 * Runs on the bffrm_prune_audit_log cron event, daily. WPMAP-457: loops
	 * batches within one run until the time or batch budget above is hit,
	 * rather than one capped DELETE per tick — every rejected submission
	 * inserts an audit row, so a bot flood can put a form well past 1,000
	 * rows a day, past which the backlog never actually drained. When the
	 * budget is hit with the last batch still deleting rows (so more
	 * likely remain), a single follow-up run is booked soon rather than
	 * waiting for tomorrow's tick.
	 *
	 * Relies on idx_created_at, added in schema revision 4. Without that index
	 * this is a full table scan of the very table it exists to keep small.
	 *
	 * @return int Rows deleted, across every batch this run made.
	 */
	public function prune(): int {
		global $wpdb;

		$settings = new Settings();
		$days     = (int) $settings->get( 'audit_retention_days', 90 );

		if ( $days <= 0 ) {
			return 0;   // Retention disabled.
		}

		$deadline      = time() + self::PRUNE_TIME_BUDGET_SECONDS;
		$batches       = 0;
		$deleted       = 0;
		$deleted_total = 0;

		do {
			$deleted = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					// NOW(), not UTC_TIMESTAMP(): created_at is filled by the
					// database's CURRENT_TIMESTAMP, in its session time zone, so
					// the cutoff must be in that zone too (it was hours out on
					// a database not set to UTC).
					"DELETE FROM `{$this->table}` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL %d DAY) LIMIT 1000", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is $wpdb->prefix plus a constant.
					$days
				)
			);
			$deleted_total += $deleted;
			++$batches;
		} while ( $deleted > 0 && time() < $deadline && $batches < self::PRUNE_MAX_BATCHES );

		if ( $deleted > 0 ) {
			// The budget was hit while a batch was still deleting rows:
			// more probably remain.
			wp_schedule_single_event( time() + 60, 'bffrm_prune_audit_log' );
		}

		return $deleted_total;
	}
}
