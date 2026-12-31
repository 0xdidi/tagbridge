<?php
/**
 * Strictly isolated WP-CLI smoke-test consent provider.
 *
 * @package Tagbridge\Tests
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'TAGBRIDGE_DELIVERY_SMOKE_TEST' ) || ! TAGBRIDGE_DELIVERY_SMOKE_TEST ) {
	exit( 1 );
}

/**
 * Mock consent for synthetic events only.
 *
 * @param string $category Consent category.
 * @return bool
 */
if ( ! function_exists( 'wp_has_consent' ) ) {
	function wp_has_consent( $category ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
		return ! empty( $GLOBALS[ 'tagbridge_test_' . $category . '_consent' ] );
	}
}

/** Synthetic provider uses opt-in consent. */
if ( ! function_exists( 'wp_get_consent_type' ) ) {
	function wp_get_consent_type() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
		return 'optin';
	}
}
