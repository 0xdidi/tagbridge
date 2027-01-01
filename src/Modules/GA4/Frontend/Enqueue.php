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

		$opts = array(
			'src'        => 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $measurement_id ),
			'id'         => $measurement_id,
			'config'     => $config,
			'mode'       => $consent_mode,
			'respectDnt' => $respect_dnt,
			'statsCat'   => ConsentCategory::STATISTICS,
			'mktCat'     => ConsentCategory::MARKETING,
		);

		// The loader is cache-safe: consent is resolved in the visitor's browser.
		// Basic Consent Mode must not contact Google before statistics consent.
		$tpl = <<<'JS'
(function(){
var opts=%s;
if(opts.respectDnt&&(navigator.doNotTrack==='1'||window.doNotTrack==='1'||navigator.globalPrivacyControl===true)){return;}
window.dataLayer=window.dataLayer||[];
function gtag(){window.dataLayer.push(arguments);}
var started=false;
function start(){
if(started){return;}
started=true;
gtag('js',new Date());
gtag('config',opts.id,opts.config);
var s=document.createElement('script');s.async=true;s.src=opts.src;document.head.appendChild(s);
}
if(opts.mode==='off'){start();return;}
// PHP may know the user before the browser knows the consent decision.
var userId=opts.config.user_id,identified=false;
delete opts.config.user_id;
function state(ok){return ok?'granted':'denied';}
function read(category){return typeof window.tagbridgeHasConsent==='function'&&window.tagbridgeHasConsent(category)===true;}
var stats=false,marketing=false;
function values(){return {analytics_storage:state(stats),ad_storage:state(marketing),ad_user_data:state(marketing),ad_personalization:state(marketing)};}
gtag('consent','default',values());
function update(){
if(!stats&&identified){gtag('set','user_id',null);identified=false;}
gtag('consent','update',values());
if(stats&&userId!=null&&!identified){gtag('set','user_id',userId);identified=true;}
if(opts.mode!=='require'||stats){start();}
}
function sync(){
var nextStats=read(opts.statsCat),nextMarketing=read(opts.mktCat);
if(stats!==nextStats||marketing!==nextMarketing){
stats=nextStats;marketing=nextMarketing;update();
}else if(!started&&(opts.mode!=='require'||stats)){
start();
}
}
document.addEventListener(window.tagbridgeConsentEvent||'wp_listen_for_consent_change',sync);
if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',sync);}else{sync();}
})();
JS;

		wp_print_inline_script_tag( sprintf( $tpl, wp_json_encode( $opts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) ), array( 'id' => 'tagbridge-ga4-js' ) );
	}
}
