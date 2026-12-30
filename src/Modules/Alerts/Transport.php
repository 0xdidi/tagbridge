<?php
/**
 * Slack and Discord webhook transport.
 *
 * @package Tagbridge\Modules\Alerts
 */

namespace Tagbridge\Modules\Alerts;

/** Fixed provider URL patterns, no redirects, no response logging. */
final class Transport {

	/**
	 * Deliver a queued plain JSON message.
	 *
	 * @param string $provider Destination.
	 * @param string $body JSON payload.
	 * @return array
	 */
	public static function deliver( $provider, $body ) {
		$url = Settings::all()[ $provider ]['url'] ?? '';
		if ( ! Settings::valid_url( $provider, $url ) ) {
			return array(
				'code'        => 400,
				'retry_after' => '',
				'accepted'    => false,
			);
		}
		// Wait for Discord's message object, not its fire-and-forget response.
		if ( 'discord' === $provider ) {
			$url .= '?wait=true';
		}
		$response = wp_safe_remote_post(
			$url,
			array(
				'headers'             => array( 'Content-Type' => 'application/json' ),
				'body'                => $body,
				'blocking'            => true,
				'timeout'             => 10,
				'redirection'         => 0,
				'limit_response_size' => 16384,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'code'        => 0,
				'retry_after' => '',
				'accepted'    => false,
			);
		}
		$code     = (int) wp_remote_retrieve_response_code( $response );
		$reply    = wp_remote_retrieve_body( $response );
		$retry    = wp_remote_retrieve_header( $response, 'retry-after' );
		$decoded  = 'discord' === $provider ? json_decode( $reply, true ) : null;
		$accepted = 200 === $code && ( 'slack' === $provider ? 'ok' === trim( $reply ) : ( is_array( $decoded ) && ! empty( $decoded['id'] ) ) );
		return array(
			'code'        => $code,
			'retry_after' => is_string( $retry ) ? $retry : '',
			'accepted'    => $accepted,
		);
	}
}
