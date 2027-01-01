<?php
/**
 * Server-side event dispatcher.
 *
 * @package Tagbridge\Modules\PostHog
 */

namespace Tagbridge\Modules\PostHog\Events;

use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Properties;
use Tagbridge\Modules\PostHog\Module;
use Tagbridge\Core\Events\ServerClient;
use Tagbridge\Core\Identity\Resolver;
use Tagbridge\Modules\PostHog\Identity;
use Tagbridge\Modules\PostHog\Settings;
use Tagbridge\Platform\Http\RequestContext;

/**
 * Bridges WordPress events to the platform-agnostic ServerClient.
 */
final class Dispatcher {

	/**
	 * The Core client, created lazily.
	 *
	 * @var ServerClient|null
	 */
	private $client = null;

	/**
	 * Whether we already tried (and possibly failed) to create the client.
	 *
	 * @var bool
	 */
	private $attempted = false;

	/**
	 * Get a ready ServerClient, or null if not configured / init failed.
	 *
	 * @return ServerClient|null
	 */
	private function client() {
		if ( $this->attempted ) {
			return $this->client && $this->client->is_ready() ? $this->client : null;
		}
		$this->attempted = true;

		if ( ! Settings::is_configured() ) {
			return null;
		}

		$client = new ServerClient();
		if ( ! $client->init( Settings::project_api_key(), Settings::host() ) ) {
			return null;
		}

		$this->client = $client;

		add_action( 'shutdown', array( $this, 'flush' ), 100 );

		return $this->client;
	}

	/**
	 * Capture a server-side event if its setting is enabled.
	 *
	 * @param string              $event_key   Settings/event key (Schema key).
	 * @param string              $distinct_id Resolved distinct id.
	 * @param array<string,mixed> $properties  Event properties.
	 * @param bool                $use_request_context Whether the originating browser is present.
	 * @return bool
	 */
	public function capture( $event_key, $distinct_id, array $properties = array(), $use_request_context = true ) {
		if ( '' === (string) $distinct_id || ! Settings::is_server_event_enabled( $event_key ) ) {
			return false;
		}

		$events = Schema::all_events();
		if ( ! isset( $events[ $event_key ] ) ) {
			return false;
		}

		$client = $this->client();
		if ( null === $client ) {
			return false;
		}

		$properties = $this->prepare_properties( (string) $distinct_id, $properties, $use_request_context );

		if ( ! $client->capture( $distinct_id, $events[ $event_key ], $properties ) ) {
			$this->log( 'capture ' . $event_key . ' failed: ' . $client->last_error() );
			return false;
		}
		// WooCommerce lifecycle receipts must not record an in-memory SDK
		// enqueue as successful delivery. Flush immediately for these events.
		if ( ! $use_request_context && ! $client->flush() ) {
			$this->log( 'lifecycle flush failed: ' . $client->last_error() );
			return false;
		}
		return true;
	}

	/**
	 * Build a queue payload from the original event and resolved identity.
	 * PostHog deduplication uses the stable UUID, timestamp, name and distinct ID.
	 *
	 * @param Event  $event Canonical event.
	 * @param string $distinct_id Visitor ID.
	 * @param bool   $use_request_context Whether this request belongs to the visitor.
	 * @return array|null
	 */
	public function payload( Event $event, $distinct_id, $use_request_context = true ) {
		if ( ! is_string( $distinct_id ) || '' === $distinct_id || strlen( $distinct_id ) > 255 || ! isset( Schema::all_events()[ $event->name() ] ) ) {
			return null;
		}
		$properties               = Properties::allowlisted( $event );
		$properties['$insert_id'] = $event->id();
		return array(
			'uuid'        => Event::stable_id( 'tagbridge-posthog', $event->id() ),
			'event'       => $event->name(),
			'distinct_id' => $distinct_id,
			'timestamp'   => gmdate( 'c', $event->timestamp() ),
			'properties'  => $this->prepare_properties( $distinct_id, $properties, $use_request_context ),
		);
	}

	/**
	 * Persist the original event for background delivery.
	 *
	 * @param Event  $event Canonical event.
	 * @param string $distinct_id Resolved identity.
	 * @param bool   $use_request_context Whether the originating browser is present.
	 * @return bool
	 */
	public function enqueue( Event $event, $distinct_id, $use_request_context = true ) {
		$payload = $this->payload( $event, $distinct_id, $use_request_context );
		return null !== $payload && Module::destination()->enqueue( $event, $payload );
	}

	/**
	 * Send queued JSON through the documented PostHog capture endpoint.
	 * Keep the existing administrator-configured self-hosted/private-host support.
	 *
	 * @param string $body JSON payload without project credential.
	 * @return array
	 */
	public static function deliver( $body ) {
		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) || empty( $payload['event'] ) || empty( $payload['distinct_id'] ) ) {
			return array(
				'code'        => 400,
				'retry_after' => '',
			);
		}
		$payload['api_key'] = Settings::project_api_key();
		$response           = wp_remote_post(
			Settings::host() . '/i/v0/e/',
			array(
				'timeout'             => 10,
				'blocking'            => true,
				'redirection'         => 0,
				'limit_response_size' => 4096,
				'headers'             => array( 'Content-Type' => 'application/json' ),
				'body'                => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'code'        => 0,
				'retry_after' => '',
			);
		}
		$code  = (int) wp_remote_retrieve_response_code( $response );
		$retry = wp_remote_retrieve_header( $response, 'retry-after' );
		$reply = json_decode( wp_remote_retrieve_body( $response ), true );
		return array(
			'code'        => $code,
			'retry_after' => is_string( $retry ) ? $retry : '',
			'accepted'    => ! ( is_array( $reply ) && isset( $reply['status'] ) && in_array( $reply['status'], array( 0, '0', false ), true ) ),
		);
	}

	/**
	 * Enrich event properties with request context and person-profile mode.
	 *
	 * @param string              $distinct_id Resolved distinct id.
	 * @param array<string,mixed> $properties  Base event properties.
	 * @param bool                $use_request_context Whether the originating browser is present.
	 * @return array<string,mixed>
	 */
	public function prepare_properties( $distinct_id, array $properties, $use_request_context = true ) {
		if ( $use_request_context ) {
			$properties = $this->with_request_context( $properties );
		}
		return $this->with_person_profile_mode( (string) $distinct_id, $properties );
	}

	/**
	 * Honor person_profiles: identified_only on server-side events.
	 *
	 * @param string              $distinct_id Resolved distinct id.
	 * @param array<string,mixed> $properties  Event properties.
	 * @return array<string,mixed>
	 */
	private function with_person_profile_mode( $distinct_id, array $properties ) {
		if ( isset( $properties['$process_person_profile'] ) ) {
			return $properties;
		}

		$client = Settings::client();
		$mode   = isset( $client['person_profiles'] ) ? (string) $client['person_profiles'] : 'identified_only';

		if ( 'identified_only' === $mode && ! Resolver::is_user_id( $distinct_id ) ) {
			$properties['$process_person_profile'] = false;
		}

		return $properties;
	}

	/**
	 * Attach proxy-safe visitor IP, raw user agent, and browser session id.
	 *
	 * @param array<string,mixed> $properties Event properties.
	 * @return array<string,mixed>
	 */
	private function with_request_context( array $properties ) {
		if ( ! isset( $properties['$raw_user_agent'] ) ) {
			$ua = RequestContext::user_agent();
			if ( '' !== $ua ) {
				$properties['$raw_user_agent'] = $ua;
			}
		}

		if ( ! isset( $properties['$ip'] ) ) {
			$ip = RequestContext::client_ip();
			if ( '' !== $ip ) {
				$properties['$ip'] = $ip;
			}
		}

		if ( ! isset( $properties['$session_id'] ) ) {
			$session_id = Identity::cookie_session_id();
			if ( null !== $session_id && '' !== $session_id ) {
				$properties['$session_id'] = $session_id;
			}
		}

		return $properties;
	}

	/**
	 * Identify a person server-side (respects the identity setting).
	 *
	 * @param string              $distinct_id Distinct id.
	 * @param array<string,mixed> $properties  Person properties.
	 * @return void
	 */
	public function identify( $distinct_id, array $properties = array() ) {
		$identity = Settings::identity();
		if ( empty( $identity['identify_logged_in'] ) ) {
			return;
		}

		$client = $this->client();
		if ( null === $client ) {
			return;
		}

		if ( ! $client->identify( $distinct_id, $properties ) ) {
			$this->log( 'identify failed: ' . $client->last_error() );
		}
	}

	/**
	 * Merge a previous (anonymous) id into a person (respects identity setting).
	 *
	 * @param string $distinct_id Canonical id.
	 * @param string $alias       Previous id to merge.
	 * @return void
	 */
	public function alias( $distinct_id, $alias ) {
		// Never merge an unvalidated/identified id into a person: the alias
		// usually comes from the visitor-controlled posthog-js cookie.
		if ( ! Resolver::is_valid_anonymous_id( $alias ) || $alias === $distinct_id ) {
			return;
		}
		$identity = Settings::identity();
		if ( empty( $identity['identify_logged_in'] ) ) {
			return;
		}

		$client = $this->client();
		if ( null === $client ) {
			return;
		}

		if ( ! $client->alias( $distinct_id, $alias ) ) {
			$this->log( 'alias failed: ' . $client->last_error() );
		}
	}

	/**
	 * Flush queued events. Hooked to shutdown.
	 *
	 * @return void
	 */
	public function flush() {
		if ( $this->client && $this->client->is_ready() && ! $this->client->flush() ) {
			$this->log( 'shutdown flush failed: ' . $this->client->last_error() );
		}
	}

	/**
	 * Log a message only when debugging is on. Never surfaced to visitors.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	private function log( $message ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'tagbridge: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
