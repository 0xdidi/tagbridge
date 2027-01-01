<?php
/**
 * WooCommerce product and paid receipt regression using real WC objects.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Integration;

use Tagbridge\Modules\Meta\ProductView;
use Tagbridge\Modules\Meta\Queue;
use Tagbridge\Modules\Meta\Transport;
use Tagbridge\Modules\Plausible\Revenue;
use Tagbridge\Platform\Delivery\Store;
use Tagbridge\Platform\Events\Sources\OrderDeliveryClaim;
use Tagbridge\Platform\Events\Sources\WooCommerceSource;
use Tagbridge\Platform\Events\EventBus;
use Tagbridge\Platform\Modules\EventSubscriberInterface;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'TAGBRIDGE_DELIVERY_SMOKE_TEST' ) || ! TAGBRIDGE_DELIVERY_SMOKE_TEST || ! defined( 'TAGBRIDGE_VERSION' ) || ! class_exists( 'WooCommerce' ) || function_exists( 'wp_has_consent' ) ) {
	exit( 1 );
}
require __DIR__ . '/fixtures/marketing-consent.php';

/**
 * Assert a CLI-only condition.
 *
 * @param bool   $condition Result.
 * @param string $message Failure.
 * @return void
 * @throws \RuntimeException On failure.
 */
function tagbridge_wc_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test only.
	}
}

$tagbridge_old = get_option( Options::OPTION_KEY, null );
tagbridge_wc_assert( empty( Store::recent( 'meta-capi' ) ) && ! Options::is_module_enabled( 'meta-capi' ) && ! Options::is_module_enabled( 'plausible' ), 'Use isolated test site without Meta or Plausible.' );
$tagbridge_requests = array();
$tagbridge_mock     = static function ( $pre, $args, $url ) use ( &$tagbridge_requests ) {
	$meta = 'https://graph.facebook.com/' . Transport::API_VERSION . '/123456789/events' === $url;
	if ( ! $meta && 'https://plausible.io/api/event' !== $url ) {
		return new \WP_Error( 'tagbridge_test_blocked', 'Unexpected HTTP request.' );
	}
	$tagbridge_requests[] = array(
		'url'  => $url,
		'args' => $args,
	);
	return array(
		'headers'  => array(),
		'body'     => $meta ? '{"events_received":1}' : '',
		'response' => array(
			'code'    => $meta ? 200 : 202,
			'message' => 'Mocked response',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $tagbridge_mock, 10, 3 );
// Synthetic orders must never send email from the isolated test site.
add_filter( 'pre_wp_mail', '__return_true' );
$tagbridge_product = null;
$tagbridge_order   = null;
try {
	update_option(
		Options::OPTION_KEY,
		array(
			'modules'   => array(
				'posthog'   => false,
				'meta-capi' => true,
				'plausible' => true,
			),
			'global'    => array( 'consent_mode' => 'require' ),
			'meta-capi' => array(
				'pixel_id'     => '123456789',
				'access_token' => 'synthetic_token',
				'paired_views' => true,
			),
			'plausible' => array(
				'script_url'    => 'https://plausible.io/js/pa-test.js',
				'purchase_goal' => true,
				'site_domain'   => 'example.test',
			),
		)
	);
	Options::flush_cache();
	GlobalSettings::flush_cache();
	Queue::register();
	$_SERVER['REMOTE_ADDR']                       = '8.8.8.8';
	$_SERVER['HTTP_USER_AGENT']                   = 'Synthetic Tagbridge browser';
	$GLOBALS['tagbridge_test_marketing_consent']  = true;
	$GLOBALS['tagbridge_test_statistics_consent'] = true;

	$tagbridge_product = new \WC_Product_Simple();
	$tagbridge_product->set_name( 'Synthetic Tagbridge product' );
	$tagbridge_product->set_status( 'publish' );
	$tagbridge_product->set_regular_price( '25' );
	$tagbridge_product->set_price( '25' );
	$tagbridge_product->save();
	$tagbridge_id = $tagbridge_product->get_id();
	tagbridge_wc_assert( null === ProductView::capture( $tagbridge_id, 'invalid-proof' ), 'A fabricated product proof was accepted.' );
	$tagbridge_paired = ProductView::capture( $tagbridge_id, ProductView::proof( $tagbridge_id ) );
	tagbridge_wc_assert( is_array( $tagbridge_paired ) && empty( $tagbridge_requests ), 'Product view did not queue.' );
	Queue::run();
	$tagbridge_sent = json_decode( $tagbridge_requests[0]['args']['body'], true );
	tagbridge_wc_assert( $tagbridge_paired['id'] === $tagbridge_sent['data'][0]['event_id'] && 'ViewContent' === $tagbridge_sent['data'][0]['event_name'], 'Browser and server Meta IDs differ.' );

	$tagbridge_order = wc_create_order();
	tagbridge_wc_assert( $tagbridge_order instanceof \WC_Order, 'Could not create order.' );

	// Competing claims must use two real database connections, independent of
	// WooCommerce's HPOS/legacy object caches.
	global $wpdb;
	$tagbridge_second_db          = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$tagbridge_second_db->options = $wpdb->options;
	$tagbridge_first_claim        = OrderDeliveryClaim::acquire( $tagbridge_order->get_id(), 'integration_claim', $wpdb );
	tagbridge_wc_assert( null !== $tagbridge_first_claim, 'Unable to acquire first lifecycle claim.' );
	try {
		$tagbridge_competitor = OrderDeliveryClaim::acquire( $tagbridge_order->get_id(), 'integration_claim', $tagbridge_second_db );
		if ( null !== $tagbridge_competitor ) {
			$tagbridge_competitor->release();
			throw new \RuntimeException( 'Competing database connection acquired an active lifecycle claim.' );
		}
	} finally {
		$tagbridge_first_claim->release();
	}
	$tagbridge_retry_claim = OrderDeliveryClaim::acquire( $tagbridge_order->get_id(), 'integration_claim', $tagbridge_second_db );
	tagbridge_wc_assert( null !== $tagbridge_retry_claim, 'Claim was not released for retry.' );
	$tagbridge_retry_claim->release();
	$tagbridge_expiring = OrderDeliveryClaim::acquire( $tagbridge_order->get_id(), 'expiry', $wpdb );
	$tagbridge_key      = 'tagbridge_wc_claim_' . hash( 'sha256', $tagbridge_order->get_id() . ':expiry' );
	$wpdb->update( $wpdb->options, array( 'option_value' => '1:expired' ), array( 'option_name' => $tagbridge_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$tagbridge_replacement = OrderDeliveryClaim::acquire( $tagbridge_order->get_id(), 'expiry', $tagbridge_second_db );
	tagbridge_wc_assert( $tagbridge_replacement && ! $tagbridge_expiring->renew(), 'Expired worker reclaimed a replacement lease.' );
	$tagbridge_expiring->release();
	tagbridge_wc_assert( $tagbridge_replacement->renew(), 'Stale release deleted the replacement.' );
	$tagbridge_replacement->release();
	$tagbridge_second_db->close();

	// Real WC CRUD must preserve metadata that belongs to the caller's
	// unsaved hook object, while independently persisting delivery receipts.
	$tagbridge_order->update_meta_data( WooCommerceSource::ORDER_DENIED_CONSENT_META, array() );
	$tagbridge_order->save_meta_data();
	$tagbridge_order->update_meta_data( '_tagbridge_test_other_plugin', 'unsaved' );
	$tagbridge_bus          = new EventBus();
	$tagbridge_provider     = new class() implements EventSubscriberInterface {
		/**
		 * Number of synthetic cancellations accepted.
		 *
		 * @var int
		 */
		public $attempts = 0;
		/**
		 * Synthetic route.
		 *
		 * @var string
		 */
		public $route = 'first';
		public function id() {
			return 'synthetic-receipt-' . $this->route; }
		public function label() {
			return 'Synthetic'; }
		public function description() {
			return ''; }
		public function icon() {
			return ''; }
		public function category() {
			return 'analytics'; }
		public function consent_category() {
			return ConsentCategory::STATISTICS; }
		public function boot() {}
		public function handle_event( Event $event ) {
			++$this->attempts;
			tagbridge_wc_assert( 37.0 === (float) $event->properties()['value'], 'Unsaved hook total lost.' );
			return Schema::ORDER_CANCELLED === $event->name() && ( 'first' === $this->route || $this->attempts > 1 );
		}
	};
	$tagbridge_retry        = clone $tagbridge_provider;
	$tagbridge_retry->route = 'retry';
	$tagbridge_bus->subscribe( $tagbridge_provider );
	$tagbridge_bus->subscribe( $tagbridge_retry );
	$tagbridge_hook_order = new class( $tagbridge_order->get_id(), 'required' ) extends \WC_Order {
		public function __construct( $id, $required ) {
			tagbridge_wc_assert( 'required' === $required, 'Missing subclass argument.' );
			parent::__construct( $id );
		}
	};
	$tagbridge_hook_order->set_total( '37' );
	$tagbridge_hook_order->update_meta_data( '_tagbridge_test_other_plugin', 'unsaved' );
	$tagbridge_source = new WooCommerceSource( $tagbridge_bus );
	$tagbridge_source->on_order_cancelled( $tagbridge_order->get_id(), $tagbridge_hook_order );
	$tagbridge_source->on_order_cancelled( $tagbridge_order->get_id(), $tagbridge_hook_order );
	$tagbridge_fresh = new \WC_Order( $tagbridge_order->get_id() );
	$tagbridge_fresh->read_meta_data( true );
	$tagbridge_marker = (string) $tagbridge_fresh->get_meta( WooCommerceSource::ORDER_CANCELLED_TRACKED_META );
	$tagbridge_state  = str_starts_with( $tagbridge_marker, 'receipts:v2:' ) ? json_decode( substr( $tagbridge_marker, 12 ), true ) : null;
	tagbridge_wc_assert(
		1 === $tagbridge_provider->attempts
		&& 2 === $tagbridge_retry->attempts
		&& is_array( $tagbridge_state )
		&& is_int( $tagbridge_state['until'] ?? null )
		&& $tagbridge_state['until'] > time()
		&& array() === ( $tagbridge_state['remaining'] ?? null ),
		'Real WooCommerce receipt was missing, malformed, or duplicated.'
	);
	tagbridge_wc_assert( 'unsaved' === $tagbridge_hook_order->get_meta( '_tagbridge_test_other_plugin' ) && '' === $tagbridge_fresh->get_meta( '_tagbridge_test_other_plugin' ), 'Lifecycle tracking discarded or saved caller metadata.' );
	if ( 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' ) && 'yes' === get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ) ) {
		tagbridge_wc_assert( hash_equals( $tagbridge_marker, (string) get_post_meta( $tagbridge_order->get_id(), WooCommerceSource::ORDER_CANCELLED_TRACKED_META, true ) ), 'HPOS compatibility-mode receipt backfill failed.' );
	}
	$tagbridge_order->delete_meta_data( '_tagbridge_test_other_plugin' );

	$tagbridge_order->add_product( $tagbridge_product, 1 );
	$tagbridge_order->calculate_totals();
	Revenue::checkout( $tagbridge_order );
	$tagbridge_order->set_status( 'processing' );
	$tagbridge_order->save();
	$tagbridge_expires  = time() + 180;
	$tagbridge_method   = new \ReflectionMethod( Revenue::class, 'proof' );
	$tagbridge_proof    = $tagbridge_method->invoke( null, $tagbridge_order, $tagbridge_expires );
	$tagbridge_order_id = $tagbridge_order->get_id();
	tagbridge_wc_assert( ! Revenue::send( $tagbridge_order_id, $tagbridge_expires, 'invalid' ), 'Fabricated receipt proof was accepted.' );
	$GLOBALS['tagbridge_test_statistics_consent'] = false;
	tagbridge_wc_assert( ! Revenue::send( $tagbridge_order_id, $tagbridge_expires, $tagbridge_proof ), 'Denied statistics consent was accepted.' );
	$GLOBALS['tagbridge_test_statistics_consent'] = true;
	$_SERVER['HTTP_USER_AGENT']                   = 'Unrelated browser';
	tagbridge_wc_assert( ! Revenue::send( $tagbridge_order_id, $tagbridge_expires, $tagbridge_proof ), 'Unrelated browser was accepted.' );
	$_SERVER['HTTP_USER_AGENT'] = 'Synthetic Tagbridge browser';
	tagbridge_wc_assert( Revenue::send( $tagbridge_order_id, $tagbridge_expires, $tagbridge_proof ), 'Verified receipt failed to send.' );
	tagbridge_wc_assert( ! Revenue::send( $tagbridge_order_id, $tagbridge_expires, $tagbridge_proof ) && 2 === count( $tagbridge_requests ), 'Duplicate Plausible receipt was delivered.' );
	$tagbridge_sent = json_decode( $tagbridge_requests[1]['args']['body'], true );
	tagbridge_wc_assert( 'Purchase' === $tagbridge_sent['name'] && ! isset( $tagbridge_sent['order_id'], $tagbridge_sent['email'] ), 'Purchase payload contained identifying data.' );
	\WP_CLI::success( 'WooCommerce ' . WC_VERSION . ': real product Meta paired event ID, paid guest revenue proof, consent and duplicate suppression passed.' );
} finally {
	if ( $tagbridge_order instanceof \WC_Order ) {
		$tagbridge_order->delete( true );
	}
	if ( $tagbridge_product instanceof \WC_Product ) {
		$tagbridge_product->delete( true );
	}
	remove_filter( 'pre_http_request', $tagbridge_mock, 10 );
	remove_filter( 'pre_wp_mail', '__return_true' );
	Queue::stop();
	if ( null === $tagbridge_old ) {
		delete_option( Options::OPTION_KEY );
	} else {
		update_option( Options::OPTION_KEY, $tagbridge_old );
	}
}
