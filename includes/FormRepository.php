<?php
/**
 * FormRepository class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms;

/**
 * CRUD operations for the bffrm_forms table.
 */
class FormRepository {

	/**
	 * Object cache group for a form looked up by find(). Also read by
	 * TokenEndpoint, which looks up the same row on a separate request and
	 * so cannot share anything beyond this cache (WPMAP-453).
	 */
	public const CACHE_GROUP = 'bffrm';

	/**
	 * How long a form found by find() stays cached: long enough to spare a
	 * busy page's repeat anonymous requests (WPMAP-453) a query each, short
	 * enough that a stale read clears up on its own even where update()/
	 * delete() somehow didn't invalidate it (a direct DB edit, multisite
	 * object cache quirks).
	 */
	private const CACHE_TTL = 300;

	/**
	 * The forms table, with this site's prefix.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Resolve the table name for the current site.
	 */
	public function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'bffrm_forms';
	}

	/**
	 * Find a form by its numeric ID.
	 *
	 * Cached (WPMAP-453): TokenEndpoint's form.js asks for a fresh token on
	 * every anonymous page view a form appears on, which looks this same ID
	 * up on an entirely separate request from the one that rendered the
	 * page; without a cache that is a repeat query for every such view. A
	 * cache miss ("no active form with this ID") is cached too, both
	 * because that answer is just as expensive to produce and because it
	 * is the answer TokenEndpoint gets for a form ID that no longer exists.
	 *
	 * @param int $id Form ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		$cache_key = 'form_' . $id;
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return $cached;
		}

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM `{$this->table}` WHERE `id` = %d AND `status` = 'active' LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$id
			),
			ARRAY_A
		);

		$form = is_array( $row ) ? $row : null;
		wp_cache_set( $cache_key, $form, self::CACHE_GROUP, self::CACHE_TTL );

		return $form;
	}

	/**
	 * Find a form by its slug.
	 *
	 * Selects only `id` (WPMAP-462): its one caller, resolve_id(), reads
	 * nothing else from the row. Narrowing is safe only once every caller is
	 * checked, as recent() already notes for the submissions list.
	 *
	 * @param string $slug Form slug.
	 * @return array<string, mixed>|null
	 */
	public function find_by_slug( string $slug ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT `id` FROM `{$this->table}` WHERE `slug` = %s AND `status` = 'active' LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$slug
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Whether an active form with this ID exists, without the cost of its
	 * config_json (WPMAP-462): TokenEndpoint calls this on every anonymous
	 * request it serves and never reads the form itself. Cached separately
	 * from find() so a cache hit here can never hand a caller of find() a
	 * row missing the columns it expects.
	 *
	 * @param int $id Form ID.
	 */
	public function exists( int $id ): bool {
		global $wpdb;

		// Cache the id (or null), the same way find() caches the row or
		// null: a cached plain false would be indistinguishable from
		// wp_cache_get()'s own "not cached at all" return value.
		$cache_key = 'form_exists_' . $id;
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( false !== $cached ) {
			return null !== $cached;
		}

		$found_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT `id` FROM `{$this->table}` WHERE `id` = %d AND `status` = 'active' LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$id
			)
		);

		wp_cache_set( $cache_key, $found_id, self::CACHE_GROUP, self::CACHE_TTL );

		return null !== $found_id;
	}

	/**
	 * WPMAP-477: resolve what a shortcode or block attribute gave for a form
	 * into the numeric ID render_form() needs. A slug is preferred and, when
	 * given, decides the result on its own — an ID is numeric only within
	 * one environment, so content authored with one (migrated between
	 * dev/staging/production, or restored from a backup) can end up
	 * pointing at the wrong form, or none, on another (house rule 5: content
	 * is addressed by slug, never by ID, across environments). A slug that
	 * matches no active form resolves to 0 (render_form(0) shows nothing),
	 * even if $id was also given — a stale slug must not silently fall back
	 * to the wrong form.
	 *
	 * @param int    $id   The id="" attribute, 0 if absent.
	 * @param string $slug The slug="" attribute, '' if absent.
	 */
	public static function resolve_id( int $id, string $slug ): int {
		if ( '' !== $slug ) {
			$form = ( new self() )->find_by_slug( $slug );

			return null !== $form ? (int) $form['id'] : 0;
		}

		return $id;
	}

	/**
	 * Return the forms that are not deleted (for the admin list and WP-CLI).
	 * A deleted form keeps its row, so its submissions still have a form, but
	 * it is out of service and no longer listed.
	 *
	 * @param int    $limit  Rows to return.
	 * @param int    $offset Rows to skip.
	 * @param string $orderby Column to sort by: id, title, status or created_at (anything else: id).
	 * @param string $order ASC or DESC (anything else: DESC).
	 * @return array<int, array<string, mixed>>
	 */
	public function all( int $limit = 200, int $offset = 0, string $orderby = 'id', string $order = 'DESC' ): array {
		global $wpdb;

		// WPMAP-484: the column and direction are interpolated, not bound (a
		// placeholder would quote them as string literals), so they are
		// resolved against fixed lists here; anything else is the default.
		$orderby = in_array( $orderby, [ 'id', 'title', 'status', 'created_at' ], true ) ? $orderby : 'id';
		$order   = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT `id`, `slug`, `title`, `status`, `created_at`, `updated_at` FROM `{$this->table}` WHERE `status` <> 'deleted' ORDER BY `{$orderby}` {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$limit,
				$offset
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * How many forms are not deleted.
	 */
	public function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$this->table}` WHERE `status` <> 'deleted'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Insert a new form row.
	 *
	 * @param array<string, mixed> $data slug, title, config_json, status.
	 * @return int The new row's ID.
	 */
	public function insert( array $data ): int {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table,
			[
				'slug'        => sanitize_key( $data['slug'] ?? '' ),
				'title'       => sanitize_text_field( $data['title'] ?? '' ),
				'config_json' => $data['config_json'] ?? '{}',
				'status'      => sanitize_key( $data['status'] ?? 'active' ),
			],
			[ '%s', '%s', '%s', '%s' ]
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Update an existing form row.
	 *
	 * @param int                  $id   Form ID.
	 * @param array<string, mixed> $data Any of title, config_json, status.
	 * @return bool False when there was nothing to update or the query failed.
	 */
	public function update( int $id, array $data ): bool {
		global $wpdb;

		$update = [];
		$format = [];

		if ( array_key_exists( 'title', $data ) ) {
			$update['title'] = sanitize_text_field( $data['title'] );
			$format[]        = '%s';
		}
		if ( array_key_exists( 'config_json', $data ) ) {
			$update['config_json'] = $data['config_json'];
			$format[]              = '%s';
		}
		if ( array_key_exists( 'status', $data ) ) {
			$update['status'] = sanitize_key( $data['status'] );
			$format[]         = '%s';
		}

		if ( empty( $update ) ) {
			return false;
		}

		$result = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table,
			$update,
			[ 'id' => $id ],
			$format,
			[ '%d' ]
		);

		wp_cache_delete( 'form_' . $id, self::CACHE_GROUP );

		return false !== $result;
	}

	/**
	 * Soft-delete a form by setting status to 'deleted'.
	 *
	 * @param int $id Form ID.
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		$result = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->table,
			[ 'status' => 'deleted' ],
			[ 'id' => $id ],
			[ '%s' ],
			[ '%d' ]
		);

		wp_cache_delete( 'form_' . $id, self::CACHE_GROUP );

		return false !== $result;
	}
}
