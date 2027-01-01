<?php
/**
 * Settings storage for the whole plugin.
 *
 * @package Tagbridge\Platform
 */

namespace Tagbridge\Platform\Settings;

/**
 * Central, module-agnostic settings accessor.
 */
final class Options {

	/**
	 * Option name for the single plugin settings array.
	 *
	 * @var string
	 */
	const OPTION_KEY = 'tagbridge';

	/**
	 * Cached settings for the current request.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $cache = null;

	/**
	 * The full stored settings array.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}

		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		self::$cache = $stored;

		return $stored;
	}

	/**
	 * Clear the in-request cache (useful in tests).
	 *
	 * @return void
	 */
	public static function flush_cache() {
		self::$cache = null;
	}

	/**
	 * Re-read the stored settings, bypassing the in-request cache.
	 *
	 * Mutators use this so a save never overwrites another request's (or an
	 * earlier network-validated save flow's) changes with a stale snapshot.
	 *
	 * @return array<string,mixed>
	 */
	private static function fresh() {
		self::$cache = null;
		return self::all();
	}

	/**
	 * Persist the full settings array without autoloading it.
	 *
	 * The array contains secrets (PostHog key, GA4 API secret, webhook
	 * signing secret), so it must not be loaded on every front-end request
	 * via the autoloaded-options cache.
	 *
	 * @param array<string,mixed> $all Full settings array.
	 * @return void
	 */
	private static function persist( array $all ) {
		$all['_autoload_migrated'] = 1;
		update_option( self::OPTION_KEY, $all, false );
		self::$cache = null;
	}

	/**
	 * One-time migration: stop autoloading the settings option on existing
	 * installs. The marker key makes the value change, so update_option()
	 * writes (and applies the autoload flag) even on WordPress versions
	 * that skip no-op updates. Safe to call on every request; after the
	 * first run it is a single array lookup on the already-loaded option.
	 *
	 * @return void
	 */
	public static function maybe_migrate_autoload() {
		$all = self::all();
		if ( empty( $all ) || ! empty( $all['_autoload_migrated'] ) ) {
			return;
		}
		self::persist( $all );
	}

	/**
	 * One-time migration: preserve configured module states across the default
	 * flip (PostHog default-on -> default-off; Webhooks default-off -> default-on).
	 *
	 * Seeds explicit toggles only when a module already has credentials stored
	 * and has no saved toggle key. Existing stored toggles are never overwritten,
	 * and unconfigured modules receive no seed so the new defaults apply.
	 *
	 * The marker is persisted even when the option is currently empty (fresh
	 * install) so a key or endpoint configured later is never mistaken for a
	 * pre-change configuration on a subsequent request. Safe to call on every
	 * request; after the first run it is a single array lookup.
	 *
	 * @return void
	 */
	public static function maybe_migrate_module_defaults() {
		$all = self::all();
		if ( ! empty( $all['_module_defaults_migrated'] ) ) {
			return;
		}

		$modules = ( isset( $all['modules'] ) && is_array( $all['modules'] ) ) ? $all['modules'] : array();
		$seeded  = false;

		$posthog_key = ( isset( $all['posthog'] ) && is_array( $all['posthog'] ) && isset( $all['posthog']['project_api_key'] ) && is_string( $all['posthog']['project_api_key'] ) )
			? trim( $all['posthog']['project_api_key'] )
			: '';
		if ( '' !== $posthog_key && ! array_key_exists( 'posthog', $modules ) ) {
			$modules['posthog'] = true;
			$seeded             = true;
		}

		$webhooks_url = ( isset( $all['webhooks'] ) && is_array( $all['webhooks'] ) && isset( $all['webhooks']['endpoint_url'] ) && is_string( $all['webhooks']['endpoint_url'] ) )
			? trim( $all['webhooks']['endpoint_url'] )
			: '';
		if ( '' !== $webhooks_url && ! array_key_exists( 'webhooks', $modules ) ) {
			$modules['webhooks'] = false;
			$seeded              = true;
		}

		if ( $seeded ) {
			$all['modules'] = $modules;
		}

		// Persist the marker even on an empty option so credentials saved later
		// on a fresh install are never mistaken for a pre-change configuration.
		$all['_module_defaults_migrated'] = 1;
		self::persist( $all );
	}

	/**
	 * Whether the stored settings contain any site/user data beyond internal
	 * migration marker keys (prefixed with '_').
	 *
	 * @param array<string,mixed>|null $all Optional settings array; reads stored options when null.
	 * @return bool
	 */
	public static function has_stored_settings( ?array $all = null ) {
		$data = null === $all ? self::all() : $all;
		foreach ( array_keys( $data ) as $key ) {
			if ( ! is_string( $key ) || 0 !== strpos( $key, '_' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a module is enabled. Falls back to the supplied default when the
	 * site owner has never toggled it.
	 *
	 * @param string $id      Module id.
	 * @param bool   $fallback Default enabled state when never toggled.
	 * @return bool
	 */
	public static function is_module_enabled( $id, $fallback = false ) {
		$all = self::all();
		if ( isset( $all['modules'] ) && is_array( $all['modules'] ) && array_key_exists( $id, $all['modules'] ) ) {
			return (bool) $all['modules'][ $id ];
		}
		return (bool) $fallback;
	}

	/**
	 * Enable or disable a module.
	 *
	 * @param string $id Module id.
	 * @param bool   $on Whether the module should be enabled.
	 * @return void
	 */
	public static function set_module_enabled( $id, $on ) {
		$all = self::fresh();
		if ( ! isset( $all['modules'] ) || ! is_array( $all['modules'] ) ) {
			$all['modules'] = array();
		}
		$all['modules'][ $id ] = (bool) $on;
		self::persist( $all );
	}

	/**
	 * The raw stored settings for one module (no defaults merged in).
	 *
	 * @param string $id Module id.
	 * @return array<string,mixed>
	 */
	public static function module_data( $id ) {
		$all = self::all();
		return ( isset( $all[ $id ] ) && is_array( $all[ $id ] ) ) ? $all[ $id ] : array();
	}

	/**
	 * Persist one module's settings slice.
	 *
	 * @param string              $id   Module id.
	 * @param array<string,mixed> $data Sanitized module settings.
	 * @return void
	 */
	public static function save_module_data( $id, array $data ) {
		$all        = self::fresh();
		$all[ $id ] = $data;
		self::persist( $all );
	}

	/**
	 * The raw stored global platform settings (no defaults merged in).
	 *
	 * @return array<string,mixed>
	 */
	public static function global_data() {
		$all = self::all();
		return ( isset( $all['global'] ) && is_array( $all['global'] ) ) ? $all['global'] : array();
	}

	/**
	 * Persist global platform settings while leaving module slices intact.
	 *
	 * @param array<string,mixed> $data Sanitized global settings.
	 * @return void
	 */
	public static function save_global_data( array $data ) {
		$all           = self::fresh();
		$all['global'] = $data;
		self::persist( $all );
	}

	/**
	 * Upcoming integration ids the site owner asked to be notified about.
	 *
	 * @return string[]
	 */
	public static function watchlist() {
		$all = self::all();
		return ( isset( $all['watchlist'] ) && is_array( $all['watchlist'] ) )
			? array_values( $all['watchlist'] )
			: array();
	}

	/**
	 * Whether an upcoming integration id is currently on the launch watchlist.
	 *
	 * @param string $id Upcoming integration id.
	 * @return bool
	 */
	public static function is_watched( $id ) {
		return in_array( (string) $id, self::watchlist(), true );
	}

	/**
	 * Add or remove an upcoming integration id from the local launch watchlist.
	 *
	 * @param string $id      Upcoming integration id.
	 * @param bool   $watched True to watch, false to remove.
	 * @return void
	 */
	public static function set_watched( $id, $watched ) {
		$id = (string) $id;
		if ( '' === $id ) {
			return;
		}

		$all  = self::fresh();
		$list = ( isset( $all['watchlist'] ) && is_array( $all['watchlist'] ) )
			? array_values( $all['watchlist'] )
			: array();

		if ( $watched ) {
			$list[] = $id;
			$list   = array_values( array_unique( $list ) );
		} else {
			$list = array_values( array_diff( $list, array( $id ) ) );
		}

		$all['watchlist'] = $list;
		self::persist( $all );
	}
}
