<?php
/**
 * Cache-safe browser/server pairing for public product views.
 *
 * @package Tagbridge\Modules\Meta
 */

namespace Tagbridge\Modules\Meta;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Meta\Mapper;
use Tagbridge\Platform\Http\RequestContext;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\Options;

/** Generate one conversion ID per consented browser occurrence, never per cached page. */
final class ProductView {

	const ACTION = 'tagbridge_meta_product_view';

	/**
	 * Whether pairing is enabled and currently usable.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$config = Settings::all();
		return Options::is_module_enabled( Module::ID ) && Settings::server_configured() && Consent::available() && ! empty( $config['paired_views'] ) && ! empty( $config['events'][ Schema::PRODUCT_VIEWED ] ) && '' === $config['test_event_code'];
	}

	/**
	 * Determine whether the current request is a public guest product view.
	 *
	 * @return bool
	 */
	public static function eligible_page() {
		foreach ( array( 'is_cart', 'is_checkout', 'is_account_page' ) as $condition ) {
			if ( function_exists( $condition ) && $condition() ) {
				return false;
			}
		}
		return self::enabled() && ! is_admin() && ! is_user_logged_in() && ! is_feed() && ! is_embed() && ! post_password_required() && ! PrivacyGate::is_user_excluded() && ! PrivacyGate::is_dnt_blocked() && function_exists( 'is_product' ) && is_product();
	}

	/**
	 * Bind a public product to current configuration. Safe in cached markup.
	 *
	 * @param int $product_id Product ID.
	 * @return string
	 */
	public static function proof( $product_id ) {
		return hash_hmac( 'sha256', 'product-view:' . $product_id . ':' . Queue::fingerprint(), wp_salt( 'auth' ) );
	}

	/**
	 * Build a paired conversion using only published public product data.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $proof Configuration-bound product proof.
	 * @return array|null
	 */
	public static function capture( $product_id, $proof ) {
		if ( ! self::enabled() || is_user_logged_in() || ! Consent::allowed() || $product_id <= 0 || ! is_string( $proof ) || ! hash_equals( self::proof( $product_id ), $proof ) || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}

		$post = get_post( $product_id );
		if ( ! is_object( $post ) || 'product' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return null;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product || ! $product->is_visible() ) {
			return null;
		}
		$event  = new Event(
			Schema::PRODUCT_VIEWED,
			array(
				'product_id' => $product_id,
				'price'      => $product->get_price(),
				'sku'        => $product->get_sku(),
				'currency'   => get_woocommerce_currency(),
			)
		);
		$mapped = Mapper::map_event( $event, Settings::all()['catalog_ids'] );
		if ( null === $mapped || ! Queue::enqueue( $event ) ) {
			return null;
		}

		// The response contains only the event ID and public commerce data.
		return array(
			'pixel' => Settings::all()['pixel_id'],
			'id'    => $mapped['event_id'],
			'data'  => $mapped['custom_data'],
		);
	}

	/**
	 * A same-origin, uncached AJAX endpoint. No credential or user data is returned.
	 *
	 * @return void
	 */
	public static function serve() {
		nocache_headers();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict header matching.
		if ( ! RequestContext::same_origin_post( $_SERVER, home_url( '/' ), 'HTTP_X_TAGBRIDGE_PRODUCT_VIEW' ) ) {
			wp_send_json_error( null, 403 );
		}
		// Product proof is validated against the current configuration; the endpoint
		// does not accept arbitrary attributes, IDs for private records, or user data.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public, same-origin consented analytics endpoint with HMAC product proof.
		$id = isset( $_POST['product'] ) && is_string( $_POST['product'] ) ? absint( wp_unslash( $_POST['product'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$proof = isset( $_POST['proof'] ) && is_string( $_POST['proof'] ) ? sanitize_text_field( wp_unslash( $_POST['proof'] ) ) : '';
		wp_send_json_success( self::capture( $id, $proof ) );
	}
}
