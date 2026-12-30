<?php
/**
 * Klaviyo lifecycle integration configuration.
 *
 * @package Tagbridge\Modules\Klaviyo
 */

namespace Tagbridge\Modules\Klaviyo;

use Tagbridge\Core\Events\Schema;
use Tagbridge\Platform\Settings\Options;

/** Credentials and explicitly selected marketing events. */
final class Settings {

	/**
	 * Default configuration.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'private_key'     => '',
			'events'          => array(
				Schema::CHECKOUT_STARTED => true,
				Schema::ORDER_COMPLETED  => true,
				Schema::USER_REGISTERED  => false,
			),
			'ordered_product' => true,
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array
	 */
	public static function all() {
		$default          = self::defaults();
		$stored           = Options::module_data( Module::ID );
		$config           = array_intersect_key( $stored, $default ) + $default;
		$config['events'] = array_intersect_key( (array) $config['events'], $default['events'] ) + $default['events'];
		return $config;
	}

	/**
	 * Clean admin settings without exposing existing credentials.
	 *
	 * @param array $raw Input.
	 * @return array
	 */
	public static function sanitize( array $raw ) {
		$config = self::all();
		if ( ! empty( $raw['clear_key'] ) ) {
			$config['private_key'] = '';
		} elseif ( is_string( $raw['private_key'] ?? null ) && '' !== trim( $raw['private_key'] ) ) {
			$config['private_key'] = trim( sanitize_text_field( $raw['private_key'] ) );
		}
		if ( isset( $raw['events_present'] ) ) {
			foreach ( array_keys( $config['events'] ) as $event ) {
				$config['events'][ $event ] = ! empty( $raw['events'][ $event ] );
			}
			$config['ordered_product'] = ! empty( $raw['ordered_product'] );
		}
		return $config;
	}

	/**
	 * Check for a private API key, not a public site ID.
	 *
	 * @param mixed $key Candidate credential.
	 * @return bool
	 */
	public static function valid_key( $key ) {
		return is_string( $key ) && 1 === preg_match( '/^pk_[A-Za-z0-9_-]{12,250}$/D', $key );
	}

	/**
	 * Whether usable credentials exist.
	 *
	 * @return bool
	 */
	public static function configured() {
		return self::valid_key( self::all()['private_key'] );
	}
}
