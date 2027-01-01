<?php
/**
 * Meta integration.
 *
 * @package Tagbridge\Modules\Meta
 */

namespace Tagbridge\Modules\Meta;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Platform\Modules\ConfigurableModule;
use Tagbridge\Platform\Modules\EventSubscriberInterface;

/** Optional Pixel and server-side conversion tracking. */
final class Module implements ConfigurableModule, EventSubscriberInterface {

	const ID = 'meta-capi';

	/**
	 * Stable module identifier.
	 *
	 * @return string
	 */
	public function id() {
		return self::ID;
	}

	/**
	 * Integration label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Meta Pixel & Conversions API', 'tagbridge' );
	}

	/**
	 * Integration description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Meta Pixel pageviews and queued server-side WooCommerce conversions with marketing consent.', 'tagbridge' );
	}

	/**
	 * Icon asset path.
	 *
	 * @return string
	 */
	public function icon() {
		return 'assets/icons/meta-capi.svg';
	}

	/**
	 * Integration group.
	 *
	 * @return string
	 */
	public function category() {
		return 'ads';
	}

	/**
	 * Marketing consent category.
	 *
	 * @return string
	 */
	public function consent_category() {
		return ConsentCategory::MARKETING;
	}

	/**
	 * Register runtime hooks.
	 *
	 * @return void
	 */
	public function boot() {
		Queue::register();
		add_action( 'wp_ajax_nopriv_' . ProductView::ACTION, array( ProductView::class, 'serve' ) );
		add_action( 'wp_head', array( Pixel::class, 'print_snippet' ), 2 );
		add_filter( 'tagbridge_order_checkout_meta', array( $this, 'capture_checkout' ), 10, 2 );
		add_action( 'init', array( $this, 'register_cookies' ) );
	}

	/**
	 * Register documented Meta cookies with the consent API.
	 *
	 * @return void
	 */
	public function register_cookies() {
		if ( ! function_exists( 'wp_add_cookie_info' ) || ! Settings::configured() ) {
			return;
		}
		foreach ( array( '_fbp', '_fbc' ) as $cookie ) {
			wp_add_cookie_info( $cookie, 'Meta Pixel', ConsentCategory::MARKETING, __( '90 days', 'tagbridge' ), __( 'Meta advertising attribution identifier.', 'tagbridge' ), __( 'Browser identifier', 'tagbridge' ) );
		}
	}

	/**
	 * Record an approved checkout marker, not browser cookies or customer data.
	 *
	 * @param array  $meta  Existing order metadata.
	 * @param object $order WooCommerce order.
	 * @return array
	 */
	public function capture_checkout( array $meta, $order ) {
		unset( $order );
		if ( Settings::server_configured() && Consent::allowed() ) {
			$meta[ Conversion::ORDER_MARKER ] = Queue::fingerprint();
		}
		return $meta;
	}

	/**
	 * Process an authorized normalized conversion.
	 *
	 * @param Event $event Event.
	 * @return bool
	 */
	public function handle_event( Event $event ) {
		// When opted in, this public view is captured only by the uncached
		// first-party browser request. Never send two independent view IDs.
		if ( Schema::PRODUCT_VIEWED === $event->name() && ProductView::eligible_page() ) {
			return false;
		}
		return Queue::enqueue( $event );
	}

	/**
	 * Default configuration.
	 *
	 * @return array
	 */
	public function default_settings() {
		return Settings::defaults();
	}

	/**
	 * Sanitize submitted settings.
	 *
	 * @param array $raw Submitted fields.
	 * @return array
	 */
	public function sanitize( array $raw ) {
		return Settings::sanitize( $raw );
	}

	/**
	 * Validate the ID and bounded credential patterns.
	 *
	 * @param array $sanitized Candidate settings.
	 * @return array
	 */
	public function before_save( array $sanitized ) {
		$id    = $sanitized['pixel_id'];
		$token = $sanitized['access_token'];
		$test  = $sanitized['test_event_code'];
		if ( ( '' !== $id && ! Settings::valid_id( $id ) ) || ( '' !== $token && ( '' === $id || strlen( $token ) > 2048 || 1 !== preg_match( '/^[A-Za-z0-9_.|-]+$/D', $token ) ) ) || ( '' !== $test && 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $test ) ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Enter a valid Meta dataset ID, access token, and optional Test Events code.', 'tagbridge' ),
			);
		}
		return array(
			'ok'      => true,
			'message' => __( 'Meta settings saved. Verify delivery in Meta Events Manager.', 'tagbridge' ),
		);
	}

	/**
	 * Whether a dataset ID is configured.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return Settings::configured();
	}

	/**
	 * Render the admin settings.
	 *
	 * @return void
	 */
	public function render_settings() {
		SettingsPanel::render();
	}
}
