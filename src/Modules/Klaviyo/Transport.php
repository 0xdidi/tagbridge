<?php
/**
 * Klaviyo API transport.
 *
 * @package Tagbridge\Modules\Klaviyo
 */

namespace Tagbridge\Modules\Klaviyo;

/** Sends a single event using the scoped private key, never subscribing a profile. */
final class Transport {

	const REVISION = '2026-10-15';

	/**
	 * Submit one event to the fixed Klaviyo endpoint.
	 *
	 * @param string $body Destination-ready JSON.
	 * @return array
	 */
	public static function deliver( $body ) {
		if ( ! Settings::configured() ) {
			return array(
				'code'        => 400,
				'retry_after' => '',
				'accepted'    => false,
			);
		}
		$response = wp_safe_remote_post(
			'https://a.klaviyo.com/api/events',
			array(
				'headers'             => array(
					'Authorization' => 'Klaviyo-API-Key ' . Settings::all()['private_key'],
					'revision'      => self::REVISION,
					'Content-Type'  => 'application/vnd.api+json',
					'Accept'        => 'application/vnd.api+json',
				),
				'body'                => $body,
				'blocking'            => true,
				'timeout'             => 10,
				'redirection'         => 0,
				'limit_response_size' => 4096,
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
		$retry = wp_remote_retrieve_header( $response, 'retry-after' );
		return array(
			'code'        => $code,
			'retry_after' => is_string( $retry ) ? $retry : '',
			'accepted'    => 202 === $code,
		);
	}
}
