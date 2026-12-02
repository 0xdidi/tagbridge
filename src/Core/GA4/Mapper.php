<?php
/**
 * Platform-agnostic GA4 Measurement Protocol mapper and cookie parser.
 *
 * @package Tagbridge\Core
 */

namespace Tagbridge\Core\GA4;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;

/**
 * Maps canonical Tagbridge events to GA4 Measurement Protocol payloads.
 */
final class Mapper {

	/**
	 * Validate a GA4 Measurement ID (G-XXXXXXXXXX).
	 *
	 * @param string $measurement_id Measurement ID.
	 * @return bool
	 */
	public static function is_valid_measurement_id( $measurement_id ) {
		return is_string( $measurement_id ) && 1 === preg_match( '/^G-[A-Z0-9]{4,20}$/i', trim( $measurement_id ) );
	}

	/**
	 * Extract the GA4 client_id (<cid1>.<cid2>) from a _ga cookie value.
	 *
	 * @param string|null $cookie_value Raw _ga cookie value (e.g. GA1.1.123456.789012).
	 * @return string|null
	 */
	public static function parse_client_id( $cookie_value ) {
		if ( ! is_string( $cookie_value ) || '' === trim( $cookie_value ) ) {
			return null;
		}

		$parts = explode( '.', trim( $cookie_value ) );
		if ( count( $parts ) < 4 ) {
			return null;
		}

		$a = $parts[ count( $parts ) - 2 ];
		$b = $parts[ count( $parts ) - 1 ];

		if ( '' === $a || '' === $b || ! ctype_digit( $a ) || ! ctype_digit( $b ) ) {
			return null;
		}

		return $a . '.' . $b;
	}

	/**
	 * Map a normalized Tagbridge Event into a GA4 Measurement Protocol event object.
	 *
	 * Returns null when the event does not map to a GA4 event.
	 *
	 * @param Event $event Normalized event.
	 * @return array{name:string,params:array<string,mixed>}|null
	 */
	public static function map_event( Event $event ) {
		$props = $event->properties();

		switch ( $event->name() ) {
			case Schema::USER_LOGGED_IN:
				return array(
					'name'   => 'login',
					'params' => array(
						'method' => isset( $props['login_source'] ) ? (string) $props['login_source'] : 'wordpress',
					),
				);

			case Schema::USER_REGISTERED:
				return array(
					'name'   => 'sign_up',
					'params' => array(
						'method' => isset( $props['registration_source'] ) ? (string) $props['registration_source'] : 'wordpress',
					),
				);

			case Schema::FORM_SUBMITTED:
				$params = array();
				if ( ! empty( $props['form_provider'] ) ) {
					$params['form_provider'] = (string) $props['form_provider'];
				}
				if ( ! empty( $props['form_id'] ) ) {
					$params['form_id'] = (string) $props['form_id'];
				}
				if ( ! empty( $props['form_name'] ) ) {
					$params['form_name'] = (string) $props['form_name'];
				}
				return array(
					'name'   => 'generate_lead',
					'params' => $params,
				);

			case Schema::PRODUCT_VIEWED:
				return array(
					'name'   => 'view_item',
					'params' => self::single_product_params( $props ),
				);

			case Schema::PRODUCT_ADDED_TO_CART:
				return array(
					'name'   => 'add_to_cart',
					'params' => self::single_product_params( $props ),
				);

			case Schema::CART_VIEWED:
				return array(
					'name'   => 'view_cart',
					'params' => array(
						'currency' => isset( $props['currency'] ) ? (string) $props['currency'] : '',
						'value'    => isset( $props['value'] ) ? (float) $props['value'] : 0.0,
					),
				);

			case Schema::CHECKOUT_STARTED:
				return array(
					'name'   => 'begin_checkout',
					'params' => self::order_params( $props, false ),
				);

			case Schema::ORDER_COMPLETED:
				return array(
					'name'   => 'purchase',
					'params' => self::order_params( $props, true ),
				);

			case Schema::ORDER_REFUNDED:
				$params = self::order_params( $props, true );
				if ( isset( $props['refund_amount'] ) ) {
					$params['value'] = (float) $props['refund_amount'];
				}
				return array(
					'name'   => 'refund',
					'params' => $params,
				);
		}

		return null;
	}

	/**
	 * Build GA4 params for single-product events (view_item, add_to_cart).
	 *
	 * @param array<string,mixed> $props Event properties.
	 * @return array<string,mixed>
	 */
	private static function single_product_params( array $props ) {
		$qty   = isset( $props['quantity'] ) ? max( 1, (int) $props['quantity'] ) : 1;
		$price = isset( $props['price'] ) ? (float) $props['price'] : 0.0;

		$item = array(
			'item_id'   => ! empty( $props['sku'] ) ? (string) $props['sku'] : (string) ( isset( $props['product_id'] ) ? $props['product_id'] : '' ),
			'item_name' => isset( $props['name'] ) ? (string) $props['name'] : '',
			'price'     => $price,
			'quantity'  => $qty,
		);

		if ( ! empty( $props['category'] ) ) {
			$item['item_category'] = (string) $props['category'];
		}

		return array(
			'currency' => isset( $props['currency'] ) ? (string) $props['currency'] : '',
			'value'    => round( $price * $qty, 2 ),
			'items'    => array( $item ),
		);
	}

	/**
	 * Build GA4 params for order events (begin_checkout, purchase, refund).
	 *
	 * @param array<string,mixed> $props          Event properties.
	 * @param bool                $include_tx_id  Whether to attach transaction_id.
	 * @return array<string,mixed>
	 */
	private static function order_params( array $props, $include_tx_id ) {
		$params = array(
			'currency' => isset( $props['currency'] ) ? (string) $props['currency'] : '',
			'value'    => isset( $props['value'] ) ? (float) $props['value'] : 0.0,
		);

		if ( $include_tx_id && isset( $props['order_id'] ) ) {
			$params['transaction_id'] = (string) $props['order_id'];
		}

		if ( isset( $props['shipping'] ) ) {
			$params['shipping'] = (float) $props['shipping'];
		}
		if ( isset( $props['tax'] ) ) {
			$params['tax'] = (float) $props['tax'];
		}
		if ( ! empty( $props['coupon'] ) ) {
			$params['coupon'] = (string) $props['coupon'];
		}

		if ( ! empty( $props['products'] ) && is_array( $props['products'] ) ) {
			$items = array();
			foreach ( $props['products'] as $product ) {
				if ( ! is_array( $product ) ) {
					continue;
				}
				$item = array(
					'item_id'   => ! empty( $product['sku'] ) ? (string) $product['sku'] : (string) ( isset( $product['product_id'] ) ? $product['product_id'] : '' ),
					'item_name' => isset( $product['name'] ) ? (string) $product['name'] : '',
					'price'     => isset( $product['price'] ) ? (float) $product['price'] : 0.0,
					'quantity'  => isset( $product['quantity'] ) ? max( 1, (int) $product['quantity'] ) : 1,
				);
				if ( ! empty( $product['category'] ) ) {
					$item['item_category'] = (string) $product['category'];
				}
				$items[] = $item;
			}
			if ( ! empty( $items ) ) {
				$params['items'] = $items;
			}
		}

		return $params;
	}
}
