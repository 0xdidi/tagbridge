<?php
/**
 * Plausible manual browser analytics.
 *
 * @package Tagbridge\Modules\Plausible
 */

namespace Tagbridge\Modules\Plausible;

use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;

/** Browser-only analytics. No queued server events or persistent visitor IDs. */
final class Frontend {

	/**
	 * Print a consent-aware, non-identifying browser bootstrap.
	 *
	 * @return void
	 */
	public static function print_snippet() {
		$config = Settings::all();
		$mode   = GlobalSettings::consent_mode();
		if ( ! Settings::valid( $config ) || is_admin() || is_feed() || is_embed() || is_user_logged_in() || post_password_required() || PrivacyGate::is_user_excluded() || PrivacyGate::is_dnt_blocked() ) {
			return;
		}
		if ( Policy::CONSENT_OFF !== $mode && ! PrivacyGate::has_consent_provider() ) {
			return;
		}
		foreach ( array( 'is_cart', 'is_checkout', 'is_account_page' ) as $condition ) {
			if ( function_exists( $condition ) && $condition() ) {
				return;
			}
		}
		$options = array(
			'script'         => $config['script_url'],
			'endpoint'       => $config['proxy_endpoint'],
			'pageview'       => ! empty( $config['pageviews'] ),
			'product'        => ! empty( $config['product_goal'] ) && function_exists( 'is_product' ) && is_product(),
			'requireConsent' => Policy::CONSENT_OFF !== $mode,
			'respectDnt'     => GlobalSettings::respect_dnt(),
		);
		$js      = <<<'JS'
(function(config){
var initialized=false, sent=false, denied=false;
function allowed(){
  if(denied||(config.respectDnt&&(navigator.doNotTrack==='1'||window.doNotTrack==='1'||navigator.globalPrivacyControl===true)))return false;
  if(!config.requireConsent)return true;
  try{return typeof window.tagbridgeHasConsent==='function'?window.tagbridgeHasConsent('statistics'):typeof window.wp_has_consent==='function'&&window.wp_has_consent('statistics')===true;}catch(e){return false;}
}
function safeUrl(){return window.location.origin+window.location.pathname;}
function sync(){
  if(!allowed()||sent||(!config.pageview&&!config.product))return;
  if(!initialized){
    if(window.plausible)return; // Existing installation owns this namespace.
    var p=window.plausible=function(){(p.q=p.q||[]).push(arguments);};
    p.init=function(i){p.o=i||{};};
    var settings={autoCapturePageviews:false,outboundLinks:false,fileDownloads:false,formSubmissions:false,hashBasedRouting:false,transformRequest:function(payload){if(!allowed())return null;payload.u=safeUrl();delete payload.r;return payload;}};
    if(config.endpoint)settings.endpoint=config.endpoint;
    p.init(settings);
    var s=document.createElement('script');s.async=true;s.src=config.script;document.head.appendChild(s);initialized=true;
  }
  sent=true;
  if(config.pageview)window.plausible('pageview',{url:safeUrl()});
  if(config.product)window.plausible('Product Viewed',{url:safeUrl()});
}
document.addEventListener(window.tagbridgeConsentEvent||'wp_listen_for_consent_change',function(e){
  if(e&&e.detail&&e.detail.statistics==='deny'&&!(typeof window.tagbridgeHasConsent==='function'&&window.tagbridgeHasConsent('statistics'))){denied=true;return;}
  if(e&&e.detail&&e.detail.statistics==='allow')denied=false;
  sync();
});
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',sync);else sync();
})(%s);
JS;
		wp_print_inline_script_tag( sprintf( $js, wp_json_encode( $options ) ), array( 'id' => 'tagbridge-plausible' ) );
	}
}
