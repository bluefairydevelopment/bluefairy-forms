<?php
/**
 * Uninstall: removes the plugin's tables and options from every site that chose Remove Data on Uninstall.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * One site's data, when that site chose Remove Data on Uninstall.
 *
 * Run for every site of a network: the tables are per site (wp_initialize_site
 * creates them for each new site), and until 1.1.9 only the site the
 * plugin was deleted from was cleaned.
 */
function bffrm_uninstall_site(): void {
	global $wpdb;

	$bffrm_settings = get_option( 'bffrm_settings', [] );
	$bffrm_remove   = is_array( $bffrm_settings ) && ! empty( $bffrm_settings['remove_data_on_uninstall'] );

	// WPMAP-479: opt-in on purpose. Remove Data on Uninstall defaults to OFF, so a
	// plain delete removes nothing. That is an intentional, product-owner-approved
	// exception to the "uninstall removes everything the plugin created" house rule
	// (the WooCommerce / Yoast / Contact Form 7 convention: silently destroying a
	// site's data by default is worse than leaving it). It is not an oversight;
	// do not tighten it without a new decision.
	if ( ! $bffrm_remove ) {
		return;
	}

	// Drop tables.
	$bffrm_tables = [
		$wpdb->prefix . 'bffrm_audit_log',
		$wpdb->prefix . 'bffrm_rate_limits',
		$wpdb->prefix . 'bffrm_submissions',
		$wpdb->prefix . 'bffrm_forms',
	];

	foreach ( $bffrm_tables as $bffrm_table ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$bffrm_table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	// Remove options.
	delete_option( 'bffrm_settings' );
	delete_option( 'bffrm_ip_hmac_key' );
	// The plugin writes THREE options and this removed two of them, so a
	// "Remove Data on Uninstall" run left bffrm_db_version behind while the
	// docblock above promised it removed all plugin data. Caught 2026-08-30 by
	// T-14-7, the first time that test had ever been allowed to execute.
	delete_option( 'bffrm_db_version' );
	// A TRANSIENT, not an option — AdminMenu sets it with set_transient(), so it
	// lives under _transient_bffrm_antispam_notice_dismissed and the matching
	// _transient_timeout_ row. delete_option() on the bare key matched nothing, so
	// both rows survived a "Remove Data on Uninstall" run that promised otherwise.
	delete_transient( 'bffrm_antispam_notice_dismissed' );

	// WPMAP-479: legacy token rate-limit transients. Before 1.2.0 (WPMAP-453)
	// TokenEndpoint::over_limit() wrote one bffrm_tok_<hash>_<minute> transient per
	// client per minute; it now counts in the object cache. An expired transient is
	// only deleted when it is read, and these names are never read again, so rows
	// from an upgraded site sit in wp_options for good. The name varies per client
	// and minute, so there is no key to delete_transient(); match the prefix. The
	// backslashes keep the LIKE underscores literal. Gated on the opt-in above like
	// every other removal in this function.
	$wpdb->query( "DELETE FROM `{$wpdb->prefix}options` WHERE option_name LIKE '\\_transient\\_bffrm\\_tok\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bffrm\\_tok\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

if ( is_multisite() ) {
	foreach ( get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	) as $bffrm_site_id ) {
		switch_to_blog( (int) $bffrm_site_id );
		bffrm_uninstall_site();
		restore_current_blog();
	}
} else {
	bffrm_uninstall_site();
}
