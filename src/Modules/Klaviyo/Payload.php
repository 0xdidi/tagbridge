<?php
/**
 * Klaviyo event mapping.
 *
 * @package Tagbridge\Modules\Klaviyo
 */

namespace Tagbridge\Modules\Klaviyo;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;

/** Converts consent-approved lifecycle events into JSON:API event requests. */
final class Payload {

	/**
	 * Build ordered product and lifecycle requests with stable IDs.
	 *
	 * @param Event  $event Event.
	 * @param string $email Consent-approved profile email.
	 * @param bool   $ordered_product Whether to send individual line events.
	 * @return array
	 */
	public static function map( Event $event, $email, $ordered_product ) {
		$email = strtolower( trim( $email ) );
		if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) || strlen( $email ) > 254 ) {
			return array();
		}
		$metrics = array(
			Schema::CHECKOUT_STARTED => 'Started Checkout',
			Schema::ORDER_COMPLETED  => 'Placed Order',
			Schema::USER_REGISTERED  => 'Account Registered',
		);
		if ( ! isset( $metrics[ $event->name() ] ) ) {
			return array();
		}
		$props    = $event->properties();
		$commerce = Schema::USER_REGISTERED !== $event->name();
		$currency = $props['currency'] ?? '';
		$currency = is_string( $currency ) && 1 === preg_match( '/^[A-Z]{3}$/D', $currency ) ? $currency : '';
		$value    = self::amount( $props['value'] ?? null );
		$details  = array();
		$products = array();
		if ( $commerce ) {
			$order_id = (int) ( $props['order_id'] ?? 0 );
			if ( $order_id <= 0 ) {
				return array();
			}
			$details['OrderId']   = (string) $order_id;
			$details['ItemCount'] = max( 0, (int) ( $props['item_count'] ?? 0 ) );
			if ( '' !== $currency ) {
				$details['Currency'] = $currency;
			}
			foreach ( (array) ( $props['products'] ?? array() ) as $row ) {
				if ( ! is_array( $row ) || (int) ( $row['product_id'] ?? 0 ) <= 0 ) {
					continue;
				}
				$product = array(
					'ProductID' => (string) (int) $row['product_id'],
					'Quantity'  => max( 1, (int) ( $row['quantity'] ?? 1 ) ),
				);
				if ( (int) ( $row['variation_id'] ?? 0 ) > 0 ) {
					$product['VariationID'] = (string) (int) $row['variation_id'];
				}
				if ( is_string( $row['sku'] ?? null ) && '' !== trim( $row['sku'] ) && strlen( $row['sku'] ) <= 100 && ! preg_match( '/[\\x00-\\x1f\\x7f]/', $row['sku'] ) ) {
					$product['SKU'] = $row['sku'];
				}
				$price = self::amount( $row['price'] ?? null );
				if ( null !== $price ) {
					$product['ItemPrice'] = $price;
				}
				$products[] = $product;
			}
			$details['Items'] = $products;
		}
		$events = array( $event->id() => self::request( $event, $email, $metrics[ $event->name() ], $event->id(), $details, $commerce ? $value : null, $currency ) );

		if ( Schema::ORDER_COMPLETED === $event->name() && $ordered_product ) {
			foreach ( $products as $index => $product ) {
				$id         = Event::stable_id( $event->id(), 'klaviyo:ordered-product:' . $index );
				$line       = array( 'OrderId' => $details['OrderId'] ) + $product;
				$line_value = isset( $product['ItemPrice'] ) ? self::amount( $product['ItemPrice'] * $product['Quantity'] ) : null;
				if ( '' !== $currency ) {
					$line['Currency'] = $currency;
				}
				$events[ $id ] = self::request( $event, $email, 'Ordered Product', $id, $line, $line_value, $currency );
			}
		}
		return $events;
	}

	/**
	 * Build a JSON:API Create Event request. No subscription operation is used.
	 *
	 * @param Event      $event Event.
	 * @param string     $email Profile identifier.
	 * @param string     $metric Metric name.
	 * @param string     $id Stable event ID.
	 * @param array      $details Event properties.
	 * @param float|null $value Numeric value.
	 * @param string     $currency Currency.
	 * @return array
	 */
	private static function request( Event $event, $email, $metric, $id, array $details, $value, $currency ) {
		$attributes = array(
			'properties' => (object) $details,
			'time'       => gmdate( 'c', $event->timestamp() ),
			'unique_id'  => $id,
			'metric'     => array(
				'data' => array(
					'type'       => 'metric',
					'attributes' => array( 'name' => $metric ),
				),
			),
			'profile'    => array(
				'data' => array(
					'type'       => 'profile',
					'attributes' => array( 'email' => $email ),
				),
			),
		);
		if ( null !== $value && '' !== $currency ) {
			$attributes['value']          = $value;
			$attributes['value_currency'] = $currency;
		}
		return array(
			'data' => array(
				'type'       => 'event',
				'attributes' => $attributes,
			),
		);
	}

	/**
	 * Validate a monetary amount.
	 *
	 * @param mixed $value Candidate.
	 * @return float|null
	 */
	private static function amount( $value ) {
		if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) || (float) $value < 0 ) {
			return null;
		}
		return (float) $value;
	}
}
