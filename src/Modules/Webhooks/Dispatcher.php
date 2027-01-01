<?php
/**
 * Webhook payload builder, HMAC-SHA256 signer, and HTTP dispatcher.
 *
 * @package Tagbridge\Modules\Webhooks
 */

namespace Tagbridge\Modules\Webhooks;

use Tagbridge\Core\Events\Event;

/**
 * Sends normalized, optionally signed JSON event payloads to the configured endpoint.
 */
final class Dispatcher {

	/**
	 * Transient key storing the latest delivery outcome for admin feedback.
	 *
	 * @var string
	 */
	const LAST_DELIVERY_TRANSIENT = 'tagbridge_webhooks_last_delivery';

	/**
	 * Build the normalized JSON-serializable webhook payload for an Event.
	 *
	 * @param Event $event Normalized event.
	 * @return array<string,mixed>
	 */
	public static function build_payload( Event $event ) {
		return array(
			'event_id'   => $event->id(),
			'event'      => $event->name(),
			'timestamp'  => gmdate( 'c', $event->timestamp() ),
			'site_url'   => function_exists( 'home_url' ) ? home_url() : '',
			'source'     => (string) $event->context( 'source', 'wordpress' ),
			'properties' => $event->properties(),
		);
	}

	/**
	 * Compute the HMAC-SHA256 signature header value for a JSON body.
	 *
	 * @param string $json_body Encoded JSON payload.
	 * @param string $secret    Shared signing secret.
	 * @return string
	 */
	public static function sign( $json_body, $secret ) {
		return 'sha256=' . hash_hmac( 'sha256', (string) $json_body, (string) $secret );
	}

	/**
	 * Deliver an event to the configured webhook endpoint.
	 *
	 * @param Event $event    Normalized event.
	 * @param bool  $blocking Whether to send immediately (test deliveries), or enqueue.
	 * @return array{ok:bool,code:int,message:string}
	 */
	public static function send( Event $event, $blocking = false ) {
		$url = Settings::endpoint_url();
		if ( '' === $url ) {
			return array(
				'ok'      => false,
				'code'    => 0,
				'message' => __( 'No webhook endpoint URL is configured.', 'tagbridge' ),
			);
		}

		if ( ! $blocking && ! Settings::is_event_enabled( $event->name() ) ) {
			return array(
				'ok'      => false,
				'code'    => 0,
				'message' => __( 'Event is disabled.', 'tagbridge' ),
			);
		}

		if ( ! $blocking ) {
			$queued = Queue::enqueue( $event );
			return array(
				'ok'      => $queued,
				'code'    => 0,
				'message' => $queued ? __( 'Queued for background delivery.', 'tagbridge' ) : __( 'Could not queue the webhook.', 'tagbridge' ),
			);
		}

		$body = wp_json_encode( self::build_payload( $event ) );
		if ( ! is_string( $body ) ) {
			return array(
				'ok'      => false,
				'code'    => 0,
				'message' => __( 'Failed to encode webhook payload.', 'tagbridge' ),
			);
		}

		$result = self::deliver_payload( $body, $event->id(), $event->name() );
		self::record_delivery( $event->name(), $result );
		return $result;
	}

	/**
	 * Send a prepared payload and wait for its actual HTTP result.
	 *
	 * @param string $body       JSON body.
	 * @param string $event_id   Stable event identifier.
	 * @param string $event_name Canonical event name.
	 * @return array{ok:bool,code:int,message:string,retry_after:string}
	 */
	public static function deliver_payload( $body, $event_id, $event_name ) {
		$version = defined( 'TAGBRIDGE_VERSION' ) ? TAGBRIDGE_VERSION : '2.0.0';
		$headers = array(
			'Content-Type'      => 'application/json',
			'User-Agent'        => 'Tagbridge/' . $version,
			'X-Tagbridge-Event' => $event_name,
			'X-Tagbridge-Id'    => $event_id,
		);

		$secret = Settings::secret();
		if ( '' !== $secret ) {
			$headers['X-Tagbridge-Signature'] = self::sign( $body, $secret );
		}

		$args     = array(
			'timeout'             => 10,
			'blocking'            => true,
			'redirection'         => 0,
			'limit_response_size' => 4096,
			'headers'             => $headers,
			'body'                => $body,
		);
		$url      = Settings::endpoint_url();
		$response = Settings::allow_private_endpoint() ? wp_remote_post( $url, $args ) : wp_safe_remote_post( $url, $args );

		if ( is_wp_error( $response ) ) {
			// Do not record raw error messages: they may include a secret URL.
			return array(
				'ok'          => false,
				'code'        => 0,
				'message'     => __( 'Webhook connection failed. Check the endpoint and server network access.', 'tagbridge' ),
				'retry_after' => '',
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$ok   = $code >= 200 && $code < 300;
		$msg  = $ok
			/* translators: %d: HTTP status code. */
			? sprintf( __( 'Accepted (HTTP %d).', 'tagbridge' ), $code )
			/* translators: %d: HTTP status code. */
			: sprintf( __( 'Endpoint returned HTTP %d.', 'tagbridge' ), $code );

		$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );
		return array(
			'ok'          => $ok,
			'code'        => $code,
			'message'     => $msg,
			'retry_after' => is_string( $retry_after ) ? $retry_after : '',
		);
	}

	/**
	 * Read the latest recorded delivery status, or null if none.
	 *
	 * @return array{ok:bool,code:int,message:string,event:string,timestamp:int}|null
	 */
	public static function last_delivery() {
		if ( ! function_exists( 'get_transient' ) ) {
			return null;
		}
		$stored = get_transient( self::LAST_DELIVERY_TRANSIENT );
		return is_array( $stored ) ? $stored : null;
	}

	/**
	 * Persist the latest delivery outcome for admin diagnostics.
	 *
	 * @param string                                 $event_name Event name.
	 * @param array{ok:bool,code:int,message:string} $result     Delivery outcome.
	 * @return void
	 */
	private static function record_delivery( $event_name, array $result ) {
		if ( ! function_exists( 'set_transient' ) ) {
			return;
		}
		set_transient(
			self::LAST_DELIVERY_TRANSIENT,
			array(
				'ok'        => ! empty( $result['ok'] ),
				'code'      => (int) $result['code'],
				'message'   => (string) $result['message'],
				'event'     => (string) $event_name,
				'timestamp' => time(),
			),
			DAY_IN_SECONDS
		);
	}
}
