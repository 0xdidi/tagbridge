<?php
/**
 * Webhooks module settings: defaults, typed accessors, and sanitization.
 *
 * @package Tagbridge\Modules\Webhooks
 */

namespace Tagbridge\Modules\Webhooks;

use Tagbridge\Core\Events\Schema;
use Tagbridge\Platform\Settings\Options;

/**
 * Settings accessor for the Webhooks module.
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
		$events = array();
		foreach ( array_keys( Schema::all_events() ) as $key ) {
			$events[ $key ] = true;
		}

		return array(
			'endpoint_url'           => '',
			'secret'                 => '',
			'allow_private_endpoint' => false,
			'events'                 => $events,
		);
	}

	/**
	 * Get the full, defaults-merged settings array.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}

		$stored           = Options::module_data( Module::ID );
		$defaults         = self::defaults();
		$merged           = array_merge( $defaults, $stored );
		$merged['events'] = array_merge(
			$defaults['events'],
			isset( $stored['events'] ) && is_array( $stored['events'] ) ? $stored['events'] : array()
		);

		self::$cache = $merged;

		return $merged;
	}

	/**
	 * Clear the in-request cache.
	 *
	 * @return void
	 */
	public static function flush_cache() {
		self::$cache = null;
	}

	/**
	 * Configured webhook endpoint URL.
	 *
	 * @return string
	 */
	public static function endpoint_url() {
		return (string) self::all()['endpoint_url'];
	}

	/**
	 * Whether a site administrator explicitly allows private-network endpoints.
	 *
	 * @return bool
	 */
	public static function allow_private_endpoint() {
		return ! empty( self::all()['allow_private_endpoint'] );
	}

	/**
	 * Optional HMAC signing secret.
	 *
	 * @return string
	 */
	public static function secret() {
		return (string) self::all()['secret'];
	}

	/**
	 * Per-event enablement map.
	 *
	 * @return array<string,bool>
	 */
	public static function events() {
		return (array) self::all()['events'];
	}

	/**
	 * Whether a specific event is enabled for webhook delivery.
	 *
	 * @param string $event_name Event name.
	 * @return bool
	 */
	public static function is_event_enabled( $event_name ) {
		$events = self::events();
		return ! empty( $events[ $event_name ] );
	}

	/**
	 * Whether a valid endpoint URL is saved.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== self::endpoint_url();
	}

	/**
	 * Sanitize untrusted input into clean Webhooks settings.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $input ) {
		$current = self::all();
		unset( $current['_endpoint_url_invalid'] );

		if ( isset( $input['endpoint_url'] ) && is_string( $input['endpoint_url'] ) ) {
			// Do not run sanitize_text_field() over a URL: it strips %-encoded
			// octets and mangles signed webhook URLs. esc_url_raw() is the
			// sanitizer. An invalid URL is never stored raw: it clears the
			// endpoint and flags the input so before_save() can reject the
			// save with a clear message instead of silently keeping the old URL.
			$raw = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $input['endpoint_url'] ) );
			if ( '' === $raw ) {
				$current['endpoint_url'] = '';
			} else {
				$escaped                 = esc_url_raw( $raw, array( 'http', 'https' ) );
				$current['endpoint_url'] = $escaped;
				if ( '' === $escaped ) {
					$current['_endpoint_url_invalid'] = true;
				}
			}
		}

		if ( ! empty( $input['secret_clear'] ) ) {
			$current['secret'] = '';
		} elseif ( isset( $input['secret'] ) && is_string( $input['secret'] ) ) {
			// Blank means "keep the saved secret" (it is never echoed back
			// into the form). Strip only control characters so secrets
			// containing % or other punctuation survive intact.
			$secret = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $input['secret'] ) );
			if ( '' !== $secret ) {
				$current['secret'] = $secret;
			}
		}

		if ( isset( $input['endpoint_url'] ) || array_key_exists( 'allow_private_endpoint', $input ) ) {
			$current['allow_private_endpoint'] = ! empty( $input['allow_private_endpoint'] );
		}

		if ( isset( $input['events'] ) && is_array( $input['events'] ) ) {
			$raw_events = wp_unslash( $input['events'] );
			$events     = $current['events'];
			foreach ( array_keys( $events ) as $key ) {
				$events[ $key ] = ! empty( $raw_events[ $key ] );
			}
			$current['events'] = $events;
		}

		return $current;
	}
}
