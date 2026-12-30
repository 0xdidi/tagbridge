<?php
/**
 * Meta Pixel browser pageview component.
 *
 * @package Tagbridge\Modules\Meta
 */

namespace Tagbridge\Modules\Meta;

use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;

/** Loads Meta only when the live browser consent API allows marketing. */
final class Pixel {

	/**
	 * Enqueue a cache-safe pageview bootstrap.
	 *
	 * @return void
	 */
	public static function print_snippet() {
		$config = Settings::all();
		if ( ! Settings::configured() || ( empty( $config['pageviews'] ) && ! ProductView::eligible_page() ) || '' !== $config['test_event_code'] || ! Consent::available() || is_admin() || is_feed() || is_embed() || is_user_logged_in() || PrivacyGate::is_user_excluded() || PrivacyGate::is_dnt_blocked() || post_password_required() ) {
			return;
		}
		foreach ( array( 'is_cart', 'is_checkout', 'is_account_page' ) as $condition ) {
			if ( function_exists( $condition ) && $condition() ) {
				return;
			}
		}
		$product_id = ProductView::eligible_page() ? get_queried_object_id() : 0;
		$opts       = wp_json_encode(
			array(
				'pixel'      => $config['pixel_id'],
				'respectDnt' => GlobalSettings::respect_dnt(),
				'pageview'   => ! empty( $config['pageviews'] ),
				'product'    => $product_id,
				'proof'      => $product_id ? ProductView::proof( $product_id ) : '',
				'endpoint'   => $product_id ? wp_make_link_relative( admin_url( 'admin-ajax.php' ) ) : '',
			)
		);
		$js         = <<<'JS'
(function(config){
var own=false, viewed=false, consent=false, denied=false, paired=false;
function allowed(){
  if(denied)return false;
  if(config.respectDnt&&(navigator.doNotTrack==='1'||window.doNotTrack==='1'||navigator.globalPrivacyControl===true))return false;
  try{return typeof window.tagbridgeHasConsent==='function'?window.tagbridgeHasConsent('marketing'):typeof window.wp_has_consent==='function'&&window.wp_has_consent('marketing')===true;}catch(e){return false;}
}
function sync(){
  var next=allowed();
  if(!next){
    if(own&&consent&&window.fbq)window.fbq('consent','revoke');
    consent=false;return;
  }
  if(!own){
    if(window.fbq||window._fbq)return; // Avoid initializing a second pixel.
    var f=window.fbq=function(){f.callMethod?f.callMethod.apply(f,arguments):f.queue.push(arguments);};
    window._fbq=f;f.push=f;f.loaded=true;f.version='2.0';f.queue=[];
    own=true;f('consent','grant');f('set','autoConfig',false,config.pixel);f('init',config.pixel);
    var s=document.createElement('script');s.async=true;s.src='https://connect.facebook.net/en_US/fbevents.js';document.head.appendChild(s);
  }else if(!consent){window.fbq('consent','grant');}
  consent=true;
  if(!viewed&&config.pageview!==false){viewed=true;window.fbq('trackSingle',config.pixel,'PageView');}
  if(config.product&&config.endpoint&&config.proof&&!paired){
    paired=true;
    fetch(config.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Tagbridge-Product-View':'1'},body:'action=tagbridge_meta_product_view&product='+encodeURIComponent(config.product)+'&proof='+encodeURIComponent(config.proof)})
      .then(function(r){return r.ok?r.json():null;})
      .then(function(r){if(allowed()&&consent&&r&&r.success&&r.data&&r.data.pixel===config.pixel&&r.data.id)window.fbq('trackSingle',config.pixel,'ViewContent',r.data.data,{eventID:r.data.id});})
      .catch(function(){});
  }
}
document.addEventListener(window.tagbridgeConsentEvent||'wp_listen_for_consent_change',function(e){
  if(e&&e.detail&&e.detail.marketing==='deny'&&!(typeof window.tagbridgeHasConsent==='function'&&window.tagbridgeHasConsent('marketing'))){
    denied=true;if(own&&window.fbq)window.fbq('consent','revoke');consent=false;return;
  }
  if(e&&e.detail&&e.detail.marketing==='allow')denied=false;
  sync();
});
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',sync);else sync();
window.addEventListener('pageshow',sync);
})(%s);
JS;
		wp_print_inline_script_tag( sprintf( $js, $opts ), array( 'id' => 'tagbridge-meta-pixel' ) );
	}
}
