<?php
/**
 * Plausible browser analytics settings.
 *
 * @package Tagbridge\Modules\Plausible
 */

namespace Tagbridge\Modules\Plausible;

use Tagbridge\Platform\Settings\Options;

/** Personalized cloud script or an explicitly configured same-origin proxy. */
final class Settings {

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'script_url'     => '',
			'proxy_endpoint' => '',
			'pageviews'      => true,
			'product_goal'   => false,
			'purchase_goal'  => false,
			'site_domain'    => '',
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array
	 */
	public static function all() {
		$defaults = self::defaults();
		return array_intersect_key( Options::module_data( Module::ID ), $defaults ) + $defaults;
	}

	/**
	 * Clean form input.
	 *
	 * @param array $raw Input.
	 * @return array
	 */
	public static function sanitize( array $raw ) {
		$settings = self::all();
		foreach ( array( 'script_url', 'proxy_endpoint', 'site_domain' ) as $key ) {
			if ( is_string( $raw[ $key ] ?? null ) ) {
				$settings[ $key ] = trim( sanitize_text_field( $raw[ $key ] ) );
			}
		}
		if ( isset( $raw['tracking_present'] ) ) {
			$settings['pageviews']     = ! empty( $raw['pageviews'] );
			$settings['product_goal']  = ! empty( $raw['product_goal'] );
			$settings['purchase_goal'] = ! empty( $raw['purchase_goal'] );
		}
		return $settings;
	}

	/**
	 * Validate a relative same-origin proxy path.
	 *
	 * @param mixed $path Candidate.
	 * @return bool
	 */
	public static function relative_path( $path ) {
		return is_string( $path ) && strlen( $path ) <= 255 && 1 === preg_match( '#^/[A-Za-z0-9][A-Za-z0-9/_.-]*$#D', $path ) && false === strpos( $path, '//' ) && false === strpos( $path, '..' );
	}

	/**
	 * Validate a personalized official script or same-origin JS proxy.
	 *
	 * @param mixed $url Candidate.
	 * @return bool
	 */
	public static function valid_script( $url ) {
		return is_string( $url ) && ( 1 === preg_match( '#^https://plausible\.io/js/pa-[A-Za-z0-9_-]{1,200}\.js$#D', $url ) || ( self::relative_path( $url ) && '.js' === substr( $url, -3 ) ) );
	}

	/**
	 * Verify a coherent browser configuration.
	 *
	 * @param array $config Settings.
	 * @return bool
	 */
	public static function valid( array $config ) {
		$script   = $config['script_url'];
		$endpoint = $config['proxy_endpoint'];
		return self::valid_script( $script ) && ( '' === $endpoint || self::relative_path( $endpoint ) ) && ( ! self::relative_path( $script ) || '' !== $endpoint );
	}
	/**
	 * Plausible analytics site domain (without scheme, port or path).
	 *
	 * @param mixed $domain Site domain.
	 * @return bool
	 */
	public static function valid_domain( $domain ) {
		return is_string( $domain ) && strlen( $domain ) <= 253 && 1 === preg_match( '/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/iD', $domain ) && false === strpos( $domain, '..' );
	}

	/**
	 * Revenue delivery is explicitly cloud-only; never silently bypass a proxy.
	 *
	 * @param array $config Settings.
	 * @return bool
	 */
	public static function revenue_configured( array $config ) {
		return ! empty( $config['purchase_goal'] ) && self::valid( $config ) && '' === $config['proxy_endpoint'] && ! self::relative_path( $config['script_url'] ) && self::valid_domain( $config['site_domain'] );
	}
}
