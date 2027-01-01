<?php
/**
 * Google Analytics 4 Measurement Protocol dispatcher.
 *
 * @package Tagbridge\Modules\GA4
 */

namespace Tagbridge\Modules\GA4\Events;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\GA4\Mapper;
use Tagbridge\Core\Identity\Resolver;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Modules\GA4\Settings;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;

/**
 * Sends normalized events to GA4 Measurement Protocol.
 */
final class Dispatcher {

	/**
	 * Transient storing the latest GA4 Measurement Protocol test outcome.
	 *
	 * @var string
	 */
	const LAST_TEST_TRANSIENT = 'tagbridge_ga4_last_test';

	/**
	 * Production Measurement Protocol endpoint.
	 *
	 * @var string
	 */
	const ENDPOINT = 'https://www.google-analytics.com/mp/collect';

	/**
	 * Debug validation Measurement Protocol endpoint.
	 *
	 * @var string
	 */
	const DEBUG_ENDPOINT = 'https://www.google-analytics.com/debug/mp/collect';

	/**
	 * Read the visitor's GA4 client_id from the _ga cookie when permitted.
	 *
	 * @return string|null
	 */
	public static function cookie_client_id() {
		if ( Policy::CONSENT_OFF !== GlobalSettings::consent_mode() && ! PrivacyGate::has_consent( ConsentCategory::STATISTICS ) ) {
			return null;
		}

		if ( empty( $_COOKIE['_ga'] ) || ! is_string( $_COOKIE['_ga'] ) ) {
			return null;
		}

		$raw = sanitize_text_field( wp_unslash( $_COOKIE['_ga'] ) );
		return Mapper::parse_client_id( $raw );
	}

	/**
	 * Prepare a measurement payload, retaining the occurrence time on retries.
	 * No integration credential is included.
	 *
	 * @param Event       $event Normalized event.
	 * @param string      $client_id GA client ID.
	 * @param string|null $user_id Optional hashed user ID.
	 * @return array|null
	 */
	public static function payload( Event $event, $client_id, $user_id = null ) {
		$mapped = Mapper::map_event( $event );
		if ( null === $mapped || ! is_string( $client_id ) || ! preg_match( '/^[0-9]+\.[0-9]+$/D', $client_id ) ) {
			return null;
		}
		$mapped['params']['engagement_time_msec'] = $mapped['params']['engagement_time_msec'] ?? 1;
		$payload                                  = array(
			'client_id'        => $client_id,
			'timestamp_micros' => $event->timestamp() * 1000000,
			'events'           => array( $mapped ),
		);
		if ( is_string( $user_id ) && '' !== $user_id ) {
			$payload['user_id'] = $user_id;
		}
		return $payload;
	}

	/**
	 * Deliver a queued payload. A 2xx means HTTP receipt, not validation.
	 * GA4 does not provide general event idempotency. Do not resend after
	 * ambiguous transport failures; only an explicit rate limit is retried.
	 *
	 * @param string $body Serialized event.
	 * @return array
	 */
	public static function deliver( $body ) {
		$url      = add_query_arg(
			array(
				'measurement_id' => Settings::measurement_id(),
				'api_secret'     => rawurlencode( Settings::api_secret() ),
			),
			self::ENDPOINT
		);
		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout'             => 10,
				'blocking'            => true,
				'redirection'         => 0,
				'limit_response_size' => 4096,
				'headers'             => array( 'Content-Type' => 'application/json' ),
				'body'                => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'code'        => 0,
				'retry_after' => '',
				'retryable'   => false,
			);
		}
		$code  = (int) wp_remote_retrieve_response_code( $response );
		$retry = wp_remote_retrieve_header( $response, 'retry-after' );
		return array(
			'code'        => $code,
			'retry_after' => is_string( $retry ) ? $retry : '',
			'retryable'   => 429 === $code,
		);
	}

	/**
	 * Deliver an Event via GA4 Measurement Protocol.
	 *
	 * @param Event       $event     Normalized event.
	 * @param string      $client_id GA4 client_id.
	 * @param string|null $user_id   Optional hashed user_id.
	 * @param bool        $debug     Whether to hit /debug/mp/collect (blocking validation).
	 * @return array{ok:bool,message:string}
	 */
	public static function send( Event $event, $client_id, $user_id = null, $debug = false ) {
		if ( ! Settings::is_mp_configured() ) {
			return array(
				'ok'      => false,
				'message' => __( 'Configure both a Measurement ID and an API secret first.', 'tagbridge' ),
			);
		}

		if ( ! $debug && ! Settings::is_server_event_enabled( $event->name() ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Event is disabled.', 'tagbridge' ),
			);
		}

		$mapped = $debug
			? array(
				'name'   => 'tagbridge_test_event',
				'params' => array( 'engagement_time_msec' => 1 ),
			)
			: Mapper::map_event( $event );

		if ( null === $mapped || '' === (string) $client_id ) {
			return array(
				'ok'      => false,
				'message' => __( 'Event could not be mapped or client_id is missing.', 'tagbridge' ),
			);
		}

		if ( ! isset( $mapped['params']['engagement_time_msec'] ) ) {
			$mapped['params']['engagement_time_msec'] = 1;
		}

		$payload = array(
			'client_id' => (string) $client_id,
			'events'    => array( $mapped ),
		);

		if ( is_string( $user_id ) && '' !== $user_id ) {
			$payload['user_id'] = $user_id;
		}

		$url = add_query_arg(
			array(
				'measurement_id' => Settings::measurement_id(),
				'api_secret'     => rawurlencode( Settings::api_secret() ),
			),
			$debug ? self::DEBUG_ENDPOINT : self::ENDPOINT
		);

		$response = wp_remote_post(
			$url,
			array(
				'timeout'  => $debug ? 10 : 3,
				'blocking' => (bool) $debug,
				'headers'  => array(
					'Content-Type' => 'application/json',
				),
				'body'     => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			$result = array(
				'ok'      => false,
				'message' => $response->get_error_message(),
			);
			if ( $debug ) {
				self::record_test( $result );
			}
			return $result;
		}

		if ( ! $debug ) {
			return array(
				'ok'      => true,
				'message' => '',
			);
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$body     = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$messages = ( is_array( $body ) && ! empty( $body['validationMessages'] ) && is_array( $body['validationMessages'] ) )
			? $body['validationMessages']
			: array();

		if ( $code >= 200 && $code < 300 && is_array( $body ) && isset( $body['validationMessages'] ) && is_array( $body['validationMessages'] ) && empty( $messages ) ) {
			$result = array(
				'ok'      => true,
				'message' => __( 'Event structure passed validation. This does not verify your API secret or confirm delivery.', 'tagbridge' ),
			);
		} else {
			$desc   = ! empty( $messages[0]['description'] ) ? (string) $messages[0]['description'] : 'HTTP ' . $code;
			$result = array(
				'ok'      => false,
				'message' => sprintf(
					/* translators: %s: validation error description or HTTP status. */
					__( 'GA4 validation failed: %s', 'tagbridge' ),
					$desc
				),
			);
		}

		self::record_test( $result );

		return $result;
	}

	/**
	 * Build a hashed GA4 user_id for a WordPress user id when enabled.
	 *
	 * @param int $wp_user_id WordPress user id.
	 * @return string|null
	 */
	public static function hashed_user_id( $wp_user_id ) {
		$client = Settings::client();
		if ( empty( $client['user_id'] ) || (int) $wp_user_id <= 0 ) {
			return null;
		}
		return Resolver::stable_user_id( (int) $wp_user_id, wp_salt( 'auth' ) );
	}

	/**
	 * Last recorded debug test result, or null.
	 *
	 * @return array{ok:bool,message:string,timestamp:int}|null
	 */
	public static function last_test() {
		if ( ! function_exists( 'get_transient' ) ) {
			return null;
		}
		$stored = get_transient( self::LAST_TEST_TRANSIENT );
		return is_array( $stored ) ? $stored : null;
	}

	/**
	 * Persist the latest debug test result.
	 *
	 * @param array{ok:bool,message:string} $result Test outcome.
	 * @return void
	 */
	private static function record_test( array $result ) {
		if ( ! function_exists( 'set_transient' ) ) {
			return;
		}
		set_transient(
			self::LAST_TEST_TRANSIENT,
			array(
				'ok'        => ! empty( $result['ok'] ),
				'message'   => (string) $result['message'],
				'timestamp' => time(),
			),
			DAY_IN_SECONDS
		);
	}
}
