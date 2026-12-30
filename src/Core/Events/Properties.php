<?php
/**
 * Allowlisted canonical event properties.
 *
 * @package Tagbridge\Core
 */

namespace Tagbridge\Core\Events;

/** Removes unknown properties and nested customer context before persistence. */
final class Properties {

	/**
	 * Return only known canonical scalar and commerce product values.
	 *
	 * @param Event $event Canonical event.
	 * @return array
	 */
	public static function allowlisted( Event $event ) {
		$scalar_keys = array(
			'login_source',
			'registration_source',
			'form_provider',
			'form_id',
			'form_name',
			'product_id',
			'variation_id',
			'name',
			'quantity',
			'price',
			'sku',
			'category',
			'currency',
			'order_id',
			'value',
			'revenue',
			'item_count',
			'shipping',
			'tax',
			'discount',
			'coupon',
			'refund_id',
			'refund_amount',
		);
		$props       = self::scalar_fields( $event->properties(), $scalar_keys );

		$products = $event->properties()['products'] ?? array();
		if ( is_array( $products ) && ! empty( $products ) ) {
			$props['products'] = array();
			foreach ( $products as $product ) {
				if ( is_array( $product ) ) {
					$props['products'][] = self::scalar_fields( $product, array( 'product_id', 'variation_id', 'name', 'quantity', 'price', 'sku', 'category' ) );
				}
			}
		}

		return $props;
	}

	/**
	 * Filter out non-scalar and unlisted properties.
	 *
	 * @param array $data Candidate values.
	 * @param array $keys Allowed fields.
	 * @return array
	 */
	private static function scalar_fields( array $data, array $keys ) {
		return array_filter(
			array_intersect_key( $data, array_flip( $keys ) ),
			'is_scalar'
		);
	}
}
