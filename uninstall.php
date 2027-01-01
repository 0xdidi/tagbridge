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
	foreach ( array( '_transient_tagbridge_', '_transient_timeout_tagbridge_', 'tagbridge_wc_claim_' ) as $prefix ) {
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' )
		);
	}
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
