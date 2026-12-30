<?php
/**
 * Meta Conversions API transport.
 *
 * @package Tagbridge\Modules\Meta
 */

namespace Tagbridge\Modules\Meta;

/** Delivers one prepared conversion to a fixed first-party API endpoint. */
final class Transport {

	// Pin a supported version; do not silently change request semantics.
	const API_VERSION = 'v26.0';

	/**
	 * Send a queued event and validate the acknowledgement.
	 *
	 * @param string $body JSON event (not credentials).
	 * @return array
	 */
	public static function deliver( $body ) {
		$config = Settings::all();
		$event  = json_decode( $body, true );
		if ( ! Settings::server_configured() || ! is_array( $event ) || empty( $event['event_id'] ) ) {
			return array(
				'code'        => 400,
				'retry_after' => '',
				'accepted'    => false,
			);
		}
		$payload = array( 'data' => array( $event ) );
		if ( '' !== $config['test_event_code'] ) {
			$payload['test_event_code'] = $config['test_event_code'];
		}
		$response = wp_safe_remote_post(
			'https://graph.facebook.com/' . self::API_VERSION . '/' . $config['pixel_id'] . '/events',
			array(
				'timeout'             => 10,
				'redirection'         => 0,
				'blocking'            => true,
				'limit_response_size' => 16384,
				'headers'             => array(
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $config['access_token'],
				),
				'body'                => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'code'        => 0,
				'retry_after' => '',
				'accepted'    => false,
			);
		}
		$code  = (int) wp_remote_retrieve_response_code( $response );
		$reply = json_decode( wp_remote_retrieve_body( $response ), true );
		$retry = wp_remote_retrieve_header( $response, 'retry-after' );
		return array(
			'code'        => $code,
			'retry_after' => is_string( $retry ) ? $retry : '',
			'accepted'    => $code >= 200 && $code < 300 && is_array( $reply ) && 1 === ( $reply['events_received'] ?? null ) && empty( $reply['error'] ),
		);
	}
}
