<?php
/**
 * Microsoft Clarity module settings.
 *
 * @package Tagbridge\Modules\Clarity
 */

namespace Tagbridge\Modules\Clarity;

use Tagbridge\Platform\Settings\Options;

/**
 * Settings accessor for the Microsoft Clarity module.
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
		return array(
			'project_id'         => '',
			'identify_logged_in' => true,
			'custom_tags'        => true,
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

		$stored      = Options::module_data( Module::ID );
		self::$cache = array_merge( self::defaults(), $stored );

		return self::$cache;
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
	 * Clarity Project ID.
	 *
	 * @return string
	 */
	public static function project_id() {
		return (string) self::all()['project_id'];
	}

	/**
	 * Whether to identify logged-in users with a hashed ID.
	 *
	 * @return bool
	 */
	public static function identify_logged_in() {
		return ! empty( self::all()['identify_logged_in'] );
	}

	/**
	 * Whether to attach WordPress and WooCommerce custom tags.
	 *
	 * @return bool
	 */
	public static function custom_tags() {
		return ! empty( self::all()['custom_tags'] );
	}

	/**
	 * Validate a Clarity Project ID format.
	 *
	 * @param string $project_id Raw project id.
	 * @return bool
	 */
	public static function is_valid_project_id( $project_id ) {
		return is_string( $project_id ) && 1 === preg_match( '/^[A-Za-z0-9]{4,32}$/', trim( $project_id ) );
	}

	/**
	 * Whether Clarity is configured.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return self::is_valid_project_id( self::project_id() );
	}

	/**
	 * Sanitize untrusted input.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $input ) {
		$current = self::all();

		if ( isset( $input['project_id'] ) ) {
			$current['project_id'] = trim( sanitize_text_field( wp_unslash( $input['project_id'] ) ) );
		}

		if ( isset( $input['__present'] ) ) {
			$current['identify_logged_in'] = ! empty( $input['identify_logged_in'] );
			$current['custom_tags']        = ! empty( $input['custom_tags'] );
		}

		return $current;
	}
}
