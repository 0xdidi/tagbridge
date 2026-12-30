<?php
/**
 * Klaviyo marketing lifecycle integration.
 *
 * @package Tagbridge\Modules\Klaviyo
 */

namespace Tagbridge\Modules\Klaviyo;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Platform\Delivery\Destination;
use Tagbridge\Platform\Modules\ConfigurableModule;
use Tagbridge\Platform\Modules\EventSubscriberInterface;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\Options;

/** Strict marketing consent and queued profile-associated events. */
final class Module implements ConfigurableModule, EventSubscriberInterface {

	const ID              = 'klaviyo';
	const CHECKOUT_MARKER = '_tagbridge_klaviyo_checkout';

	/**
	 * Module identifier.
	 *
	 * @return string
	 */
	public function id() {
		return self::ID;
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Klaviyo', 'tagbridge' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Sync consented WooCommerce checkout, paid order and product events to Klaviyo profiles.', 'tagbridge' );
	}

	/**
	 * Icon path.
	 *
	 * @return string
	 */
	public function icon() {
		return 'assets/icons/klaviyo.svg';
	}

	/**
	 * Category.
	 *
	 * @return string
	 */
	public function category() {
		return 'crm';
	}

	/**
	 * Consent category.
	 *
	 * @return string
	 */
	public function consent_category() {
		return ConsentCategory::MARKETING;
	}

	/**
	 * Construct the shared destination queue.
	 *
	 * @return Destination
	 */
	public static function destination() {
		return new Destination(
			self::ID,
			self::ID,
			ConsentCategory::MARKETING,
			true,
			array( Settings::class, 'configured' ),
			static function ( $name ) {
				return ! empty( Settings::all()['events'][ $name ] );
			},
			static function ( $row ) {
				return Transport::deliver( $row['payload'] );
			}
		);
	}

	/**
	 * Register queue and checkout provenance.
	 *
	 * @return void
	 */
	public function boot() {
		self::destination()->register();
		add_filter( 'tagbridge_order_checkout_meta', array( $this, 'capture_checkout' ), 10, 2 );
	}

	/**
	 * Persist only a keyed configuration marker on consented checkout orders.
	 *
	 * @param array  $meta Existing module metadata.
	 * @param object $order Checkout order.
	 * @return array
	 */
	public function capture_checkout( array $meta, $order ) {
		unset( $order );
		$queue   = self::destination();
		$privacy = PrivacyGate::decision( ConsentCategory::MARKETING );
		if ( Settings::configured() && $queue->privacy_available() && ! empty( $privacy['allowed'] ) && empty( $privacy['cookieless'] ) && PrivacyGate::has_consent( ConsentCategory::MARKETING ) ) {
			$meta[ self::CHECKOUT_MARKER ] = $queue->fingerprint();
		}
		return $meta;
	}

	/**
	 * Queue selected lifecycle events after explicit marketing consent.
	 *
	 * @param Event $event Canonical event.
	 * @return bool
	 */
	public function handle_event( Event $event ) {
		$queue = self::destination();
		if ( ! Options::is_module_enabled( self::ID ) || ! Settings::configured() || empty( Settings::all()['events'][ $event->name() ] ) || ! $queue->allows_event( $event ) ) {
			return false;
		}
		$order = $event->context( 'order' );
		if ( in_array( $event->name(), array( Schema::CHECKOUT_STARTED, Schema::ORDER_COMPLETED ), true ) ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) || ! method_exists( $order, 'get_billing_email' ) || ! hash_equals( $queue->fingerprint(), (string) $order->get_meta( self::CHECKOUT_MARKER ) ) ) {
				return false;
			}
			$email = (string) $order->get_billing_email();
		} elseif ( Schema::USER_REGISTERED === $event->name() && ! is_admin() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$user  = $event->context( 'wp_user' );
			$email = is_object( $user ) && isset( $user->user_email ) ? (string) $user->user_email : '';
		} else {
			return false;
		}
		$accepted = false;
		foreach ( Payload::map( $event, $email, ! empty( Settings::all()['ordered_product'] ) ) as $id => $body ) {
			$accepted = $queue->enqueue( $event, $body, $id ) || $accepted;
		}
		return $accepted;
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public function default_settings() {
		return Settings::defaults();
	}

	/**
	 * Sanitize input.
	 *
	 * @param array $raw Submitted settings.
	 * @return array
	 */
	public function sanitize( array $raw ) {
		return Settings::sanitize( $raw );
	}

	/**
	 * Check key format before saving.
	 *
	 * @param array $sanitized Proposed settings.
	 * @return array
	 */
	public function before_save( array $sanitized ) {
		if ( '' !== $sanitized['private_key'] && ! Settings::valid_key( $sanitized['private_key'] ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Enter a Klaviyo private API key with events:write scope.', 'tagbridge' ),
			);
		}
		return array(
			'ok'      => true,
			'message' => __( 'Klaviyo settings saved. Verify accepted events in your test profile.', 'tagbridge' ),
		);
	}

	/**
	 * Whether credentials are configured.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return Settings::configured();
	}

	/**
	 * Render the module settings.
	 *
	 * @return void
	 */
	public function render_settings() {
		SettingsPanel::render();
	}
}
