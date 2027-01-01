<?php
/**
 * Intercom Messenger configuration.
 *
 * @package Tagbridge\Modules\Intercom
 */

namespace Tagbridge\Modules\Intercom;

use Tagbridge\Platform\Settings\Options;

/** Workspace ID, fixed region and opt-in identity modes. */
final class Settings {

	/**
	 * Default configuration.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'app_id'        => '',
			'region'        => 'us',
			'secret'        => '',
			'guests'        => false,
			'identified'    => false,
			'account_pages' => false,
			'woo_context'   => false,
		);
	}

	/**
	 * Read stored settings.
	 *
	 * @return array
	 */
	public static function all() {
		$defaults = self::defaults();
		return array_intersect_key( Options::module_data( Module::ID ), $defaults ) + $defaults;
	}

	/**
	 * Sanitize settings.
	 *
	 * @param array $raw Submitted fields.
	 * @return array
	 */
	public static function sanitize( array $raw ) {
		$config = self::all();
		if ( is_string( $raw['app_id'] ?? null ) ) {
			$config['app_id'] = trim( sanitize_text_field( $raw['app_id'] ) );
		}
		if ( isset( $raw['region'] ) && in_array( $raw['region'], array( 'us', 'eu', 'au' ), true ) ) {
			$config['region'] = $raw['region'];
		}
		if ( ! empty( $raw['clear_secret'] ) ) {
			$config['secret'] = '';
		} elseif ( is_string( $raw['secret'] ?? null ) && '' !== trim( $raw['secret'] ) ) {
			$secret = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $raw['secret'] ) );
			if ( '' !== $secret ) {
				$config['secret'] = $secret;
			}
		}
		if ( isset( $raw['tracking_present'] ) ) {
			foreach ( array( 'guests', 'identified', 'account_pages', 'woo_context' ) as $flag ) {
				$config[ $flag ] = ! empty( $raw[ $flag ] );
			}
		}
		return $config;
	}

	/**
	 * Validate the public workspace identifier.
	 *
	 * @param mixed $id Candidate.
	 * @return bool
	 */
	public static function valid_id( $id ) {
		return is_string( $id ) && 1 === preg_match( '/^[a-z0-9]{4,20}$/D', $id );
	}

	/**
	 * Resolve a fixed official regional API base.
	 *
	 * @param string $region Region.
	 * @return string
	 */
	public static function api_base( $region ) {
		$origins = array(
			'us' => 'https://api-iam.intercom.io',
			'eu' => 'https://api-iam.eu.intercom.io',
			'au' => 'https://api-iam.au.intercom.io',
		);
		return $origins[ $region ] ?? '';
	}

	/**
	 * Whether at least one secure Messenger mode is enabled.
	 *
	 * @return bool
	 */
	public static function configured() {
		$config = self::all();
		return self::valid_id( $config['app_id'] ) && '' !== self::api_base( $config['region'] ) && ( ! empty( $config['guests'] ) || ( ! empty( $config['identified'] ) && is_string( $config['secret'] ) && '' !== $config['secret'] ) );
	}
}
