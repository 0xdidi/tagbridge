<?php
/**
 * Meta integration settings.
 *
 * @package Tagbridge\Modules\Meta
 */

namespace Tagbridge\Modules\Meta;

use Tagbridge\Core\Events\Schema;
use Tagbridge\Platform\Settings\Options;

/** Stores only explicit opt-in configuration. */
final class Settings {

	/**
	 * Defaults for the Meta integration.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'pixel_id'        => '',
			'access_token'    => '',
			'test_event_code' => '',
			'pageviews'       => false,
			'paired_views'    => false,
			'advanced_match'  => false,
			'catalog_ids'     => 'variation',
			'events'          => array(
				Schema::PRODUCT_VIEWED        => true,
				Schema::PRODUCT_ADDED_TO_CART => true,
				Schema::CHECKOUT_STARTED      => true,
				Schema::ORDER_COMPLETED       => true,
				Schema::FORM_SUBMITTED        => false,
				Schema::USER_REGISTERED       => false,
			),
		);
	}

	/**
	 * Read current settings.
	 *
	 * @return array
	 */
	public static function all() {
		$defaults           = self::defaults();
		$stored             = Options::module_data( Module::ID );
		$settings           = array_intersect_key( $stored, $defaults ) + $defaults;
		$settings['events'] = array_intersect_key( (array) $settings['events'], $defaults['events'] ) + $defaults['events'];
		return $settings;
	}

	/**
	 * Sanitize admin input. Blank token input retains the stored token unless cleared.
	 *
	 * @param array $raw Submitted fields.
	 * @return array
	 */
	public static function sanitize( array $raw ) {
		$current = self::all();
		foreach ( array( 'pixel_id', 'test_event_code' ) as $key ) {
			if ( isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ) {
				$current[ $key ] = trim( sanitize_text_field( $raw[ $key ] ) );
			}
		}
		if ( ! empty( $raw['clear_token'] ) ) {
			$current['access_token'] = '';
		} elseif ( isset( $raw['access_token'] ) && is_string( $raw['access_token'] ) && '' !== trim( $raw['access_token'] ) ) {
			$current['access_token'] = trim( sanitize_text_field( $raw['access_token'] ) );
		}
		if ( isset( $raw['catalog_ids'] ) && in_array( $raw['catalog_ids'], array( 'variation', 'product', 'sku' ), true ) ) {
			$current['catalog_ids'] = $raw['catalog_ids'];
		}
		if ( isset( $raw['tracking_present'] ) ) {
			$current['pageviews']      = ! empty( $raw['pageviews'] );
			$current['paired_views']   = ! empty( $raw['paired_views'] );
			$current['advanced_match'] = ! empty( $raw['advanced_match'] );
			foreach ( array_keys( self::defaults()['events'] ) as $event ) {
				$current['events'][ $event ] = ! empty( $raw['events'][ $event ] );
			}
		}
		return $current;
	}

	/**
	 * Validate a numeric Meta pixel or dataset ID.
	 *
	 * @param mixed $id ID.
	 * @return bool
	 */
	public static function valid_id( $id ) {
		return is_string( $id ) && 1 === preg_match( '/^[1-9][0-9]{4,24}$/D', $id );
	}

	/**
	 * Check whether an ID is configured.
	 *
	 * @return bool
	 */
	public static function configured() {
		return self::valid_id( self::all()['pixel_id'] );
	}

	/**
	 * Check whether CAPI credentials are configured.
	 *
	 * @return bool
	 */
	public static function server_configured() {
		return self::configured() && '' !== self::all()['access_token'];
	}
}
