<?php
/**
 * Capture a destination-ready Meta conversion.
 *
 * @package Tagbridge\Modules\Meta
 */

namespace Tagbridge\Modules\Meta;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Meta\Mapper;
use Tagbridge\Platform\Http\RequestContext;

/** Builds consent-approved website events without raw customer contact data. */
final class Conversion {

	/**
	 * An approved checkout is bound to the effective integration configuration.
	 */
	const ORDER_MARKER = '_tagbridge_meta_checkout';

	/**
	 * Map a conversion and add the originating website context.
	 *
	 * @param Event $event Normalized event.
	 * @return array|null
	 */
	public static function build( Event $event ) {
		if ( ! Consent::allowed( $event ) || ( Schema::USER_REGISTERED === $event->name() && ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) ) {
			return null;
		}
		$data = Mapper::map_event( $event, Settings::all()['catalog_ids'] );
		if ( null === $data ) {
			return null;
		}
		$config = Settings::all();
		$order  = $event->context( 'order' );
		$late   = $event->context( 'skip_session_consent', false );

		if ( $late ) {
			// Never borrow the IP, agent or cookies of an admin or payment callback.
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) || ! hash_equals( Queue::fingerprint(), (string) $order->get_meta( self::ORDER_MARKER ) ) ) {
				return null;
			}
			$agent = (string) $order->get_customer_user_agent();
			$ip    = (string) $order->get_customer_ip_address();
		} else {
			$agent = RequestContext::user_agent();
			$ip    = RequestContext::client_ip();
		}

		if ( '' === $agent ) {
			return null;
		}
		$user_data = array( 'client_user_agent' => substr( $agent, 0, 1024 ) );
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			$user_data['client_ip_address'] = $ip;
		}

		if ( ! $late ) {
			// Only these documented Meta identifiers; never serialize the cookie jar.
			foreach ( array( 'fbp', 'fbc' ) as $key ) {
				$value = self::browser_id( $key );
				if ( '' !== $value ) {
					$user_data[ $key ] = $value;
				}
			}
		}

		if ( ! empty( $config['advanced_match'] ) ) {
			$user  = $event->context( 'wp_user' );
			$email = is_object( $order ) && method_exists( $order, 'get_billing_email' ) ? (string) $order->get_billing_email() : ( is_object( $user ) && isset( $user->user_email ) ? (string) $user->user_email : '' );
			$email = strtolower( trim( $email ) );
			if ( false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
				$user_data['em'] = array( hash( 'sha256', $email ) );
			}
		}
		// An agent alone is insufficient for meaningful matching.
		if ( 1 === count( $user_data ) ) {
			return null;
		}

		$url = self::source_url( $event );
		if ( '' === $url ) {
			return null;
		}
		if ( empty( $data['custom_data'] ) ) {
			unset( $data['custom_data'] );
		}
		$data['event_source_url'] = $url;
		$data['action_source']    = 'website';
		$data['user_data']        = $user_data;
		return $data;
	}

	/**
	 * Read the selected Meta browser identifier after consent.
	 *
	 * @param string $key fbp or fbc.
	 * @return string
	 */
	private static function browser_id( $key ) {
		$name = '_' . $key;
		// Consent is checked before reading these optional identifiers.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Recommended
		$value = isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? wp_unslash( $_COOKIE[ $name ] ) : '';
		return is_string( $value ) && strlen( $value ) <= 255 && 1 === preg_match( '/^fb\.[0-9]+\.[0-9]+\.[A-Za-z0-9_-]+$/D', $value ) ? $value : '';
	}

	/**
	 * Get a same-origin source URL stripped of query strings and fragments.
	 *
	 * @param Event $event Event.
	 * @return string
	 */
	private static function source_url( Event $event ) {
		if ( in_array( $event->name(), array( Schema::CHECKOUT_STARTED, Schema::ORDER_COMPLETED ), true ) && function_exists( 'wc_get_checkout_url' ) ) {
			$url = wc_get_checkout_url();
		} elseif ( in_array( $event->name(), array( Schema::PRODUCT_VIEWED, Schema::PRODUCT_ADDED_TO_CART ), true ) ) {
			$url = get_permalink( (int) ( $event->properties()['product_id'] ?? 0 ) );
		} else {
			$url = wp_get_referer();
		}
		$home   = wp_parse_url( home_url( '/' ) );
		$source = is_string( $url ) ? wp_parse_url( $url ) : false;
		if ( ! is_array( $source ) || ! is_array( $home ) || empty( $source['host'] ) || empty( $home['host'] ) || strtolower( $source['host'] ) !== strtolower( $home['host'] ) || ( $source['port'] ?? null ) !== ( $home['port'] ?? null ) || ( $source['scheme'] ?? '' ) !== ( $home['scheme'] ?? '' ) || ! in_array( $source['scheme'], array( 'http', 'https' ), true ) || isset( $source['user'] ) || isset( $source['pass'] ) ) {
			return '';
		}
		return $source['scheme'] . '://' . $source['host'] . ( isset( $source['port'] ) ? ':' . $source['port'] : '' ) . ( $source['path'] ?? '/' );
	}
}
