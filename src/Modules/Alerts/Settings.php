<?php
/**
 * Slack and Discord alert settings.
 *
 * @package Tagbridge\Modules\Alerts
 */

namespace Tagbridge\Modules\Alerts;

use Tagbridge\Core\Events\Schema;
use Tagbridge\Platform\Settings\Options;

/** Independent webhook credentials and event routing for each chat provider. */
final class Settings {

	/**
	 * Supported destinations.
	 *
	 * @return array
	 */
	public static function providers() {
		return array( 'slack', 'discord' );
	}

	/**
	 * Default module configuration.
	 *
	 * @return array
	 */
	public static function defaults() {
		$destination = array(
			'url'    => '',
			'events' => array(
				Schema::ORDER_COMPLETED => true,
				Schema::PAYMENT_FAILED  => true,
				Schema::ORDER_REFUNDED  => false,
				Schema::ORDER_CANCELLED => false,
				Schema::USER_REGISTERED => false,
				Schema::FORM_SUBMITTED  => false,
			),
		);
		return array(
			'slack'   => $destination,
			'discord' => $destination,
		);
	}

	/**
	 * Merge the stored settings with safe defaults.
	 *
	 * @return array
	 */
	public static function all() {
		return self::normalize( Options::module_data( Module::ID ) );
	}

	/**
	 * Resolve defaults consistently for saved and incoming provider settings.
	 *
	 * @param array $stored Module settings.
	 * @return array
	 */
	public static function normalize( array $stored ) {
		$all = self::defaults();
		foreach ( self::providers() as $provider ) {
			$current                    = is_array( $stored[ $provider ] ?? null ) ? $stored[ $provider ] : array();
			$all[ $provider ]['url']    = is_string( $current['url'] ?? null ) ? $current['url'] : '';
			$all[ $provider ]['events'] = array_intersect_key( (array) ( $current['events'] ?? array() ), $all[ $provider ]['events'] ) + $all[ $provider ]['events'];
		}
		return $all;
	}

	/**
	 * Restrict secrets to official HTTPS webhook URL patterns.
	 *
	 * @param string $provider Destination.
	 * @param mixed  $url Candidate.
	 * @return bool
	 */
	public static function valid_url( $provider, $url ) {
		if ( ! is_string( $url ) || strlen( $url ) > 512 ) {
			return false;
		}
		if ( 'slack' === $provider ) {
			return 1 === preg_match( '#^https://hooks\.slack\.com/services/[A-Za-z0-9]+/[A-Za-z0-9]+/[A-Za-z0-9_-]+$#D', $url );
		}
		return 'discord' === $provider && 1 === preg_match( '#^https://discord\.com/api/webhooks/[0-9]+/[A-Za-z0-9_-]+$#D', $url );
	}

	/**
	 * Clean form input without revealing stored URLs.
	 *
	 * @param array $raw Submitted fields.
	 * @return array
	 */
	public static function sanitize( array $raw ) {
		$all = self::all();
		foreach ( self::providers() as $provider ) {
			$input = is_array( $raw[ $provider ] ?? null ) ? $raw[ $provider ] : array();
			if ( ! empty( $input['clear_url'] ) ) {
				$all[ $provider ]['url'] = '';
			} elseif ( is_string( $input['url'] ?? null ) && '' !== trim( $input['url'] ) ) {
				$all[ $provider ]['url'] = trim( sanitize_text_field( $input['url'] ) );
			}
			if ( isset( $input['present'] ) ) {
				foreach ( array_keys( $all[ $provider ]['events'] ) as $event ) {
					$all[ $provider ]['events'][ $event ] = ! empty( $input['events'][ $event ] );
				}
			}
		}
		return $all;
	}
}
