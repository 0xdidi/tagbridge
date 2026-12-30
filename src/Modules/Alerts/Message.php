<?php
/**
 * Privacy-minimized operational notification mapping.
 *
 * @package Tagbridge\Modules\Alerts
 */

namespace Tagbridge\Modules\Alerts;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;

/** No customer names, contact details, form fields, URLs or product titles. */
final class Message {

	/**
	 * Build a plain text notification from allowlisted data.
	 *
	 * @param Event $event Canonical event.
	 * @return string
	 */
	public static function text( Event $event ) {
		$labels = array(
			Schema::ORDER_COMPLETED => __( 'Paid order', 'tagbridge' ),
			Schema::ORDER_CANCELLED => __( 'Order cancelled', 'tagbridge' ),
			Schema::PAYMENT_FAILED  => __( 'Payment failed', 'tagbridge' ),
			Schema::ORDER_REFUNDED  => __( 'Order refunded', 'tagbridge' ),
			Schema::USER_REGISTERED => __( 'New user registration', 'tagbridge' ),
			Schema::FORM_SUBMITTED  => __( 'New form submission', 'tagbridge' ),
		);
		if ( ! isset( $labels[ $event->name() ] ) ) {
			return '';
		}
		$text      = 'Tagbridge: ' . $labels[ $event->name() ];
		$canonical = $event->properties();
		if ( isset( $canonical['order_id'] ) && is_numeric( $canonical['order_id'] ) && (int) $canonical['order_id'] > 0 ) {
			$text    .= ' #' . (int) $canonical['order_id'];
			$amount   = Schema::ORDER_REFUNDED === $event->name() ? ( $canonical['refund_amount'] ?? null ) : ( $canonical['value'] ?? null );
			$currency = $canonical['currency'] ?? '';
			if ( is_numeric( $amount ) && is_finite( (float) $amount ) && (float) $amount >= 0 && is_string( $currency ) && 1 === preg_match( '/^[A-Z]{3}$/D', $currency ) ) {
				$text .= ' — ' . $currency . ' ' . number_format( (float) $amount, 2, '.', '' );
			}
		}
		return $text;
	}

	/**
	 * Shape a provider-specific message and suppress mentions.
	 *
	 * @param string $provider Provider.
	 * @param Event  $event Event.
	 * @return array|null
	 */
	public static function payload( $provider, Event $event ) {
		$text = self::text( $event );
		if ( '' === $text ) {
			return null;
		}
		if ( 'discord' === $provider ) {
			return array(
				'content'          => $text,
				'allowed_mentions' => array( 'parse' => array() ),
			);
		}
		return 'slack' === $provider ? array(
			'text'         => $text,
			'mrkdwn'       => false,
			'unfurl_links' => false,
			'unfurl_media' => false,
		) : null;
	}
}
