<?php
/**
 * Uninstall cleanup.
 *
 * @package Tagbridge
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove all plugin data for the current site.
 *
 * @return void
 */
function tagbridge_uninstall_cleanup_site() {
	delete_option( 'tagbridge' );

	delete_metadata( 'user', 0, 'tagbridge_setup_notice_dismissed', '', true );

	global $wpdb;
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		"DELETE FROM {$wpdb->options} WHERE LEFT(option_name, 21) = '_transient_tagbridge_' OR LEFT(option_name, 29) = '_transient_timeout_tagbridge_' OR LEFT(option_name, 19) = 'tagbridge_wc_claim_'"
	);
}

if ( is_multisite() ) {
	$tagbridge_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $tagbridge_site_ids as $tagbridge_site_id ) {
		switch_to_blog( (int) $tagbridge_site_id );
		tagbridge_uninstall_cleanup_site();
		restore_current_blog();
	}
	unset( $tagbridge_site_ids, $tagbridge_site_id );
} else {
	tagbridge_uninstall_cleanup_site();
}
