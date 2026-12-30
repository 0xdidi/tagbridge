<?php
/**
 * Configuration-bound queue orchestration for provider destinations.
 *
 * @package Tagbridge\Platform\Delivery
 */

namespace Tagbridge\Platform\Delivery;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

/** A reusable scheduler, consent guard and queue for a single destination. */
final class Destination {

	/**
	 * Destination ID.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Owning module ID.
	 *
	 * @var string
	 */
	private $module;

	/**
	 * Consent category.
	 *
	 * @var string
	 */
	private $category;

	/**
	 * Require a configured consent provider even in consent-Off mode.
	 *
	 * @var bool
	 */
	private $strict;

	/**
	 * Determine whether destination configuration is usable.
	 *
	 * @var callable
	 */
	private $configured;

	/**
	 * Check whether a canonical event is enabled.
	 *
	 * @var callable
	 */
	private $enabled;

	/**
	 * Deliver a queued JSON payload.
	 *
	 * @var callable
	 */
	private $deliver;

	/**
	 * Whether the module is enabled by default.
	 *
	 * @var bool
	 */
	private $default_enabled;

	/**
	 * Whether expired worker leases may be retried.
	 *
	 * @var bool
	 */
	private $recover_leases;

	/**
	 * Extract settings relevant to this destination in a shared module.
	 *
	 * @var callable|null
	 */
	private $settings_scope;

	/**
	 * Construct a provider destination.
	 *
	 * @param string        $id Destination ID.
	 * @param string        $module Owning module ID.
	 * @param string        $category Consent category.
	 * @param bool          $strict Require actual consent in every mode.
	 * @param callable      $configured Configuration check.
	 * @param callable      $enabled Event routing check.
	 * @param callable      $deliver Transport callback.
	 * @param bool          $default_enabled Module enabled by default.
	 * @param bool          $recover_leases Whether expired claims can be retried.
	 * @param callable|null $settings_scope Optional module settings selector.
	 */
	public function __construct( $id, $module, $category, $strict, callable $configured, callable $enabled, callable $deliver, $default_enabled = false, $recover_leases = true, ?callable $settings_scope = null ) {
		$this->id              = $id;
		$this->module          = $module;
		$this->category        = $category;
		$this->strict          = $strict;
		$this->configured      = $configured;
		$this->enabled         = $enabled;
		$this->deliver         = $deliver;
		$this->default_enabled = $default_enabled;
		$this->recover_leases  = $recover_leases;
		$this->settings_scope  = $settings_scope;
	}

	/**
	 * Use the same configuration for invalidation and delivery checks.
	 *
	 * @param mixed $settings Stored module options.
	 * @return array
	 */
	private function scoped_settings( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();
		return $this->settings_scope ? ( $this->settings_scope )( $settings ) : $settings;
	}

	/**
	 * Derive a cron hook from a module-owned identifier.
	 *
	 * @param string $id Destination ID.
	 * @return string
	 */
	public static function hook( $id ) {
		return 'tagbridge_delivery_' . str_replace( '-', '_', $id );
	}

	/**
	 * Derive an epoch option.
	 *
	 * @param string $id Destination ID.
	 * @return string
	 */
	public static function epoch( $id ) {
		return self::hook( $id ) . '_epoch';
	}

	/**
	 * Derive the transient for scheduling or storage errors.
	 *
	 * @param string $id Destination ID.
	 * @return string
	 */
	public static function error_key( $id ) {
		return self::hook( $id ) . '_error';
	}

	/**
	 * Whether the active privacy configuration allows processing.
	 *
	 * @return bool
	 */
	public function privacy_available() {
		if ( Policy::CONSENT_OFF === GlobalSettings::consent_mode() ) {
			return ! $this->strict;
		}
		return PrivacyGate::is_consent_api_active();
	}

	/**
	 * Check event-time privacy, including delayed order snapshots.
	 *
	 * @param Event $event Event.
	 * @return bool
	 */
	public function allows_event( Event $event ) {
		if ( ! $this->privacy_available() || $event->context( 'excluded', false ) || $event->context( 'cookieless', false ) ) {
			return false;
		}
		if ( $event->context( 'skip_session_consent', false ) ) {
			$denied       = $event->context( 'denied_consent_categories' );
			$has_snapshot = is_array( $denied );
			$decision     = Policy::evaluate_consent( GlobalSettings::consent_mode(), $has_snapshot, $has_snapshot && ! in_array( $this->category, $denied, true ) );
		} else {
			$decision = PrivacyGate::decision( $this->category, $event->context( 'wp_user' ) );
			if ( $this->strict && ! PrivacyGate::has_consent( $this->category ) ) {
				return false;
			}
		}
		return ! empty( $decision['allowed'] ) && empty( $decision['cookieless'] );
	}

	/**
	 * Bind events to credentials, module routing, privacy settings and an epoch.
	 *
	 * @return string
	 */
	public function fingerprint() {
		return hash_hmac(
			'sha256',
			(string) wp_json_encode( array( $this->scoped_settings( Options::module_data( $this->module ) ), GlobalSettings::all(), PrivacyGate::is_consent_api_active(), get_option( self::epoch( $this->id ), '' ) ) ),
			wp_salt( 'auth' )
		);
	}

	/**
	 * Register worker and configuration invalidation.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Bounded, opt-in, timely notifications.
		add_action( self::hook( $this->id ), array( $this, 'run' ) );
		add_action( 'update_option_tagbridge', array( $this, 'settings_changed' ), 10, 2 );
		if ( ! ( $this->configured )() || ! $this->privacy_available() ) {
			// Erase pending payloads if the current configuration is unusable.
			if ( wp_next_scheduled( self::hook( $this->id ) ) ) {
				Store::invalidate( $this->id, time() );
				wp_clear_scheduled_hook( self::hook( $this->id ) );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::hook( $this->id ) ) && ! wp_schedule_event( time() + 60, 'tagbridge_destination_minute', self::hook( $this->id ) ) ) {
			set_transient( self::error_key( $this->id ), time(), DAY_IN_SECONDS );
		}
	}

	/**
	 * Shared queue schedule.
	 *
	 * @param array $schedules WordPress schedules.
	 * @return array
	 */
	public static function schedules( array $schedules ) {
		$schedules['tagbridge_destination_minute'] = array(
			'interval' => 60,
			'display'  => __( 'Tagbridge delivery (every minute)', 'tagbridge' ),
		);
		return $schedules;
	}

	/**
	 * Enqueue a prepared provider payload, without making an HTTP request.
	 *
	 * @param Event       $event Canonical event.
	 * @param array       $payload Destination-ready payload.
	 * @param string|null $event_id Optional stable child ID for fanout.
	 * @return bool
	 */
	public function enqueue( Event $event, array $payload, $event_id = null ) {
		if ( ! Options::is_module_enabled( $this->module, $this->default_enabled ) || ! ( $this->configured )() || ! ( $this->enabled )( $event->name() ) || ! $this->allows_event( $event ) ) {
			return false;
		}
		$body = wp_json_encode( $payload );
		$ok   = is_string( $body ) && Store::enqueue( $this->id, $event_id ?? $event->id(), $event->name(), $body, $this->fingerprint(), time() );
		if ( ! $ok ) {
			set_transient( self::error_key( $this->id ), time(), DAY_IN_SECONDS );
		}
		return $ok;
	}

	/**
	 * Invalidate work when its owner or global privacy settings change.
	 *
	 * @param mixed $old_value Prior options.
	 * @param mixed $new_value New options.
	 * @return void
	 */
	public function settings_changed( $old_value, $new_value ) {
		$old = is_array( $old_value ) ? $old_value : array();
		$new = is_array( $new_value ) ? $new_value : array();
		if ( ! ( $new['modules'][ $this->module ] ?? $this->default_enabled ) ) {
			self::stop( $this->id );
			return;
		}
		if ( $this->scoped_settings( $old[ $this->module ] ?? array() ) !== $this->scoped_settings( $new[ $this->module ] ?? array() ) || ( $old['global'] ?? array() ) !== ( $new['global'] ?? array() ) ) {
			update_option( self::epoch( $this->id ), Event::generate_id(), false );
			Store::invalidate( $this->id, time() );
		}
	}

	/**
	 * Stop scheduled delivery and erase payloads and receipt history.
	 *
	 * @param string $id Destination ID.
	 * @return void
	 */
	public static function stop( $id ) {
		update_option( self::epoch( $id ), Event::generate_id(), false );
		wp_clear_scheduled_hook( self::hook( $id ) );
		Store::clear( $id );
		delete_transient( self::error_key( $id ) );
	}

	/**
	 * Revalidate a claimed row against current settings.
	 *
	 * @param array $row Claimed delivery.
	 * @return bool
	 */
	public function can_send( array $row ) {
		Options::flush_cache();
		GlobalSettings::flush_cache();
		return Options::is_module_enabled( $this->module, $this->default_enabled ) && ( $this->configured )() && ( $this->enabled )( $row['event_name'] ) && $this->privacy_available() && hash_equals( $this->fingerprint(), (string) $row['fingerprint'] );
	}

	/**
	 * Drain this destination.
	 *
	 * @return void
	 */
	public function run() {
		Worker::drain( $this->id, array( $this, 'can_send' ), $this->deliver, $this->recover_leases );
	}
}
