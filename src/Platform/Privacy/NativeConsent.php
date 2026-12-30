<?php
/**
 * First-party visitor consent preferences.
 *
 * @package Tagbridge\Platform
 */

namespace Tagbridge\Platform\Privacy;

use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Settings\GlobalSettings;

/** Native consent storage and frontend controls. */
final class NativeConsent {

	/**
	 * Site-scoped cookie name. It contains only versioned category choices.
	 *
	 * @return string
	 */
	public static function cookie_name() {
		return 'tagbridge_consent_v1_' . ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1 ) . ( defined( 'COOKIEHASH' ) ? '_' . substr( COOKIEHASH, 0, 12 ) : '' );
	}

	/**
	 * Decode a strictly formatted preference value.
	 *
	 * @param mixed $value Cookie value.
	 * @return array|null
	 */
	public static function decode( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/\A1\.[01]{4}\z/', $value ) ) {
			return null;
		}
		return array(
			ConsentCategory::FUNCTIONAL           => '1' === $value[2],
			ConsentCategory::PREFERENCES          => '1' === $value[3],
			ConsentCategory::STATISTICS           => '1' === $value[4],
			ConsentCategory::STATISTICS_ANONYMOUS => '1' === $value[4],
			ConsentCategory::MARKETING            => '1' === $value[5],
		);
	}

	/**
	 * Read the current visitor's explicit category choice.
	 *
	 * @param string $category Consent category.
	 * @return bool
	 */
	public static function has_consent( $category ) {
		$key = self::cookie_name();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict grammar validated by decode().
		$value   = isset( $_COOKIE[ $key ] ) && is_string( $_COOKIE[ $key ] ) ? wp_unslash( $_COOKIE[ $key ] ) : null;
		$choices = self::decode( $value );
		return true === ( $choices[ $category ] ?? false );
	}

	/**
	 * Register browser consent integration before individual trackers.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'wp_head', array( self::class, 'print_resolver' ), 0 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Provide one authoritative consent resolver without replacing WordPress APIs.
	 *
	 * @return void
	 */
	public static function print_resolver() {
		if ( Policy::CONSENT_OFF === GlobalSettings::consent_mode() || is_admin() || is_feed() || is_embed() ) {
			return;
		}
		$config = array(
			'source' => PrivacyGate::consent_provider(),
			'cookie' => self::cookie_name(),
		);
		$js     = <<<'JS'
(function(c){
window.tagbridgeConsentEvent=c.source==='native'?'tagbridge_consent_change':'wp_listen_for_consent_change';
var index={functional:0,preferences:1,statistics:2,'statistics-anonymous':2,marketing:3};
window.tagbridgeHasConsent=function(category){
 if(c.source==='external'){
  try{return typeof window.wp_has_consent==='function'&&window.wp_has_consent(category)===true;}catch(e){return false;}
 }
 if(c.source!=='native'||!Object.prototype.hasOwnProperty.call(index,category))return false;
 var token=document.cookie.split(';').map(function(s){return s.trim();}).filter(function(s){return s.indexOf(c.cookie+'=')===0;});
 if(token.length!==1)return false;
 var value=token[0].slice(c.cookie.length+1);
 return value.length===6&&/^1\.[01]{4}$/.test(value)&&value.charAt(2+index[category])==='1';
};
})(%s);
JS;
		wp_print_inline_script_tag( sprintf( $js, wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) ), array( 'id' => 'tagbridge-consent-resolver' ) );
	}

	/**
	 * Load the native banner only when Tagbridge is the selected provider.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( Policy::CONSENT_OFF === GlobalSettings::consent_mode() || 'native' !== PrivacyGate::consent_provider() || is_admin() || is_feed() || is_embed() ) {
			return;
		}
		wp_enqueue_style( 'tagbridge-consent', TAGBRIDGE_URL . 'assets/css/consent.css', array(), TAGBRIDGE_VERSION );
		wp_enqueue_script( 'tagbridge-consent', TAGBRIDGE_URL . 'assets/js/consent.js', array(), TAGBRIDGE_VERSION, true );
		$config = array(
			'cookie'     => self::cookie_name(),
			'path'       => '/',
			'privacyUrl' => get_privacy_policy_url(),
			'strings'    => array(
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
			),
		);
		wp_add_inline_script( 'tagbridge-consent', 'window.tagbridgeConsentConfig=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
	}
}
