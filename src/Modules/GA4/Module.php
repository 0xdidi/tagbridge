<?php
/**
 * Google Analytics 4 integration module.
 *
 * @package Tagbridge\Modules\GA4
 */

namespace Tagbridge\Modules\GA4;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\GA4\Mapper;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Modules\GA4\Events\Dispatcher;
use Tagbridge\Modules\GA4\Frontend\Enqueue;
use Tagbridge\Platform\Admin\SettingsPage;
use Tagbridge\Platform\Modules\ConfigurableModule;
use Tagbridge\Platform\Delivery\Destination;
use Tagbridge\Platform\Modules\EventSubscriberInterface;

/**
 * Loads gtag.js with Consent Mode v2 and sends server-side Measurement Protocol events.
 */
final class Module implements ConfigurableModule, EventSubscriberInterface {

	/**
	 * Stable module id.
	 *
	 * @var string
	 */
	const ID = 'ga4';

	/**
	 * Order meta key storing the visitor's _ga client_id at checkout.
	 *
	 * @var string
	 */
	const ORDER_CLIENT_ID_META = '_tagbridge_ga_client_id';

	/**
	 * Admin-post action for testing GA4 Measurement Protocol.
	 *
	 * @var string
	 */
	const ACTION_TEST = 'tagbridge_test_ga4';

	/**
	 * Nonce action for testing GA4 Measurement Protocol.
	 *
	 * @var string
	 */
	const NONCE_TEST = 'tagbridge_test_ga4';

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id() {
		return self::ID;
	}

	/**
	 * Module label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Google Analytics 4', 'tagbridge' );
	}

	/**
	 * One-line description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Client gtag.js, server-side Measurement Protocol for WooCommerce, and Consent Mode v2.', 'tagbridge' );
	}

	/**
	 * Official GA4 icon path.
	 *
	 * @return string
	 */
	public function icon() {
		return 'assets/icons/ga4.svg';
	}

	/**
	 * Category slug.
	 *
	 * @return string
	 */
	public function category() {
		return 'analytics';
	}

	/**
	 * WordPress Consent API category.
	 *
	 * @return string
	 */
	public function consent_category() {
		return ConsentCategory::STATISTICS;
	}

	/**
	 * Wire runtime hooks when GA4 is enabled.
	 *
	 * @return void
	 */
	public function boot() {
		( new Enqueue() )->register();
		self::destination()->register();

		add_filter( 'tagbridge_order_checkout_meta', array( $this, 'capture_order_client_id' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION_TEST, array( $this, 'handle_test_mp' ) );
	}

	/**
	 * Persist the visitor's GA4 client_id on WooCommerce orders at checkout.
	 *
	 * @param array<string,mixed> $meta  Existing order metadata.
	 * @param object              $order WooCommerce order instance.
	 * @return array<string,mixed>
	 */
	public function capture_order_client_id( array $meta, $order ) {
		unset( $order );
		$cid = Dispatcher::cookie_client_id();
		if ( null !== $cid && '' !== $cid ) {
			$meta[ self::ORDER_CLIENT_ID_META ] = $cid;
		}
		return $meta;
	}

	/**
	 * Handle a normalized event from the shared EventBus.
	 *
	 * @param Event $event Normalized event.
	 * @return bool
	 */
	public function handle_event( Event $event ) {
		$payload = self::payload( $event );
		return null !== $payload && self::destination()->enqueue( $event, $payload );
	}

	/**
	 * Resolve a GA4 payload without network or queue side effects.
	 *
	 * @param Event $event Canonical event.
	 * @return array|null
	 */
	public static function payload( Event $event ) {
		if ( ! Settings::is_mp_configured() ) {
			return null;
		}

		$user_id   = Dispatcher::hashed_user_id( (int) $event->context( 'user_id', 0 ) );
		$client_id = '';

		if ( in_array( $event->name(), array( Schema::CHECKOUT_STARTED, Schema::ORDER_COMPLETED, Schema::ORDER_REFUNDED ), true ) ) {
			$order = $event->context( 'order' );
			if ( is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
				$client_id = (string) $order->get_meta( self::ORDER_CLIENT_ID_META );
			}
			if ( '' === $client_id && ! $event->context( 'skip_session_consent', false ) ) {
				$cid       = Dispatcher::cookie_client_id();
				$client_id = null !== $cid ? $cid : '';
			}
			if ( '' === $client_id && in_array( $event->name(), array( Schema::ORDER_COMPLETED, Schema::ORDER_REFUNDED ), true ) ) {
				$order_id  = (int) $event->context( 'order_id', 0 );
				$client_id = $order_id > 0 ? $order_id . '.' . $event->timestamp() : '';
			}
		} else {
			$cid       = Dispatcher::cookie_client_id();
			$client_id = null !== $cid ? $cid : '';
		}

		return Dispatcher::payload( $event, $client_id, $user_id );
	}

	/**
	 * Shared GA4 delivery queue.
	 *
	 * @return Destination
	 */
	public static function destination() {
		return new Destination(
			self::ID,
			self::ID,
			ConsentCategory::STATISTICS,
			false,
			static function () {
				Settings::flush_cache();
				return Settings::is_mp_configured() && ! empty( Settings::server_events()['enabled'] );
			},
			array( Settings::class, 'is_server_event_enabled' ),
			static function ( $row ) {
				return Dispatcher::deliver( $row['payload'] );
			},
			false,
			false
		);
	}

	/**
	 * Handle the admin "Test Measurement Protocol" action.
	 *
	 * @return void
	 */
	public function handle_test_mp() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tagbridge' ), 403 );
		}

		check_admin_referer( self::NONCE_TEST, 'tagbridge_ga4_test_nonce' );

		$test_event = new Event( 'tagbridge_test_event', array(), array( 'source' => 'tagbridge' ) );
		$result     = Dispatcher::send( $test_event, '1000000000.1000000000', null, true );

		set_transient(
			'tagbridge_flash_' . get_current_user_id(),
			array(
				'type'    => ! empty( $result['ok'] ) ? 'success' : 'error',
				'message' => $result['message'],
			),
			60
		);

		wp_safe_redirect( SettingsPage::module_url( self::ID ) );
		exit;
	}

	/**
	 * Default settings.
	 *
	 * @return array<string,mixed>
	 */
	public function default_settings() {
		return Settings::defaults();
	}

	/**
	 * Sanitize untrusted input.
	 *
	 * @param array<string,mixed> $raw Raw input.
	 * @return array<string,mixed>
	 */
	public function sanitize( array $raw ) {
		return Settings::sanitize( $raw );
	}

	/**
	 * Validate settings before persisting.
	 *
	 * @param array<string,mixed> $sanitized Sanitized settings.
	 * @return array{ok:bool,message:string}
	 */
	public function before_save( array $sanitized ) {
		$id = isset( $sanitized['measurement_id'] ) ? (string) $sanitized['measurement_id'] : '';
		if ( '' !== $id && ! Mapper::is_valid_measurement_id( $id ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Enter a valid GA4 Measurement ID starting with G- (for example G-ABC1234567).', 'tagbridge' ),
			);
		}

		return array(
			'ok'      => true,
			'message' => __( 'Google Analytics 4 settings saved.', 'tagbridge' ),
		);
	}

	/**
	 * Whether configured.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return Settings::is_configured();
	}

	/**
	 * Render GA4 settings UI.
	 *
	 * @return void
	 */
	public function render_settings() {
		( new SettingsPanel( $this->id() ) )->render();
	}
}
