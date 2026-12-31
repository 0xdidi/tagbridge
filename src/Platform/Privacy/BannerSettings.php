<?php
/**
 * Presentation-only settings for the built-in visitor consent banner.
 *
 * @package Tagbridge\Platform\Privacy
 */

namespace Tagbridge\Platform\Privacy;

use Tagbridge\Platform\Settings\Options;

/** Separates banner appearance from consent decisions and delivery settings. */
final class BannerSettings {

	const SLICE = 'consent_banner';

	/**
	 * Default visual settings. Empty text overrides retain translated defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'layout'          => 'card',
			'position'        => 'bottom-center',
			'manage_position' => 'bottom-right',
			'theme'           => 'light',
			'background'      => '#ffffff',
			'text'            => '#17212b',
			'primary'         => '#1c4a72',
			'primary_text'    => '#ffffff',
			'border'          => '#707d8c',
			'font'            => 'system',
			'font_size'       => '14',
			'radius'          => '12',
			'button_radius'   => '6',
			'width'           => '560',
			'shadow'          => 'subtle',
			'privacy_url'     => '',
			'strings'         => array(),
			'custom_css'      => '',
		);
	}

	/**
	 * Localized default wording.
	 *
	 * @return array
	 */
	public static function default_strings() {
		return array(
			'title'       => __( 'Your privacy choices', 'tagbridge' ),
			'description' => __( 'Choose which optional services this site can use. You can change your choices at any time.', 'tagbridge' ),
			'essential'   => __( 'Essential storage keeps your privacy choices. Optional services are controlled below.', 'tagbridge' ),
			'functional'  => __( 'Functional services', 'tagbridge' ),
			'preferences' => __( 'Preferences', 'tagbridge' ),
			'statistics'  => __( 'Analytics', 'tagbridge' ),
			'marketing'   => __( 'Marketing', 'tagbridge' ),
			'accept'      => __( 'Accept all', 'tagbridge' ),
			'reject'      => __( 'Reject optional', 'tagbridge' ),
			'customize'   => __( 'Customize', 'tagbridge' ),
			'save'        => __( 'Save preferences', 'tagbridge' ),
			'manage'      => __( 'Privacy preferences', 'tagbridge' ),
			'policy'      => __( 'Privacy policy', 'tagbridge' ),
			'error'       => __( 'Your choices could not be saved. Previous choices remain in effect.', 'tagbridge' ),
		);
	}

	/**
	 * Allowed text override lengths.
	 *
	 * @return array
	 */
	public static function text_limits() {
		return array(
			'title'       => 120,
			'description' => 600,
			'essential'   => 400,
			'functional'  => 60,
			'preferences' => 60,
			'statistics'  => 60,
			'marketing'   => 60,
			'accept'      => 60,
			'reject'      => 60,
			'customize'   => 60,
			'save'        => 60,
			'manage'      => 60,
			'policy'      => 60,
		);
	}

	/**
	 * Restrict text overrides to plain, bounded text.
	 *
	 * @param array $input Submitted strings.
	 * @return array
	 */
	private static function sanitize_strings( array $input ) {
		$clean = array();
		foreach ( self::text_limits() as $key => $limit ) {
			if ( isset( $input[ $key ] ) && is_string( $input[ $key ] ) ) {
				$value = wp_html_excerpt( sanitize_text_field( $input[ $key ] ), $limit, '' );
				if ( '' !== $value ) {
					$clean[ $key ] = $value;
				}
			}
		}
		return $clean;
	}

	/**
	 * Parse a limited CSS declaration list for the banner panel. No selectors,
	 * URLs, at-rules, or properties that can hide consent controls.
	 *
	 * @param mixed $value Submitted declarations.
	 * @return string
	 */
	public static function sanitize_css( $value ) {
		if ( ! is_string( $value ) || strlen( $value ) > 1000 ) {
			return '';
		}
		$rules        = array(
			'letter-spacing' => '/\A(?:normal|0|[01](?:\.[0-9]+)?px)\z/',
			'line-height'    => '/\A(?:1\.[2-9][0-9]?|2(?:\.0)?)\z/',
			'font-weight'    => '/\A(?:normal|400|500|600|700)\z/',
			'text-align'     => '/\A(?:left|right|center|start|end)\z/',
			'padding'        => '/\A(?:1[2-9]|[23][0-9]|40)px\z/',
			'border-width'   => '/\A[0-3]px\z/',
		);
		$declarations = array();
		foreach ( explode( ';', $value ) as $entry ) {
			$parts = explode( ':', trim( $entry ), 2 );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			$key   = strtolower( trim( $parts[0] ) );
			$style = strtolower( trim( $parts[1] ) );
			if ( isset( $rules[ $key ] ) && preg_match( $rules[ $key ], $style ) ) {
				$declarations[ $key ] = $key . ': ' . $style . ';';
			}
		}
		return implode( "\n", $declarations );
	}

	/**
	 * Normalize submitted or previously stored presentation values.
	 *
	 * @param array $input Unslashed settings.
	 * @return array
	 */
	public static function sanitize( array $input ) {
		$clean = self::defaults();
		$enums = array(
			'layout'          => array( 'card', 'bar', 'modal' ),
			'position'        => array( 'bottom-center', 'top-center', 'bottom-left', 'bottom-right', 'top-left', 'top-right', 'center' ),
			'manage_position' => array( 'bottom-left', 'bottom-right', 'top-left', 'top-right' ),
			'theme'           => array( 'light', 'dark', 'custom' ),
			'font'            => array( 'system', 'inherit' ),
			'shadow'          => array( 'none', 'subtle' ),
		);
		foreach ( $enums as $key => $allowed ) {
			if ( isset( $input[ $key ] ) && in_array( $input[ $key ], $allowed, true ) ) {
				$clean[ $key ] = $input[ $key ];
			}
		}
		foreach ( array( 'background', 'text', 'primary', 'primary_text', 'border' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_string( $input[ $key ] ) && preg_match( '/\A#[0-9a-fA-F]{6}\z/', $input[ $key ] ) ) {
				$clean[ $key ] = strtolower( $input[ $key ] );
			}
		}
		$ranges = array(
			'font_size'     => array( 12, 20 ),
			'radius'        => array( 0, 24 ),
			'button_radius' => array( 0, 24 ),
			'width'         => array( 320, 800 ),
		);
		foreach ( $ranges as $key => $range ) {
			if ( isset( $input[ $key ] ) && ( is_int( $input[ $key ] ) || ( is_string( $input[ $key ] ) && preg_match( '/\A[0-9]{1,4}\z/', $input[ $key ] ) ) ) ) {
				$clean[ $key ] = (string) max( $range[0], min( $range[1], (int) $input[ $key ] ) );
			}
		}
		if ( isset( $input['privacy_url'] ) && is_string( $input['privacy_url'] ) && preg_match( '#\Ahttps?://#i', $input['privacy_url'] ) ) {
			$clean['privacy_url'] = esc_url_raw( $input['privacy_url'], array( 'http', 'https' ) );
		}
		$clean['strings']    = self::sanitize_strings( is_array( $input['strings'] ?? null ) ? $input['strings'] : array() );
		$clean['custom_css'] = self::sanitize_css( $input['custom_css'] ?? '' );
		return $clean;
	}

	/**
	 * Read the current site's settings without coupling them to delivery.
	 *
	 * @return array
	 */
	public static function all() {
		return self::sanitize( Options::module_data( self::SLICE ) );
	}

	/**
	 * Save presentation settings only.
	 *
	 * @param array $input Unslashed form data.
	 * @return void
	 */
	public static function save( array $input ) {
		Options::save_module_data( self::SLICE, self::sanitize( $input ) );
	}

	/**
	 * Build configuration shared by the frontend renderer and admin preview.
	 *
	 * @return array
	 */
	public static function presentation() {
		$settings = self::all();
		$strings  = array_merge( self::default_strings(), $settings['strings'] );

		/**
		 * Customize banner messages for the current locale. Values are plain
		 * text and must use the existing wording keys.
		 *
		 * @param array $strings Current visitor-facing messages.
		 */
		$localized = apply_filters( 'tagbridge_consent_banner_strings', $strings );
		if ( is_array( $localized ) ) {
			$strings = array_merge( $strings, self::sanitize_strings( $localized ) );
		}
		$privacy_url = '' !== $settings['privacy_url'] ? $settings['privacy_url'] : get_privacy_policy_url();
		unset( $settings['strings'], $settings['privacy_url'] );
		return array(
			'appearance' => $settings,
			'strings'    => $strings,
			'privacyUrl' => $privacy_url,
		);
	}
}
