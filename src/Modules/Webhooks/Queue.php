<?php
/**
 * Background delivery of Webhooks, using the shared platform outbox.
 *
 * @package Tagbridge\Modules\Webhooks
 */

namespace Tagbridge\Modules\Webhooks;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Platform\Delivery\Store;
use Tagbridge\Platform\Delivery\Worker;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

/** Enqueues consent-approved payloads and delivers them via WP-Cron. */
final class Queue {

	const HOOK       = 'tagbridge_webhook_delivery';
	const RECURRENCE = 'tagbridge_every_minute';
	const ERROR_KEY  = 'tagbridge_webhook_queue_error';
	const EPOCH_KEY  = 'tagbridge_webhook_queue_epoch';

	/**
	 * Register worker and configuration invalidation hooks.
	 *
	 * @return void
	 */
	public static function register() {
		// Timely webhooks need a short interval; the worker is bounded and only scheduled when configured.
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'update_option_tagbridge', array( self::class, 'settings_changed' ), 10, 2 );
		if ( Settings::is_configured() && ! wp_next_scheduled( self::HOOK ) ) {
			// A one-minute worker is needed for timely webhook delivery; it is
			// registered only when configured and processes a bounded batch.
			if ( ! wp_schedule_event( time() + 60, self::RECURRENCE, self::HOOK ) ) {
				set_transient( self::ERROR_KEY, time(), DAY_IN_SECONDS );
			}
		}
	}

	/**
	 * Add a delivery schedule independent of WooCommerce.
	 *
	 * @param array $schedules WordPress schedules.
	 * @return array
	 */
	public static function schedules( array $schedules ) {
		$schedules[ self::RECURRENCE ] = array(
			'interval' => 60,
			'display'  => __( 'Tagbridge delivery (every minute)', 'tagbridge' ),
		);
		return $schedules;
	}

	/**
	 * Fingerprint effective settings without persisting endpoint credentials.
	 * Changes to the consent provider or site salt also invalidate pending work.
	 *
	 * @return string
	 */
	public static function fingerprint() {
		return hash_hmac(
			'sha256',
			(string) wp_json_encode(
				array(
					Settings::all(),
					GlobalSettings::all(),
					PrivacyGate::consent_provider(),
					(string) get_option( self::EPOCH_KEY, '' ),
				)
			),
			wp_salt( 'auth' )
		);
	}

	/**
	 * Build a payload containing only canonical scalar fields and product rows.
	 *
	 * @param Event $event Event already authorized by the EventBus.
	 * @return array
	 */
	public static function payload( Event $event ) {
		$payload               = Dispatcher::build_payload( $event );
		$props                 = \Tagbridge\Core\Events\Properties::allowlisted( $event );
		$payload['properties'] = $props;
		$payload['source']     = in_array( $payload['source'], array( 'wordpress', 'forms', 'woocommerce' ), true ) ? $payload['source'] : 'WordPress';
		return $payload;
	}

	/**
	 * Save a normalized event without making a network request.
	 *
	 * @param Event $event Event already authorized by the EventBus.
	 * @return bool
	 */
	public static function enqueue( Event $event ) {
		if ( ! Options::is_module_enabled( Module::ID, true ) || ! Settings::is_configured() || ! Settings::is_event_enabled( $event->name() ) || $event->context( 'cookieless', false ) || $event->context( 'excluded', false ) ) {
			return false;
		}
		// Direct callers must not bypass the consent gate. Lifecycle events
		// carry the customer's checkout snapshot instead of the worker's session.
		$category = ConsentCategory::FUNCTIONAL;
		if ( $event->context( 'skip_session_consent', false ) ) {
			$denied       = $event->context( 'denied_consent_categories' );
			$has_snapshot = is_array( $denied );
			$decision     = Policy::evaluate_consent( GlobalSettings::consent_mode(), $has_snapshot, $has_snapshot && ! in_array( $category, $denied, true ) );
		} else {
			$decision = PrivacyGate::decision( $category, $event->context( 'wp_user' ) );
		}
		if ( empty( $decision['allowed'] ) || ! empty( $decision['cookieless'] ) ) {
			return false;
		}
		$body = wp_json_encode( self::payload( $event ) );
		$ok   = is_string( $body ) && Store::enqueue( Module::ID, $event->id(), $event->name(), $body, self::fingerprint(), time() );
		if ( ! $ok ) {
			set_transient( self::ERROR_KEY, time(), DAY_IN_SECONDS );
		}
		return $ok;
	}

	/**
	 * Invalidate existing work when endpoint, signing, consent or routing changes.
	 *
	 * @param mixed $old_value Previous option.
	 * @param mixed $new_value Updated option.
	 * @return void
	 */
	public static function settings_changed( $old_value, $new_value ) {
		$old = is_array( $old_value ) ? $old_value : array();
		$new = is_array( $new_value ) ? $new_value : array();

		$modules = isset( $new['modules'] ) && is_array( $new['modules'] ) ? $new['modules'] : array();
		if ( ! ( $modules[ Module::ID ] ?? true ) || empty( $new[ Module::ID ]['endpoint_url'] ) ) {
			self::stop();
			return;
		}

		if ( ( $old[ Module::ID ] ?? array() ) !== ( $new[ Module::ID ] ?? array() ) || ( $old['global'] ?? array() ) !== ( $new['global'] ?? array() ) ) {
			update_option( self::EPOCH_KEY, Event::generate_id(), false );
			Store::invalidate( Module::ID, time() );
		}
	}

	/**
	 * Clear scheduled work and stored records when disabling the integration.
	 *
	 * @return void
	 */
	public static function stop() {
		update_option( self::EPOCH_KEY, Event::generate_id(), false );
		wp_clear_scheduled_hook( self::HOOK );
		Store::clear( Module::ID );
		delete_transient( self::ERROR_KEY );
		delete_transient( Dispatcher::LAST_DELIVERY_TRANSIENT );
	}

	/**
	 * Check current config without reusing a previous request's settings cache.
	 *
	 * @param array $row Claimed row.
	 * @return bool
	 */
	public static function can_send( array $row ) {
		Options::flush_cache();
		Settings::flush_cache();
		GlobalSettings::flush_cache();

		if ( ! Options::is_module_enabled( Module::ID, true ) || ! Settings::is_configured() || ! Settings::is_event_enabled( $row['event_name'] ) ) {
			return false;
		}
		if ( Policy::CONSENT_OFF !== GlobalSettings::consent_mode() && ! PrivacyGate::has_consent_provider() ) {
			return false;
		}
		return hash_equals( (string) $row['fingerprint'], self::fingerprint() );
	}

	/**
	 * Drain a bounded batch. HTTP success means accepted by the endpoint,
	 * not that downstream automation executed successfully.
	 *
	 * @return void
	 */
	public static function run() {
		Worker::drain(
			Module::ID,
			array( self::class, 'can_send' ),
			static function ( $row ) {
				return Dispatcher::deliver_payload( $row['payload'], $row['event_id'], $row['event_name'] );
			}
		);
	}
}
