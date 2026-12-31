<?php
/**
 * Front-end injection of Microsoft Clarity with consent gating and WP/Woo tags.
 *
 * @package Tagbridge\Modules\Clarity
 */

namespace Tagbridge\Modules\Clarity\Frontend;

use Tagbridge\Core\Identity\Resolver;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Modules\Clarity\Settings;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;

/**
 * Outputs Microsoft Clarity on the front end.
 */
final class Enqueue {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_head', array( $this, 'print_snippet' ), 3 );
		add_action( 'init', array( $this, 'register_cookie_info' ) );
	}

	/**
	 * Register Clarity cookies with the WP Consent API when active.
	 *
	 * @return void
	 */
	public function register_cookie_info() {
		if ( ! function_exists( 'wp_add_cookie_info' ) || ! Settings::is_configured() ) {
			return;
		}

		wp_add_cookie_info(
			'_clck',
			'Microsoft Clarity',
			ConsentCategory::STATISTICS,
			__( '1 year', 'tagbridge' ),
			__( 'Persists the Microsoft Clarity user ID and preferences for heatmaps and session replay.', 'tagbridge' ),
			__( 'Anonymous visitor ID', 'tagbridge' )
		);
		wp_add_cookie_info(
			'_clsk',
			'Microsoft Clarity',
			ConsentCategory::STATISTICS,
			__( '1 day', 'tagbridge' ),
			__( 'Connects multiple page views by a visitor into a single Clarity session recording.', 'tagbridge' ),
			__( 'Session ID', 'tagbridge' )
		);
	}

	/**
	 * Print the Clarity loader, consent sync, and optional WP/Woo context tags.
	 *
	 * @return void
	 */
	public function print_snippet() {
		if ( ! Settings::is_configured() ) {
			return;
		}

		if ( is_admin() || is_feed() || is_embed() ) {
			return;
		}

		if ( PrivacyGate::is_user_excluded() || PrivacyGate::is_dnt_blocked() ) {
			return;
		}

		$project_id   = Settings::project_id();
		$consent_mode = GlobalSettings::consent_mode();
		$respect_dnt  = GlobalSettings::respect_dnt();
		$dnt_head     = $respect_dnt ? "if(navigator.doNotTrack==='1'||window.doNotTrack==='1'||navigator.globalPrivacyControl===true){return;}\n" : '';

		$loader = sprintf(
			'(function(c,l,a,r,i,t,y){c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);})(window,document,"clarity","script",%s);',
			wp_json_encode( $project_id )
		);

		$extras = $this->extra_calls( $consent_mode );

		if ( Policy::CONSENT_REQUIRE === $consent_mode ) {
			$js = $this->require_consent_js( $loader, $extras, $dnt_head );
			wp_print_inline_script_tag( $js, array( 'id' => 'tagbridge-clarity-consent' ) );
			return;
		}

		if ( Policy::CONSENT_COOKIELESS === $consent_mode ) {
			$js = $this->cookieless_consent_js( $loader, $extras, $dnt_head );
			wp_print_inline_script_tag( $js, array( 'id' => 'tagbridge-clarity-js' ) );
			return;
		}

		$js = "(function(){\n" . $dnt_head . $loader . ( '' !== $extras ? "\n" . $extras : '' ) . "\n})();";
		wp_print_inline_script_tag( $js, array( 'id' => 'tagbridge-clarity-js' ) );
	}

	/**
	 * Build optional clarity("identify", ...) and clarity("set", ...) calls.
	 *
	 * @param string $consent_mode Active global consent mode.
	 * @return string
	 */
	private function extra_calls( $consent_mode ) {
		$lines = array();

		if ( Settings::identify_logged_in() && is_user_logged_in() && ( Policy::CONSENT_OFF === $consent_mode || PrivacyGate::has_consent( ConsentCategory::STATISTICS ) ) ) {
			$user = wp_get_current_user();
			if ( is_object( $user ) && ! empty( $user->ID ) ) {
				$hash    = Resolver::stable_user_id( (int) $user->ID, wp_salt( 'auth' ) );
				$lines[] = 'window.clarity&&window.clarity("identify",' . wp_json_encode( $hash ) . ');';
			}
		}

		if ( Settings::custom_tags() ) {
			$tags = $this->collect_tags();
			foreach ( $tags as $key => $val ) {
				$lines[] = 'window.clarity&&window.clarity("set",' . wp_json_encode( (string) $key ) . ',' . wp_json_encode( (string) $val ) . ');';
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * Collect safe WordPress and WooCommerce session tags.
	 *
	 * @return array<string,string>
	 */
	private function collect_tags() {
		$tags = array();

		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			if ( is_object( $user ) && ! empty( $user->roles ) && is_array( $user->roles ) ) {
				$tags['user_role'] = (string) reset( $user->roles );
			}
		} else {
			$tags['user_role'] = 'guest';
		}

		if ( is_singular() && function_exists( 'get_post_type' ) ) {
			$post_type = get_post_type();
			if ( is_string( $post_type ) && '' !== $post_type ) {
				$tags['post_type'] = $post_type;
			}
		}

		if ( function_exists( 'WC' ) ) {
			$wc = WC();
			if ( is_object( $wc ) && ! empty( $wc->cart ) && method_exists( $wc->cart, 'get_cart_contents_count' ) ) {
				$tags['cart_items'] = (string) (int) $wc->cart->get_cart_contents_count();
			}
		}

		/**
		 * Filter custom session tags sent to Microsoft Clarity.
		 *
		 * @param array<string,string> $tags Key-value tags.
		 */
		return (array) apply_filters( 'tagbridge_clarity_tags', $tags );
	}

	/**
	 * Cache-safe Require Consent wrapper for Clarity.
	 *
	 * @param string $loader   Clarity loader snippet.
	 * @param string $extras   Optional identify/set calls.
	 * @param string $dnt_head Optional DNT guard.
	 * @return string
	 */
	private function require_consent_js( $loader, $extras, $dnt_head ) {
		return $this->consent_js( $loader, $extras, $dnt_head, true );
	}

	/**
	 * Cache-safe Cookieless-until-consent wrapper.
	 *
	 * @param string $loader   Clarity loader snippet.
	 * @param string $extras   Optional identify/set calls.
	 * @param string $dnt_head Optional DNT guard.
	 * @return string
	 */
	private function cookieless_consent_js( $loader, $extras, $dnt_head ) {
		return $this->consent_js( $loader, $extras, $dnt_head, false );
	}

	/**
	 * Resolve analytics/marketing independently in the browser. Never queue
	 * identifiers or personalized tags before verified statistics consent.
	 *
	 * @param string $loader   Clarity loader snippet.
	 * @param string $extras   Optional identify/set calls.
	 * @param string $dnt_head Optional DNT guard.
	 * @param bool   $require_consent  Delay the SDK itself until statistics consent.
	 * @return string
	 */
	private function consent_js( $loader, $extras, $dnt_head, $require_consent ) {
		$cat = wp_json_encode( ConsentCategory::STATISTICS );
		$mkt = wp_json_encode( ConsentCategory::MARKETING );

		return "(function(){\n" . $dnt_head
			. 'var cat=' . $cat . ',mkt=' . $mkt . ',required=' . ( $require_consent ? 'true' : 'false' ) . ',identified=false,lastConsent=null;'
			. 'function ok(c){return typeof window.tagbridgeHasConsent==="function"&&window.tagbridgeHasConsent(c)===true;}'
			. 'function sync(){var granted=ok(cat);if(!window.__tagbridgeClarityLoaded){if(required&&!granted){return;}window.__tagbridgeClarityLoaded=true;' . $loader . '}'
			. 'if(!window.clarity){return;}var ads=(!required||granted)&&ok(mkt),state=String(granted)+":"+String(ads);if(state!==lastConsent){window.clarity("consentv2",{analytics_Storage:granted?"granted":"denied",ad_Storage:ads?"granted":"denied"});lastConsent=state;}'
			. 'if(granted&&!identified){' . $extras . '}identified=granted;}'
			. 'document.addEventListener(window.tagbridgeConsentEvent||"wp_listen_for_consent_change",sync);'
			. 'sync();if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",sync);}'
			. "\n})();";
	}
}
