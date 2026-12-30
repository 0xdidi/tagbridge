<?php
/**
 * First-party uncached Intercom session endpoint.
 *
 * @package Tagbridge\Modules\Intercom
 */

namespace Tagbridge\Modules\Intercom;

use Tagbridge\Core\Identity\Resolver;
use Tagbridge\Core\Intercom\Token;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\Options;

/** Only the active WordPress session can receive its own signed identity. */
final class Session {

	const ACTION = 'tagbridge_intercom_session';

	/**
	 * Verify the read-only bootstrap request came from the site's own frontend.
	 *
	 * @param array  $server Request headers.
	 * @param string $home Site URL.
	 * @return bool
	 */
	public static function same_origin( array $server, $home ) {
		return \Tagbridge\Platform\Http\RequestContext::same_origin_post( $server, $home, 'HTTP_X_TAGBRIDGE_SESSION' );
	}

	/**
	 * Create a boot payload for the current visitor, without exposing the secret.
	 *
	 * @return array|null
	 */
	public static function payload() {
		if ( ! Options::is_module_enabled( Module::ID ) || ! Settings::configured() ) {
			return null;
		}
		$privacy = PrivacyGate::decision( ConsentCategory::FUNCTIONAL );
		if ( empty( $privacy['allowed'] ) || ! empty( $privacy['cookieless'] ) ) {
			return null;
		}
		$config  = Settings::all();
		$result  = array(
			'app_id'   => $config['app_id'],
			'api_base' => Settings::api_base( $config['region'] ),
		);
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			if ( empty( $config['identified'] ) || ! is_string( $config['secret'] ) || '' === $config['secret'] ) {
				return null;
			}
			$identity                    = Resolver::stable_user_id( $user_id, wp_salt( 'auth' ) . '|site:' . get_current_blog_id() . '|intercom' );
			$result['user_id']           = $identity;
			$result['intercom_user_jwt'] = Token::sign( $identity, $config['secret'], time(), ! empty( $config['woo_context'] ) ? self::commerce_context( $user_id ) : array() );
			$result['session_duration']  = 900000;
		} elseif ( empty( $config['guests'] ) ) {
			return null;
		}
		return $result;
	}

	/**
	 * Read only minimal aggregate context for the active authenticated customer.
	 * No order IDs, names, totals, payment data, line items or emails.
	 *
	 * @param int $user_id Current authenticated user.
	 * @return array
	 */
	public static function commerce_context( $user_id ) {
		if ( $user_id <= 0 || get_current_user_id() !== $user_id || ! function_exists( 'wc_get_customer_order_count' ) || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$count  = max( 0, (int) wc_get_customer_order_count( $user_id ) );
		$orders = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'limit'       => 1,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);
		$status = 'none';
		if ( is_array( $orders ) && ! empty( $orders ) && is_object( $orders[0] ) && (int) $orders[0]->get_customer_id() === $user_id ) {
			$status = (string) $orders[0]->get_status();
		}
		return array(
			'tagbridge_order_count'       => $count,
			'tagbridge_last_order_status' => $status,
		);
	}

	/**
	 * Return a no-store session bootstrap to a same-origin browser request.
	 *
	 * @return void
	 */
	public static function serve() {
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Cache-Control: private, no-store, max-age=0', true );
			header( 'Vary: Cookie', false );
		}
		// This is a read-only, same-origin endpoint. No client-supplied identity is
		// used; the WordPress authentication cookie identifies the current user.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict header comparisons; no input is reflected.
		if ( ! self::same_origin( $_SERVER, home_url( '/' ) ) ) {
			wp_send_json_error( null, 403 );
		}
		wp_send_json_success( self::payload() );
	}

	/**
	 * Expire host-scoped Messenger cookies on WordPress logout.
	 * The frontend also shuts down Messenger on an observed identity transition.
	 *
	 * @return void
	 */
	public static function logout() {
		$id = Settings::all()['app_id'];
		if ( ! Settings::valid_id( $id ) || headers_sent() ) {
			return;
		}
		foreach ( array( 'intercom-id-', 'intercom-session-', 'intercom-device-id-' ) as $prefix ) {
			setcookie( $prefix . $id, '', time() - 3600, '/', '', is_ssl(), false );
			if ( defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) && '' !== COOKIE_DOMAIN ) {
				setcookie( $prefix . $id, '', time() - 3600, '/', COOKIE_DOMAIN, is_ssl(), false );
			}
		}
	}
}
