<?php
/**
 * Front-end injection of Google Analytics 4 (gtag.js) with Consent Mode v2.
 *
 * @package Tagbridge\Modules\GA4
 */

namespace Tagbridge\Modules\GA4\Frontend;

use Tagbridge\Core\Identity\Resolver;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Modules\GA4\Settings;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;

/**
 * Outputs gtag.js and cache-safe Google Consent Mode v2 state on the front end.
 */
final class Enqueue {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_head', array( $this, 'print_snippet' ), 2 );
		add_action( 'init', array( $this, 'register_cookie_info' ) );
	}

	/**
	 * Register the _ga cookie with the WP Consent API when active.
	 *
	 * @return void
	 */
	public function register_cookie_info() {
		if ( ! function_exists( 'wp_add_cookie_info' ) || ! Settings::is_configured() ) {
			return;
		}

		wp_add_cookie_info(
			'_ga',
			'Google Analytics 4',
			ConsentCategory::STATISTICS,
			__( '2 years', 'tagbridge' ),
			__( 'Distinguishes unique visitors and sessions for Google Analytics 4.', 'tagbridge' ),
			__( 'Anonymous client ID', 'tagbridge' )
		);
	}

	/**
	 * Print the gtag.js bootstrap and Google Consent Mode v2 listener.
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

		$measurement_id = Settings::measurement_id();
		$client         = Settings::client();
		$respect_dnt    = GlobalSettings::respect_dnt();
		$consent_mode   = GlobalSettings::consent_mode();

		$config = array(
			'send_page_view' => ! empty( $client['pageviews'] ),
		);

		if ( ! empty( $client['user_id'] ) && is_user_logged_in() && ( Policy::CONSENT_OFF === $consent_mode || PrivacyGate::has_consent( ConsentCategory::STATISTICS ) ) ) {
			$user = wp_get_current_user();
			if ( is_object( $user ) && ! empty( $user->ID ) ) {
				$config['user_id'] = Resolver::stable_user_id( (int) $user->ID, wp_salt( 'auth' ) );
			}
		}

		/**
		 * Filter the GA4 gtag('config', ...) options before output.
		 *
		 * @param array<string,mixed> $config GA4 config parameters.
		 */
		$config = (array) apply_filters( 'tagbridge_ga4_gtag_config', $config );

		$src      = 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $measurement_id );
		$js       = "window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}\n";
		$dnt_head = $respect_dnt ? "if(navigator.doNotTrack==='1'||window.doNotTrack==='1'){return;}\n" : '';

		if ( Policy::CONSENT_OFF !== $consent_mode ) {
			$js .= $this->consent_mode_v2_js();
		}

		$js .= 'var s=document.createElement("script");s.async=true;s.src=' . wp_json_encode( $src ) . ';document.head.appendChild(s);' . "\n";
		$js .= "gtag('js',new Date());\n";
		$js .= 'gtag("config",' . wp_json_encode( $measurement_id ) . ',' . wp_json_encode( $config ) . ');';

		$wrapped = "(function(){\n" . $dnt_head . $js . "\n})();";
		wp_print_inline_script_tag( $wrapped, array( 'id' => 'tagbridge-ga4-js' ) );
	}

	/**
	 * Build cache-safe Google Consent Mode v2 bootstrap synchronized with WP Consent API.
	 *
	 * @return string
	 */
	private function consent_mode_v2_js() {
		$prefix = 'wp_consent';
		if ( function_exists( 'apply_filters' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			$prefix = (string) apply_filters( 'wp_consent_cookie_prefix', $prefix );
		}

		$opts = array(
			'statsCookie' => $prefix . '_' . ConsentCategory::STATISTICS,
			'mktCookie'   => $prefix . '_' . ConsentCategory::MARKETING,
			'statsCat'    => ConsentCategory::STATISTICS,
			'mktCat'      => ConsentCategory::MARKETING,
		);

		$tpl = <<<'JS'
var cOpts=%s;
function readC(n){var m=document.cookie.match(new RegExp('(?:^|; )'+n+'=([^;]*)'));return !!m&&decodeURIComponent(m[1])==='allow';}
function st(ok){return ok?'granted':'denied';}
var sOk=readC(cOpts.statsCookie),mOk=readC(cOpts.mktCookie);
gtag('consent','default',{analytics_storage:st(sOk),ad_storage:st(mOk),ad_user_data:st(mOk),ad_personalization:st(mOk)});
function syncC(){
var s=typeof window.wp_has_consent==='function'?!!window.wp_has_consent(cOpts.statsCat):readC(cOpts.statsCookie);
var m=typeof window.wp_has_consent==='function'?!!window.wp_has_consent(cOpts.mktCat):readC(cOpts.mktCookie);
gtag('consent','update',{analytics_storage:st(s),ad_storage:st(m),ad_user_data:st(m),ad_personalization:st(m)});
}
document.addEventListener('wp_listen_for_consent_change',function(e){
var d=e&&e.detail||{};
var u={};
if(d[cOpts.statsCat]==='allow'||d[cOpts.statsCat]==='deny'){u.analytics_storage=st(d[cOpts.statsCat]==='allow');}
if(d[cOpts.mktCat]==='allow'||d[cOpts.mktCat]==='deny'){var m=st(d[cOpts.mktCat]==='allow');u.ad_storage=m;u.ad_user_data=m;u.ad_personalization=m;}
if(Object.keys(u).length){gtag('consent','update',u);}
});
if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',syncC);}else{syncC();}

JS;

		return sprintf( $tpl, wp_json_encode( $opts ) );
	}
}
