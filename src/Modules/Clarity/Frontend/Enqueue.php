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
			$js = $this->require_consent_js( $loader . "\n" . $extras, $dnt_head );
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
	 * @param string $boot_js  Loader + tags JS.
	 * @param string $dnt_head Optional DNT guard.
	 * @return string
	 */
	private function require_consent_js( $boot_js, $dnt_head ) {
		$cookie = wp_json_encode( $this->consent_cookie_name() );
		$cat    = wp_json_encode( ConsentCategory::STATISTICS );

		return "(function(){\n" . $dnt_head
			. 'var ck=' . $cookie . ',cat=' . $cat . ';'
			. 'function hasC(){var m=document.cookie.match(new RegExp("(?:^|; )"+ck+"=([^;]*)"));return !!m&&decodeURIComponent(m[1])==="allow";}'
			. 'function ok(){return typeof window.wp_has_consent==="function"?!!window.wp_has_consent(cat):hasC();}'
			. 'function boot(){if(window.__tagbridgeClarityLoaded){return;}window.__tagbridgeClarityLoaded=true;' . $boot_js . 'window.clarity&&window.clarity("consent",true);}'
			. 'if(ok()){boot();}'
			. 'document.addEventListener("DOMContentLoaded",function(){if(ok()){boot();}});'
			. 'document.addEventListener("wp_listen_for_consent_change",function(e){'
			. 'if(!e.detail||typeof e.detail[cat]==="undefined"){return;}'
			. 'if(e.detail[cat]==="allow"){if(!window.__tagbridgeClarityLoaded){boot();}else if(window.clarity){window.clarity("consent",true);}}'
			. 'else if(e.detail[cat]==="deny"){if(window.clarity){window.clarity("consent",false);}}'
			. '});'
			. "\n})();";
	}

	/**
	 * Cache-safe Cookieless-until-consent wrapper using clarity("consent", bool).
	 *
	 * @param string $loader   Clarity loader snippet.
	 * @param string $extras   Optional identify/set calls.
	 * @param string $dnt_head Optional DNT guard.
	 * @return string
	 */
	private function cookieless_consent_js( $loader, $extras, $dnt_head ) {
		$cookie = wp_json_encode( $this->consent_cookie_name() );
		$cat    = wp_json_encode( ConsentCategory::STATISTICS );

		return "(function(){\n" . $dnt_head
			. 'var ck=' . $cookie . ',cat=' . $cat . ';'
			. 'function hasC(){var m=document.cookie.match(new RegExp("(?:^|; )"+ck+"=([^;]*)"));return !!m&&decodeURIComponent(m[1])==="allow";}'
			. 'function ok(){return typeof window.wp_has_consent==="function"?!!window.wp_has_consent(cat):hasC();}'
			. $loader . "\n"
			. 'window.clarity&&window.clarity("consent",hasC());' . "\n"
			. $extras . "\n"
			. 'function sync(){window.clarity&&window.clarity("consent",ok());}'
			. 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",sync);}else{sync();}'
			. 'document.addEventListener("wp_listen_for_consent_change",function(e){'
			. 'if(!e.detail||typeof e.detail[cat]==="undefined"){return;}'
			. 'if(window.clarity){window.clarity("consent",e.detail[cat]==="allow");}'
			. '});'
			. "\n})();";
	}

	/**
	 * WP Consent API cookie name for statistics.
	 *
	 * @return string
	 */
	private function consent_cookie_name() {
		$prefix = 'wp_consent';
		if ( function_exists( 'apply_filters' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			$prefix = (string) apply_filters( 'wp_consent_cookie_prefix', $prefix );
		}

		return $prefix . '_' . ConsentCategory::STATISTICS;
	}
}
