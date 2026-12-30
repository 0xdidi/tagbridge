<?php
/**
 * Intercom Messenger bootstrap.
 *
 * @package Tagbridge\Modules\Intercom
 */

namespace Tagbridge\Modules\Intercom;

use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Settings\GlobalSettings;

/** No identity token or customer information is embedded in page HTML. */
final class Frontend {

	/**
	 * Load the local bootstrap on eligible frontend routes.
	 *
	 * @return void
	 */
	public static function print_snippet() {
		$config = Settings::all();
		if ( ! Settings::configured() || is_admin() || is_feed() || is_embed() || post_password_required() ) {
			return;
		}
		foreach ( array( 'is_checkout', 'is_cart' ) as $condition ) {
			if ( function_exists( $condition ) && $condition() ) {
				return;
			}
		}
		if ( empty( $config['account_pages'] ) && function_exists( 'is_account_page' ) && is_account_page() ) {
			return;
		}
		$opts = array(
			'appId'    => $config['app_id'],
			'endpoint' => wp_make_link_relative( admin_url( 'admin-ajax.php' ) ),
			'consent'  => Policy::CONSENT_OFF !== GlobalSettings::consent_mode(),
			'dnt'      => GlobalSettings::respect_dnt(),
		);
		$js   = <<<'JS'
(function(config){
if(window.Intercom)return; // Do not take ownership of another installation.
var owned=false, ready=false, loading=false, suspended=false, busy=false, rerun=false, generation=0, current=null, pending=null, denied=false;
var key='tagbridge_intercom_identity_'+config.appId;
function allowed(){
  if(suspended||document.visibilityState==='hidden'||denied||(config.dnt&&(navigator.doNotTrack==='1'||window.doNotTrack==='1'||navigator.globalPrivacyControl===true)))return false;
  if(!config.consent)return true;
  try{return typeof window.tagbridgeHasConsent==='function'?window.tagbridgeHasConsent('functional'):typeof window.wp_has_consent==='function'&&window.wp_has_consent('functional')===true;}catch(e){return false;}
}
function getPrevious(){try{return window.localStorage.getItem(key);}catch(e){return null;}}
function remember(value){try{if(value===null)window.localStorage.removeItem(key);else window.localStorage.setItem(key,value);}catch(e){}}
function shutdown(){
  generation++;busy=false;pending=null;rerun=false;
  if(owned&&ready&&current!==null)window.Intercom('shutdown');
  current=null;
  remember(null);
}
function apply(payload){
  if(!allowed()||!payload||payload.app_id!==config.appId){shutdown();return;}
  if(payload.user_id&&!payload.intercom_user_jwt){shutdown();return;}
  if(!ready){pending=payload;return;}
  var principal=payload.user_id||'guest';
  if(current===principal){window.Intercom('update',payload);return;}
  if(current!==null||getPrevious()!==principal)window.Intercom('shutdown');
  window.Intercom('boot',payload);
  current=principal;remember(principal);
}
function load(payload){
  if(ready){apply(payload);return;}
  pending=payload;
  if(loading)return;
  if(window.Intercom&&!owned)return;
  var i=window.Intercom=function(){i.c(arguments);};i.q=[];i.c=function(args){i.q.push(args);};owned=true;loading=true;
  var s=document.createElement('script');s.async=true;s.src='https://widget.intercom.io/widget/'+config.appId;
  s.onload=function(){loading=false;ready=true;if(!pending)return;var payload=pending;pending=null;apply(payload);};
  s.onerror=function(){loading=false;ready=false;pending=null;if(window.Intercom===i){delete window.Intercom;owned=false;}};
  document.head.appendChild(s);
}
function sync(){
  if(suspended||document.visibilityState==='hidden')return;
  if(!allowed()){shutdown();return;}
  if(busy){rerun=true;return;}
  busy=true;var version=generation;
  fetch(config.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Tagbridge-Session':'1'},body:'action=tagbridge_intercom_session'})
    .then(function(r){if(!r.ok)throw new Error('Messenger session unavailable');return r.json();})
    .then(function(r){if(version!==generation||!allowed())return;if(r.success&&r.data)load(r.data);else shutdown();})
    .catch(function(){if(version===generation)shutdown();})
    .finally(function(){if(version!==generation)return;busy=false;if(rerun){rerun=false;sync();}});
}
document.addEventListener(window.tagbridgeConsentEvent||'wp_listen_for_consent_change',function(e){
  if(e&&e.detail&&e.detail.functional==='deny'&&!(typeof window.tagbridgeHasConsent==='function'&&window.tagbridgeHasConsent('functional'))){denied=true;shutdown();return;}
  if(e&&e.detail&&e.detail.functional==='allow')denied=false;
  sync();
});
// Invalidate both the session fetch and any payload waiting for the SDK.
function suspend(){suspended=true;shutdown();}
function resume(){
  if(document.visibilityState==='hidden')return;
  suspended=false;
  sync();
}
document.addEventListener('visibilitychange',function(){
  if(document.visibilityState==='hidden')suspend();else resume();
});
window.addEventListener('pagehide',suspend);
window.addEventListener('pageshow',function(e){
  if(e.persisted&&!suspended)suspend();
  resume();
});
window.setInterval(sync,60000);
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',sync);else sync();
})(%s);
JS;
		wp_print_inline_script_tag( sprintf( $js, wp_json_encode( $opts ) ), array( 'id' => 'tagbridge-intercom' ) );
	}
}
