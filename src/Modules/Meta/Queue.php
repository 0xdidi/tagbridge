<?php
/**
 * Durable Meta delivery.
 *
 * @package Tagbridge\Modules\Meta
 */

namespace Tagbridge\Modules\Meta;

use Tagbridge\Core\Events\Event;
use Tagbridge\Platform\Delivery\Store;
use Tagbridge\Platform\Delivery\Worker;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

/** Queues approved events and revalidates settings before each delivery. */
final class Queue {

	const HOOK  = 'tagbridge_meta_delivery';
	const EPOCH = 'tagbridge_meta_queue_epoch';
	const ERROR = 'tagbridge_meta_queue_error';

	/**
	 * Schedule delivery only when credentials and a consent provider exist.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'update_option_tagbridge', array( self::class, 'settings_changed' ), 10, 2 );
		if ( Settings::server_configured() && Consent::available() && ! wp_next_scheduled( self::HOOK ) ) {
			if ( ! wp_schedule_event( time() + 60, 'tagbridge_meta_minute', self::HOOK ) ) {
				set_transient( self::ERROR, time(), DAY_IN_SECONDS );
			}
		}
	}

	/**
	 * Bounded delivery worker needs a short interval.
	 *
	 * @param array $schedules Cron schedules.
	 * @return array
	 */
	public static function schedules( array $schedules ) {
		$schedules['tagbridge_meta_minute'] = array(
			'interval' => 60,
			'display'  => __( 'Tagbridge Meta delivery (every minute)', 'tagbridge' ),
		);
		return $schedules;
	}

	/**
	 * Bind payloads to the effective consent and integration configuration.
	 *
	 * @return string
	 */
	public static function fingerprint() {
		return hash_hmac( 'sha256', (string) wp_json_encode( array( Settings::all(), GlobalSettings::all(), PrivacyGate::consent_provider(), get_option( self::EPOCH, '' ) ) ), wp_salt( 'auth' ) );
	}

	/**
	 * Capture a normalized event without HTTP.
	 *
	 * @param Event $event Event.
	 * @return bool
	 */
	public static function enqueue( Event $event ) {
		if ( ! Options::is_module_enabled( Module::ID ) || ! Settings::server_configured() || empty( Settings::all()['events'][ $event->name() ] ) ) {
			return false;
		}
		$data = Conversion::build( $event );
		if ( null === $data ) {
			return false;
		}
		$body = wp_json_encode( $data );
		$ok   = is_string( $body ) && Store::enqueue( Module::ID, $event->id(), $event->name(), $body, self::fingerprint(), time() );
		if ( ! $ok ) {
			set_transient( self::ERROR, time(), DAY_IN_SECONDS );
		}
		return $ok;
	}

	/**
	 * Stop scheduled work and erase stored delivery data.
	 *
	 * @return void
	 */
	public static function stop() {
		update_option( self::EPOCH, Event::generate_id(), false );
		wp_clear_scheduled_hook( self::HOOK );
		Store::clear( Module::ID );
		delete_transient( self::ERROR );
	}

	/**
	 * Invalidate pending work on meaningful settings changes.
	 *
	 * @param mixed $old_value Old options.
	 * @param mixed $new_value New options.
	 * @return void
	 */
	public static function settings_changed( $old_value, $new_value ) {
		$old = is_array( $old_value ) ? $old_value : array();
		$new = is_array( $new_value ) ? $new_value : array();
		if ( empty( $new['modules'][ Module::ID ] ) || empty( $new[ Module::ID ]['pixel_id'] ) || empty( $new[ Module::ID ]['access_token'] ) ) {
			self::stop();
			return;
		}
		if ( ( $old[ Module::ID ] ?? array() ) !== ( $new[ Module::ID ] ?? array() ) || ( $old['global'] ?? array() ) !== ( $new['global'] ?? array() ) ) {
			update_option( self::EPOCH, Event::generate_id(), false );
			Store::invalidate( Module::ID, time() );
		}
	}

	/**
	 * Check current settings and consent provider.
	 *
	 * @param array $row Claimed job.
	 * @return bool
	 */
	public static function can_send( array $row ) {
		Options::flush_cache();
		GlobalSettings::flush_cache();
		return Options::is_module_enabled( Module::ID ) && Settings::server_configured() && Consent::available() && ! empty( Settings::all()['events'][ $row['event_name'] ] ) && hash_equals( self::fingerprint(), (string) $row['fingerprint'] );
	}

	/**
	 * Drain the Meta destination.
	 *
	 * @return void
	 */
	public static function run() {
		Worker::drain(
			Module::ID,
			array( self::class, 'can_send' ),
			static function ( $row ) {
				return Transport::deliver( $row['payload'] );
			}
		);
	}
}
