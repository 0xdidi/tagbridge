<?php
/**
 * One-shot Plausible purchase goal from a live, verified WooCommerce receipt.
 *
 * @package Tagbridge\Modules\Plausible
 */

namespace Tagbridge\Modules\Plausible;

use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Http\RequestContext;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

/** Never send delayed orders from payment webhooks, cron, or a foreign session. */
final class Revenue {

	const ACTION   = 'tagbridge_plausible_purchase';
	const CHECKOUT = '_tagbridge_plausible_checkout';
	const ATTEMPT  = '_tagbridge_plausible_purchase_attempt';

	/**
	 * Require an explicitly enabled cloud revenue goal and domain.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$config = Settings::all();
		return Options::is_module_enabled( Module::ID ) && Settings::revenue_configured( $config );
	}

	/**
	 * Check current visitor privacy and consent.
	 *
	 * @return bool
	 */
	private static function allowed() {
		$decision = PrivacyGate::decision( ConsentCategory::STATISTICS );
		return ! empty( $decision['allowed'] ) && empty( $decision['cookieless'] ) && ! is_user_logged_in();
	}

	/**
	 * Bind this checkout to the same visitor and current integration settings.
	 * No raw IP, user agent, or persistent visitor ID is stored on the order.
	 *
	 * @return string
	 */
	private static function fingerprint() {
		$ip    = RequestContext::client_ip();
		$agent = RequestContext::user_agent();
		if ( '' === $agent || false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return '';
		}
		return hash_hmac( 'sha256', (string) wp_json_encode( array( Settings::all(), GlobalSettings::all(), $ip, $agent ) ), wp_salt( 'auth' ) );
	}

	/**
	 * Record a consented browser checkout marker, independently of other modules.
	 *
	 * @param int    $id Order ID.
	 * @param array  $data Checkout data.
	 * @param object $order Order.
	 * @return void
	 */
	public static function classic_checkout( $id, $data, $order ) {
		unset( $id, $data );
		self::checkout( $order );
	}

	/**
	 * Store the one-shot attribution marker at classic/Store API checkout.
	 *
	 * @param object $order WooCommerce order.
	 * @return void
	 */
	public static function checkout( $order ) {
		if ( ! self::enabled() || ! self::allowed() || ! is_object( $order ) || (int) $order->get_customer_id() > 0 || $order->get_meta( self::CHECKOUT ) ) {
			return;
		}
		$fingerprint = self::fingerprint();
		if ( '' !== $fingerprint ) {
			$order->update_meta_data( self::CHECKOUT, $fingerprint );
			$order->save_meta_data();
		}
	}

	/**
	 * Require original consented guest browser, a fresh paid order, and no prior attempt.
	 *
	 * @param object $order WooCommerce order.
	 * @return bool
	 */
	private static function eligible( $order ) {
		if ( ! is_object( $order ) || ! $order->is_paid() || (int) $order->get_customer_id() > 0 || $order->get_meta( self::ATTEMPT ) || $order->get_meta( '_tagbridge_excluded' ) ) {
			return false;
		}
		$date   = $order->get_date_created();
		$now    = time();
		$marker = self::fingerprint();
		return is_object( $date ) && $date->getTimestamp() <= $now && $date->getTimestamp() >= $now - 1800 && '' !== $marker && hash_equals( $marker, (string) $order->get_meta( self::CHECKOUT ) );
	}

	/**
	 * Bind proof to this order, its secret receipt key and the current browser.
	 *
	 * @param object $order WooCommerce order.
	 * @param int    $expires Expiry time.
	 * @return string
	 */
	private static function proof( $order, $expires ) {
		return hash_hmac( 'sha256', $order->get_id() . '|' . $order->get_order_key() . '|' . $expires . '|' . self::fingerprint(), wp_salt( 'auth' ) );
	}

	/**
	 * Add a first-party-only bootstrap after WooCommerce renders a verified receipt.
	 * Never load an analytics SDK or expose order totals in the receipt markup.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return void
	 */
	public static function receipt( $order_id ) {
		if ( ! self::enabled() || ! self::allowed() || ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce's receipt key is independently verified below.
		$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		if ( ! self::eligible( $order ) || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			return;
		}
		$expires = time() + 300;
		$config  = array(
			'endpoint' => wp_make_link_relative( admin_url( 'admin-ajax.php' ) ),
			'order'    => (int) $order_id,
			'expires'  => $expires,
			'proof'    => self::proof( $order, $expires ),
			'consent'  => Policy::CONSENT_OFF !== GlobalSettings::consent_mode(),
			'dnt'      => GlobalSettings::respect_dnt(),
		);
		$js      = <<<'JS'
(function(c){
var sent=false, denied=false;
function sync(){
 if(sent||denied||(c.dnt&&(navigator.doNotTrack==='1'||window.doNotTrack==='1'||navigator.globalPrivacyControl===true)))return;
 if(c.consent&&!(typeof window.tagbridgeHasConsent==='function'?window.tagbridgeHasConsent('statistics'):typeof window.wp_has_consent==='function'&&window.wp_has_consent('statistics')===true))return;
 sent=true;
 fetch(c.endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Tagbridge-Purchase':'1'},body:'action=tagbridge_plausible_purchase&order='+encodeURIComponent(c.order)+'&expires='+encodeURIComponent(c.expires)+'&proof='+encodeURIComponent(c.proof)}).catch(function(){});
}
document.addEventListener(window.tagbridgeConsentEvent||'wp_listen_for_consent_change',function(e){
 if(e&&e.detail&&e.detail.statistics==='deny'&&!(typeof window.tagbridgeHasConsent==='function'&&window.tagbridgeHasConsent('statistics'))){denied=true;return;}
 if(e&&e.detail&&e.detail.statistics==='allow')denied=false;
 sync();
});
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',sync);else sync();
})(%s);
JS;
		wp_print_inline_script_tag( sprintf( $js, wp_json_encode( $config ) ), array( 'id' => 'tagbridge-plausible-purchase' ) );
	}

	/**
	 * Create the minimal Plausible Events API payload.
	 *
	 * @param string $domain Plausible site domain.
	 * @param string $url Safe public site URL.
	 * @param mixed  $amount Order total.
	 * @param string $currency Order currency.
	 * @return array|null
	 */
	public static function payload( $domain, $url, $amount, $currency ) {
		if ( ! Settings::valid_domain( $domain ) || ! is_numeric( $amount ) || ! is_finite( (float) $amount ) || (float) $amount < 0 || ! preg_match( '/^[A-Z]{3}$/D', $currency ) ) {
			return null;
		}
		return array(
			'name'    => 'Purchase',
			'domain'  => $domain,
			'url'     => $url,
			'revenue' => array(
				'amount'   => (string) $amount,
				'currency' => $currency,
			),
		);
	}

	/**
	 * Claim an order attempt once and send using the live visitor's request context.
	 * A failed/ambiguous request is not retried: Plausible has no purchase idempotency key.
	 *
	 * @param int    $id Order ID.
	 * @param int    $expires Proof expiry.
	 * @param string $proof Receipt proof.
	 * @return bool
	 */
	public static function send( $id, $expires, $proof ) {
		if ( ! self::enabled() || ! self::allowed() || ! function_exists( 'wc_get_order' ) || $id <= 0 || $expires < time() || $expires > time() + 300 ) {
			return false;
		}
		$order = wc_get_order( $id );
		if ( ! self::eligible( $order ) || ! hash_equals( self::proof( $order, $expires ), $proof ) ) {
			return false;
		}
		$config = Settings::all();
		$parts  = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		$url     = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '/' );
		$payload = self::payload( $config['site_domain'], $url, $order->get_total(), $order->get_currency() );
		if ( null === $payload ) {
			return false;
		}
		// Atomic unique option lock, paired with an HPOS-compatible order marker.
		// A crashed worker can leave a lock; failing closed is preferable to
		// recording the same order twice. All locks are removed on uninstall.
		$lock = 'tagbridge_plausible_purchase_lock_' . $id;
		if ( ! add_option( $lock, '1', '', false ) ) {
			return false;
		}
		try {
			$order->read_meta_data( true );
			if ( ! self::eligible( $order ) ) {
				return false;
			}
			$order->update_meta_data( self::ATTEMPT, (string) time() );
			$order->save_meta_data();
			$response = wp_safe_remote_post(
				'https://plausible.io/api/event',
				array(
					'headers'             => array(
						'Content-Type'    => 'application/json',
						'User-Agent'      => RequestContext::user_agent(),
						'X-Forwarded-For' => RequestContext::client_ip(),
					),
					'body'                => wp_json_encode( $payload ),
					'timeout'             => 10,
					'blocking'            => true,
					'redirection'         => 0,
					'limit_response_size' => 4096,
				)
			);
			return ! is_wp_error( $response ) && 202 === (int) wp_remote_retrieve_response_code( $response );
		} finally {
			delete_option( $lock );
		}
	}

	/**
	 * Same-origin receipt request; no order information is returned.
	 *
	 * @return void
	 */
	public static function serve() {
		nocache_headers();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict header checks.
		if ( ! RequestContext::same_origin_post( $_SERVER, home_url( '/' ), 'HTTP_X_TAGBRIDGE_PURCHASE' ) ) {
			wp_send_json_error( null, 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Receipt proof and original guest context verified by send().
		$id = isset( $_POST['order'] ) && is_string( $_POST['order'] ) ? absint( wp_unslash( $_POST['order'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$expires = isset( $_POST['expires'] ) && is_string( $_POST['expires'] ) ? absint( wp_unslash( $_POST['expires'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$proof = isset( $_POST['proof'] ) && is_string( $_POST['proof'] ) ? sanitize_text_field( wp_unslash( $_POST['proof'] ) ) : '';
		wp_send_json_success( self::send( $id, $expires, $proof ) );
	}
}
