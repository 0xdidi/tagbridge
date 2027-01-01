<?php
/**
 * Platform-agnostic Meta Pixel and Conversions API event mapping.
 *
 * @package Tagbridge\Core
 */

namespace Tagbridge\Core\Meta;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;

/**
 * Shares conversion names and commerce fields between browser and server.
 * Does not collect identity, authorize delivery, or perform HTTP requests.
 */
final class Mapper {

	/**
	 * Map an eligible normalized event into shared conversion data.
	 *
	 * Product identifiers default to the WooCommerce variation ID when present,
	 * otherwise the product ID. This strategy must match the merchant's catalog.
	 *
	 * @param Event  $event Normalized event.
	 * @param string $catalog_ids Catalog identifier strategy.
	 * @return array{event_name:string,event_id:string,event_time:int,custom_data:array<string,mixed>}|null
	 */
	public static function map_event( Event $event, $catalog_ids = 'variation' ) {
		if ( ! in_array( $catalog_ids, array( 'variation', 'product', 'sku' ), true ) ) {
			return null;
		}
		$props = $event->properties();
		$data  = array();

		switch ( $event->name() ) {
			case Schema::PRODUCT_VIEWED:
			case Schema::PRODUCT_ADDED_TO_CART:
				$name    = Schema::PRODUCT_VIEWED === $event->name() ? 'ViewContent' : 'AddToCart';
				$content = self::content( $props, $catalog_ids );
				if ( null === $content ) {
					return null;
				}
				$data = self::commerce_data( array( $content ), $props, true );
				break;

			case Schema::CHECKOUT_STARTED:
			case Schema::ORDER_COMPLETED:
				$name     = Schema::ORDER_COMPLETED === $event->name() ? 'Purchase' : 'InitiateCheckout';
				$contents = array();
				foreach ( (array) ( $props['products'] ?? array() ) as $product ) {
					if ( is_array( $product ) ) {
						$content = self::content( $product, $catalog_ids );
						if ( null !== $content ) {
							$contents[] = $content;
						}
					}
				}
				$data = self::commerce_data( $contents, $props );
				if ( isset( $props['order_id'] ) && (int) $props['order_id'] > 0 ) {
					$data['order_id'] = (string) $props['order_id'];
				}
				if ( 'Purchase' === $name && ! isset( $data['order_id'], $data['value'], $data['currency'] ) ) {
					return null;
				}
				break;

			case Schema::FORM_SUBMITTED:
				$name = 'Lead';
				break;

			case Schema::USER_REGISTERED:
				$name = 'CompleteRegistration';
				break;

			default:
				// No misleading conversion event for refunds, cancellations, or login.
				return null;
		}

		return array(
			'event_name'  => $name,
			'event_id'    => $event->id(),
			'event_time'  => $event->timestamp(),
			'custom_data' => $data,
		);
	}

	/**
	 * Build a catalog content record from a normalized product.
	 *
	 * @param array<string,mixed> $product Product properties.
	 * @param string              $catalog_ids Catalog identifier strategy.
	 * @return array<string,mixed>|null
	 */
	private static function content( array $product, $catalog_ids ) {
		if ( 'sku' === $catalog_ids ) {
			$id = $product['sku'] ?? '';
			if ( ! is_string( $id ) || '' === trim( $id ) || strlen( $id ) > 100 || preg_match( '/[\x00-\x1f\x7f]/', $id ) ) {
				return null;
			}
			$id = trim( $id );
		} else {
			$id = 'variation' === $catalog_ids ? (int) ( $product['variation_id'] ?? 0 ) : 0;
			if ( $id <= 0 ) {
				$id = (int) ( $product['product_id'] ?? 0 );
			}
			if ( $id <= 0 ) {
				return null;
			}
		}

		$content = array(
			'id'       => (string) $id,
			'quantity' => max( 1, (int) ( $product['quantity'] ?? 1 ) ),
		);
		$price   = self::amount( $product['price'] ?? null );
		if ( null !== $price ) {
			$content['item_price'] = $price;
		}

		return $content;
	}

	/**
	 * Build commerce data fields without including customer information.
	 *
	 * @param array<int,array<string,mixed>> $contents Catalog records.
	 * @param array<string,mixed>            $props    Canonical properties.
	 * @param bool                           $derive_value Whether to derive value from a single product.
	 * @return array<string,mixed>
	 */
	private static function commerce_data( array $contents, array $props, $derive_value = false ) {
		$data     = array();
		$currency = strtoupper( (string) ( $props['currency'] ?? '' ) );
		$value    = self::amount( $props['value'] ?? null );
		if ( $derive_value && ! isset( $props['value'] ) && 1 === count( $contents ) && isset( $contents[0]['item_price'] ) ) {
			$value = self::amount( $contents[0]['item_price'] * $contents[0]['quantity'] );
		}

		if ( ! empty( $contents ) ) {
			$data['content_type'] = 'product';
			$data['content_ids']  = array_values( array_unique( array_column( $contents, 'id' ) ) );
			$data['contents']     = $contents;
			$data['num_items']    = array_sum( array_column( $contents, 'quantity' ) );
		}
		if ( null !== $value && 1 === preg_match( '/^[A-Z]{3}$/D', $currency ) ) {
			$data['currency'] = $currency;
			$data['value']    = $value;
		}

		return $data;
	}

	/**
	 * Accept only finite, non-negative monetary amounts.
	 *
	 * @param mixed $value Candidate amount.
	 * @return float|null
	 */
	private static function amount( $value ) {
		if ( ! is_numeric( $value ) ) {
			return null;
		}
		$amount = (float) $value;
		return is_finite( $amount ) && $amount >= 0 ? $amount : null;
	}
}
