<?php
/**
 * Google Analytics 4 module settings.
 *
 * @package Tagbridge\Modules\GA4
 */

namespace Tagbridge\Modules\GA4;

use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\GA4\Mapper;
use Tagbridge\Platform\Settings\Options;

/**
 * Settings accessor for the GA4 module.
 */
final class Settings {

	/**
	 * Cached merged settings for the current request.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $cache = null;

	/**
	 * Default settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		$server = array( 'enabled' => true );
		foreach ( array_keys( Schema::all_events() ) as $key ) {
			$server[ $key ] = true;
		}

		return array(
			'measurement_id' => '',
			'api_secret'     => '',
			'client'         => array(
				'pageviews' => true,
				'user_id'   => false,
			),
			'server_events'  => $server,
		);
	}

	/**
	 * Get defaults-merged settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}

		$stored   = Options::module_data( Module::ID );
		$defaults = self::defaults();
		$merged   = array_merge( $defaults, $stored );

		foreach ( array( 'client', 'server_events' ) as $group ) {
			$merged[ $group ] = array_merge(
				$defaults[ $group ],
				isset( $stored[ $group ] ) && is_array( $stored[ $group ] ) ? $stored[ $group ] : array()
			);
		}

		self::$cache = $merged;

		return $merged;
	}

	/**
	 * Clear in-request cache.
	 *
	 * @return void
	 */
	public static function flush_cache() {
		self::$cache = null;
	}

	/**
	 * Measurement ID (G-XXXXXXXXXX).
	 *
	 * @return string
	 */
	public static function measurement_id() {
		return (string) self::all()['measurement_id'];
	}

	/**
	 * Measurement Protocol API secret (optional; required for server-side events).
	 *
	 * @return string
	 */
	public static function api_secret() {
		return (string) self::all()['api_secret'];
	}

	/**
	 * Client-side settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function client() {
		return (array) self::all()['client'];
	}

	/**
	 * Server-side event toggles.
	 *
	 * @return array<string,bool>
	 */
	public static function server_events() {
		return (array) self::all()['server_events'];
	}

	/**
	 * Whether a specific server-side event is enabled.
	 *
	 * @param string $event_key Schema key.
	 * @return bool
	 */
	public static function is_server_event_enabled( $event_key ) {
		$events = self::server_events();
		return ! empty( $events['enabled'] ) && ! empty( $events[ $event_key ] );
	}

	/**
	 * Whether GA4 has a valid Measurement ID configured.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return Mapper::is_valid_measurement_id( self::measurement_id() );
	}

	/**
	 * Whether server-side Measurement Protocol delivery is configured.
	 *
	 * @return bool
	 */
	public static function is_mp_configured() {
		return self::is_configured() && '' !== self::api_secret();
	}

	/**
	 * Sanitize raw settings input.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $input ) {
		$current = self::all();

		if ( isset( $input['measurement_id'] ) ) {
			$current['measurement_id'] = strtoupper( trim( sanitize_text_field( wp_unslash( $input['measurement_id'] ) ) ) );
		}

		if ( ! empty( $input['api_secret_clear'] ) ) {
			$current['api_secret'] = '';
		} elseif ( isset( $input['api_secret'] ) && is_string( $input['api_secret'] ) ) {
			// Blank means "keep the saved secret" (never echoed into the
			// form). Strip only control characters; sanitize_text_field()
			// would mangle secrets containing %-encoded sequences.
			$secret = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_unslash( $input['api_secret'] ) ) );
			if ( '' !== $secret ) {
				$current['api_secret'] = $secret;
			}
		}

		if ( isset( $input['client'] ) && is_array( $input['client'] ) ) {
			$raw               = wp_unslash( $input['client'] );
			$current['client'] = array(
				'pageviews' => ! empty( $raw['pageviews'] ),
				'user_id'   => ! empty( $raw['user_id'] ),
			);
		}

		if ( isset( $input['server_events'] ) && is_array( $input['server_events'] ) ) {
			$raw_server = wp_unslash( $input['server_events'] );
			$server     = $current['server_events'];
			foreach ( array_keys( $server ) as $key ) {
				$server[ $key ] = ! empty( $raw_server[ $key ] );
			}
			$current['server_events'] = $server;
		}

		return $current;
	}
}
