<?php
/**
 * WooCommerce Event Source.
 *
 * @package Tagbridge\Platform
 */

namespace Tagbridge\Platform\Events\Sources;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Events\EventBus;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;

/**
 * Emits normalized WooCommerce events onto the shared EventBus.
 */
final class WooCommerceSource {

	/**
	 * Order meta recording that checkout_started was captured.
	 *
	 * @var string
	 */
	const ORDER_CHECKOUT_TRACKED_META = '_tagbridge_checkout_tracked';

	/**
	 * Order meta recording that order_completed was captured (idempotency).
	 *
	 * @var string
	 */
	const ORDER_COMPLETED_TRACKED_META = '_tagbridge_order_completed_tracked';

	/**
	 * Order meta recording that order_cancelled was captured (idempotency).
	 *
	 * @var string
	 */
	const ORDER_CANCELLED_TRACKED_META = '_tagbridge_order_cancelled_tracked';

	/**
	 * Order meta recording whether the checkout visitor was excluded by privacy policy.
	 *
	 * @var string
	 */
	const ORDER_EXCLUDED_META = '_tagbridge_excluded';

	/**
	 * Order meta storing consent categories denied at checkout time.
	 *
	 * @var string
	 */
	const ORDER_DENIED_CONSENT_META = '_tagbridge_denied_consent';

	/**
	 * Order meta marking that a consent snapshot was taken at checkout.
	 *
	 * Distinguishes "snapshot taken, nothing denied" from "no snapshot"
	 * (admin/API/renewal/imported/pre-plugin orders), which must not be
	 * treated as consented in Require/Cookieless modes.
	 *
	 * @var string
	 */
	const ORDER_CONSENT_SNAPSHOT_META = '_tagbridge_consent_snapshot';

	/**
	 * Shared event bus.
	 *
	 * @var EventBus
	 */
	private $bus;

	/**
	 * Constructor.
	 *
	 * @param EventBus $bus Shared event bus.
	 */
	public function __construct( EventBus $bus ) {
		$this->bus = $bus;
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Register WooCommerce hooks when active.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! self::is_active() ) {
			return;
		}

		add_action( 'template_redirect', array( $this, 'on_product_view' ) );
		add_action( 'template_redirect', array( $this, 'on_cart_view' ) );
		add_action( 'woocommerce_add_to_cart', array( $this, 'on_add_to_cart' ), 10, 5 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_checkout' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_store_api_checkout' ), 10, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_order_status_changed' ), 10, 4 );
		add_action( 'woocommerce_order_refunded', array( $this, 'on_order_refunded' ), 10, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'on_order_cancelled' ), 10, 2 );
		add_action( 'woocommerce_order_status_failed', array( $this, 'on_payment_failed' ), 10, 2 );
	}

	/**
	 * Order statuses that count as a completed/paid purchase.
	 *
	 * @return string[]
	 */
	public static function purchase_order_statuses() {
		$defaults = array( 'processing', 'completed' );

		/**
		 * Filter the WooCommerce order statuses that trigger order_completed.
		 *
		 * @param string[] $statuses Status slugs without the wc- prefix.
		 */
		$statuses = (array) apply_filters( 'tagbridge_purchase_order_statuses', $defaults );
		return array_values( array_filter( array_map( 'strval', $statuses ) ) );
	}

	/**
	 * Capture a single product page view.
	 *
	 * @return void
	 */
	public function on_product_view() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		$product = wc_get_product( get_queried_object_id() );
		if ( ! $product ) {
			return;
		}

		$properties = $this->product_properties( $product );

		$this->bus->dispatch(
			new Event(
				Schema::PRODUCT_VIEWED,
				$properties,
				array(
					'source'     => 'woocommerce',
					'product_id' => (int) $product->get_id(),
				)
			)
		);
	}

	/**
	 * Capture a cart page view.
	 *
	 * @return void
	 */
	public function on_cart_view() {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() || ! function_exists( 'WC' ) ) {
			return;
		}

		$wc = WC();
		if ( ! is_object( $wc ) || empty( $wc->cart ) ) {
			return;
		}

		$cart       = $wc->cart;
		$properties = array(
			'value'      => method_exists( $cart, 'get_total' ) ? (float) $cart->get_total( 'edit' ) : 0.0,
			'currency'   => get_woocommerce_currency(),
			'item_count' => method_exists( $cart, 'get_cart_contents_count' ) ? (int) $cart->get_cart_contents_count() : 0,
		);

		$this->bus->dispatch(
			new Event(
				Schema::CART_VIEWED,
				$properties,
				array(
					'source' => 'woocommerce',
				)
			)
		);
	}

	/**
	 * Capture an add-to-cart action.
	 *
	 * @param string $cart_item_key Cart item key.
	 * @param int    $product_id    Product id.
	 * @param int    $quantity      Quantity added.
	 * @param int    $variation_id  Optional variation id.
	 * @param array  $variation     Optional variation attributes.
	 * @return void
	 */
	public function on_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id = 0, $variation = array() ) {
		unset( $cart_item_key, $variation );

		$variation_id = (int) $variation_id;
		$product      = wc_get_product( $variation_id > 0 ? $variation_id : $product_id );
		$parent       = $variation_id > 0 ? wc_get_product( $product_id ) : $product;

		$properties = array(
			'product_id' => (int) $product_id,
			'name'       => $parent ? (string) $parent->get_name() : ( $product ? (string) $product->get_name() : '' ),
			'quantity'   => (int) $quantity,
			'currency'   => get_woocommerce_currency(),
		);

		if ( $variation_id > 0 ) {
			$properties['variation_id'] = $variation_id;
		}

		if ( $product && method_exists( $product, 'get_price' ) ) {
			$properties['price'] = (float) $product->get_price();
		}

		if ( $product && method_exists( $product, 'get_sku' ) ) {
			$sku = (string) $product->get_sku();
			if ( '' !== $sku ) {
				$properties['sku'] = $sku;
			}
		}

		$category = $this->primary_category( (int) $product_id );
		if ( '' !== $category ) {
			$properties['category'] = $category;
		}

		$this->bus->dispatch(
			new Event(
				Schema::PRODUCT_ADDED_TO_CART,
				$properties,
				array(
					'source'     => 'woocommerce',
					'product_id' => (int) $product_id,
				)
			)
		);
	}

	/**
	 * Handle WooCommerce classic checkout submission.
	 *
	 * @param int         $order_id    Order id.
	 * @param array       $posted_data Posted checkout data.
	 * @param object|null $order       Optional WC_Order instance.
	 * @return void
	 */
	public function on_checkout( $order_id, $posted_data = array(), $order = null ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			$order = wc_get_order( $order_id );
		}

		$this->handle_checkout( $order );
	}

	/**
	 * Handle WooCommerce Store API (block) checkout submission.
	 *
	 * @param object|null $order WC_Order instance.
	 * @return void
	 */
	public function on_store_api_checkout( $order ) {
		$this->handle_checkout( $order );
	}

	/**
	 * Snapshot privacy & module metadata on the order and emit checkout_started.
	 *
	 * @param object|null $order WC_Order instance.
	 * @return void
	 */
	private function handle_checkout( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}

		if ( $order->get_meta( self::ORDER_CHECKOUT_TRACKED_META ) ) {
			return;
		}

		$order->update_meta_data( self::ORDER_CHECKOUT_TRACKED_META, (string) time() );

		$excluded    = PrivacyGate::is_user_excluded() || PrivacyGate::is_dnt_blocked();
		$customer_id = (int) $order->get_customer_id();
		if ( ! $excluded && $customer_id > 0 && function_exists( 'get_userdata' ) ) {
			$customer = get_userdata( $customer_id );
			if ( $customer ) {
				$excluded = PrivacyGate::is_user_excluded( $customer );
			}
		}

		if ( $excluded ) {
			$order->update_meta_data( self::ORDER_EXCLUDED_META, '1' );
		}

		$denied_consent = Policy::CONSENT_OFF === GlobalSettings::consent_mode() ? ConsentCategory::all() : PrivacyGate::denied_consent_categories();
		$order->update_meta_data( self::ORDER_DENIED_CONSENT_META, $denied_consent );
		$order->update_meta_data( self::ORDER_CONSENT_SNAPSHOT_META, '1' );

		/**
		 * Allow integration modules to persist attribution or identity metadata on the order at checkout.
		 *
		 * @param array<string,mixed> $meta  Key-value pairs saved via $order->update_meta_data().
		 * @param object              $order The WooCommerce order object.
		 */
		$module_meta = $excluded ? array() : (array) apply_filters( 'tagbridge_order_checkout_meta', array(), $order );
		foreach ( $module_meta as $meta_key => $meta_value ) {
			if ( is_string( $meta_key ) && '' !== $meta_key ) {
				$order->update_meta_data( $meta_key, $meta_value );
			}
		}

		$order->save();
		if ( $excluded ) {
			return;
		}

		$this->bus->dispatch(
			new Event(
				Schema::CHECKOUT_STARTED,
				$this->order_properties( $order ),
				array(
					'source'   => 'woocommerce',
					'order_id' => (int) $order->get_id(),
					'order'    => $order,
					'user_id'  => $customer_id,
				),
				self::order_event_id( $order, Schema::CHECKOUT_STARTED )
			)
		);
	}

	/**
	 * Trigger order_completed when an order transitions to a paid status.
	 *
	 * @param int         $order_id    Order id.
	 * @param string      $from_status Previous status slug.
	 * @param string      $to_status   New status slug.
	 * @param object|null $order       Optional WC_Order instance.
	 * @return void
	 */
	public function on_order_status_changed( $order_id, $from_status, $to_status, $order = null ) {
		unset( $from_status );
		if ( ! in_array( (string) $to_status, self::purchase_order_statuses(), true ) ) {
			return;
		}

		$this->on_order_completed( $order_id, $order );
	}

	/**
	 * Capture a completed order once (idempotent across repeated status transitions).
	 *
	 * Evaluates exclusion against the order/customer snapshot rather than the
	 * active admin session so an administrator marking a customer order complete
	 * still tracks the customer's revenue when appropriate.
	 *
	 * @param int         $order_id Order id.
	 * @param object|null $order    Optional WC_Order instance.
	 * @return void
	 */
	public function on_order_completed( $order_id, $order = null ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}

		$this->dispatch_order_lifecycle( Schema::ORDER_COMPLETED, $order, array(), self::ORDER_COMPLETED_TRACKED_META );
	}

	/**
	 * Capture a full or partial order refund once per refund id.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 * @return void
	 */
	public function on_order_refunded( $order_id, $refund_id = 0 ) {
		$order = wc_get_order( $order_id );
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}

		$extra = array();
		if ( (int) $refund_id > 0 ) {
			$extra['refund_id'] = (int) $refund_id;
			$refund             = wc_get_order( (int) $refund_id );
			if ( is_object( $refund ) && method_exists( $refund, 'get_amount' ) ) {
				$extra['refund_amount'] = (float) $refund->get_amount();
			}
		}

		$meta_key = (int) $refund_id > 0 ? '_tagbridge_refund_tracked_' . (int) $refund_id : '';
		$this->dispatch_order_lifecycle( Schema::ORDER_REFUNDED, $order, $extra, $meta_key );
	}

	/**
	 * Capture an order cancellation once.
	 *
	 * @param int         $order_id Order id.
	 * @param object|null $order    Optional WC_Order instance.
	 * @return void
	 */
	public function on_order_cancelled( $order_id, $order = null ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}

		$this->dispatch_order_lifecycle( Schema::ORDER_CANCELLED, $order, array(), self::ORDER_CANCELLED_TRACKED_META );
	}

	/**
	 * Capture a failed order payment.
	 *
	 * @param int         $order_id Order id.
	 * @param object|null $order    Optional WC_Order instance.
	 * @return void
	 */
	public function on_payment_failed( $order_id, $order = null ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}

		$this->dispatch_order_lifecycle( Schema::PAYMENT_FAILED, $order );
	}

	/**
	 * Dispatch an order lifecycle event using the order's privacy and consent snapshot.
	 *
	 * @param string              $event_name       Schema event name.
	 * @param object              $order            WC_Order instance.
	 * @param array<string,mixed> $extra_properties Optional extra properties.
	 * @param string              $idempotency_meta Optional order meta key for deduplication.
	 * @return void
	 */
	private function dispatch_order_lifecycle( $event_name, $order, array $extra_properties = array(), $idempotency_meta = '' ) {
		if ( ! $this->bus->has_subscribers() ) {
			return;
		}

		// The order marker alone is not atomic: independent requests can
		// both read it before either writes. Serialize the occurrence before
		// reading persisted privacy/marker state. Unkeyed failures remain
		// separate events, rather than coalescing multiple attempts.
		$claim = null;
		try {
			if ( '' !== $idempotency_meta ) {
				global $wpdb;
				$claim = OrderDeliveryClaim::acquire( (int) $order->get_id(), $idempotency_meta, $wpdb );
				if ( null === $claim ) {
					return;
				}
			}
			try {
				$this->dispatch_claimed_order_lifecycle( $event_name, $order, $extra_properties, $idempotency_meta, $claim );
			} finally {
				if ( null !== $claim ) {
					$claim->release();
				}
			}
		} catch ( \Throwable $error ) {
			// Never abort checkout or log raw database, order or provider data.
			error_log( 'Tagbridge: WooCommerce delivery interrupted during ' . $event_name . ' (' . get_class( $error ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Dispatch while holding the database claim for a keyed occurrence.
	 *
	 * @param string                  $event_name Schema event name.
	 * @param object                  $order WooCommerce order.
	 * @param array<string,mixed>     $extra_properties Extra event properties.
	 * @param string                  $idempotency_meta Lifecycle marker.
	 * @param OrderDeliveryClaim|null $claim Current claim.
	 * @return void
	 */
	private function dispatch_claimed_order_lifecycle( $event_name, $order, $extra_properties, $idempotency_meta, $claim ) {
		// Keep the hook's live order for event properties. Only the isolated
		// metadata reader/writer may reload or flush WooCommerce metadata.
		$storage = $order;
		if ( $order instanceof \WC_Abstract_Order ) {
			$fresh = wc_get_order( (int) $order->get_id() );
			if ( ! $fresh instanceof \WC_Abstract_Order || $fresh->get_id() !== $order->get_id() ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( 'Tagbridge: WooCommerce unable to reload order during ' . $event_name . '.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
				return;
			}
			$storage = clone $fresh;
		}
		if ( method_exists( $storage, 'read_meta_data' ) ) {
			$storage->read_meta_data( true );
		}
		$targets     = array_keys( $this->bus->subscribers() );
		$remaining   = array_fill_keys( $targets, 3 );
		$until       = time() + 86400;
		$marker      = $claim ? (string) $storage->get_meta( $idempotency_meta ) : '';
		$last_marker = $marker;
		$legacy_v1   = false;
		if ( 0 === strpos( $marker, 'receipts:v2:' ) ) {
			$state = json_decode( substr( $marker, 12 ), true );
			if ( ! is_array( $state ) || ! is_int( $state['until'] ?? null ) || $state['until'] <= time() || ! is_array( $state['remaining'] ?? null ) ) {
				return;
			}
			$until     = $state['until'];
			$remaining = $state['remaining'];
			foreach ( $remaining as $target_id => $count ) {
				if ( ! is_string( $target_id ) || ! in_array( $target_id, $targets, true ) || ! is_int( $count ) || $count < 1 || $count > 3 ) {
					return;
				}
			}
		} elseif ( 0 === strpos( $marker, 'receipts:' ) ) {
			$prior = json_decode( substr( $marker, 9 ) );
			if ( ! is_array( $prior ) || array_values( $prior ) !== $prior || array_filter( $prior, 'is_string' ) !== $prior ) {
				return;
			}
			// Legacy v1 markers have no expiry or closed target set. Ignore
			// orders older than 7 days to prevent retroactive delivery to newly
			// enabled destinations, and rewrite seen v1 markers to bounded v2.
			$created = method_exists( $order, 'get_date_created' ) ? $order->get_date_created() : null;
			if ( is_object( $created ) && method_exists( $created, 'getTimestamp' ) && (int) $created->getTimestamp() <= time() - ( 7 * 86400 ) ) {
				return;
			}
			$legacy_v1 = true;
			$remaining = array_diff_key( $remaining, array_flip( $prior ) );
		} elseif ( '' !== $marker && ( 0 !== strpos( $marker, 'pending:' ) || (int) substr( $marker, 8 ) > time() - OrderDeliveryClaim::TTL ) ) {
			return;
		}
		$receipts = array_diff( $targets, array_keys( $remaining ) );
		if ( ! array_diff( $targets, $receipts ) ) {
			if ( $legacy_v1 && $claim ) {
				$this->persist_receipts_v2( $storage, $claim, $idempotency_meta, $until, array(), $last_marker );
			}
			return;
		}

		$excluded    = '1' === (string) $storage->get_meta( self::ORDER_EXCLUDED_META );
		$customer_id = (int) $order->get_customer_id();
		if ( ! $excluded && $customer_id > 0 && function_exists( 'get_userdata' ) ) {
			$customer = get_userdata( $customer_id );
			if ( $customer ) {
				$excluded = PrivacyGate::is_user_excluded( $customer );
			}
		}

		if ( $excluded ) {
			return;
		}
		$denied_consent = $this->snapshot_denied_categories( $storage );
		$properties     = array_merge( $this->order_properties( $order ), $extra_properties );
		$left           = array();
		$this->bus->dispatch(
			new Event(
				$event_name,
				$properties,
				array(
					'source'                    => 'woocommerce',
					'order_id'                  => (int) $order->get_id(),
					'order'                     => $order,
					'user_id'                   => $customer_id,
					'skip_session_consent'      => true,
					'denied_consent_categories' => $denied_consent,
					'excluded'                  => false,
				),
				'' !== $idempotency_meta ? self::order_event_id( $order, $event_name, (int) ( $extra_properties['refund_id'] ?? 0 ) ) : ''
			),
			$receipts,
			null,
			$claim ? function ( $subscriber_id, $reserve ) use ( $storage, $claim, $idempotency_meta, &$remaining, &$left, $until, &$last_marker ) {
				// Remove the destination durably before calling it. Only an
				// explicit refusal permits another attempt. A crash, exception
				// or lost lease must never replay an ambiguous external send.
				$next_remaining = $remaining;
				if ( $reserve ) {
					if ( ! is_string( $subscriber_id ) || ! isset( $next_remaining[ $subscriber_id ] ) || ! is_int( $next_remaining[ $subscriber_id ] ) || $next_remaining[ $subscriber_id ] < 1 ) {
						return false;
					}
					$attempts_left = $next_remaining[ $subscriber_id ] - 1;
					unset( $next_remaining[ $subscriber_id ] );
				} else {
					$attempts_left = ( is_string( $subscriber_id ) && isset( $left[ $subscriber_id ] ) ) ? (int) $left[ $subscriber_id ] : 0;
					unset( $left[ $subscriber_id ] );
					if ( $attempts_left > 0 ) {
						$next_remaining[ $subscriber_id ] = $attempts_left;
					} else {
						return true;
					}
				}
				$this->persist_receipts_v2( $storage, $claim, $idempotency_meta, $until, $next_remaining, $last_marker );
				if ( $reserve ) {
					$left[ $subscriber_id ] = $attempts_left;
				}
				$remaining = $next_remaining;
				return true;
			} : null
		);
	}

	/**
	 * Persist a bounded v2 receipt marker with pre- and post-save fencing.
	 *
	 * Residual race bound: the unprotected window is between the successful
	 * pre-save claim renew plus expected-marker check and the post-save claim
	 * renew (normally milliseconds). It only triggers if the 300s claim lease
	 * expires inside that window (a >300s stall or equivalent clock skew) AND
	 * a duplicate callback acquires the claim AND interleaves its marker save.
	 * Consequences are bounded to this single target/occurrence: either the
	 * stale save overwrites the replacement marker (resurrecting `remaining`
	 * for a possible re-dispatch with the same stable event ID, where
	 * destination event-ID deduplication is the backstop), or both workers
	 * fail fencing and that target is marked reserved without being sent. The
	 * stale worker itself never sends after losing the lease because post-save
	 * renew failure throws before the subscriber is called.
	 *
	 * No schema change is made here: unifying claim and receipts into one
	 * conditional-UPDATE row (or a wp_options CAS receipts row) is a
	 * source-of-truth migration from order meta (v1/v2/pending markers across
	 * HPOS and postmeta) needing orphan cleanup, order-deletion handling,
	 * mixed-version safety during plugin updates, and an upgrade smoke test —
	 * a separate change, not a drive-by.
	 *
	 * @param object             $storage          Isolated order metadata handle.
	 * @param OrderDeliveryClaim $claim            Active delivery claim.
	 * @param string             $idempotency_meta Lifecycle marker meta key.
	 * @param int                $until            Expiry Unix timestamp.
	 * @param array<string,int>  $remaining        Remaining attempts per target.
	 * @param string             $last_marker      Last expected marker value, updated on success.
	 * @return void
	 * @throws \RuntimeException When encoding, lease renewal, or marker fencing fails.
	 */
	private function persist_receipts_v2( $storage, OrderDeliveryClaim $claim, $idempotency_meta, $until, array $remaining, &$last_marker ) {
		$json = wp_json_encode(
			array(
				'until'     => $until,
				'remaining' => $remaining,
			)
		);
		if ( ! is_string( $json ) || ! $claim->renew() ) {
			throw new \RuntimeException( 'Unable to reserve delivery.' );
		}
		if ( method_exists( $storage, 'read_meta_data' ) ) {
			$storage->read_meta_data( true );
		}
		if ( (string) $storage->get_meta( $idempotency_meta ) !== $last_marker ) {
			throw new \RuntimeException( 'Unable to reserve delivery.' );
		}
		$encoded = 'receipts:v2:' . $json;
		$storage->update_meta_data( $idempotency_meta, $encoded );
		$this->save_tracking_meta( $storage );
		if ( method_exists( $storage, 'read_meta_data' ) ) {
			$storage->read_meta_data( true );
		}
		if ( $encoded !== (string) $storage->get_meta( $idempotency_meta ) || ! $claim->renew() ) {
			throw new \RuntimeException( 'Unable to verify delivery reservation.' );
		}
		$last_marker = $encoded;
	}

	/**
	 * Stable ID for a unique WooCommerce lifecycle occurrence.
	 *
	 * Duplicate callbacks may race before a tracking marker is saved. The same
	 * ID lets supported destinations deduplicate that occurrence independently.
	 *
	 * @param object $order      WooCommerce order.
	 * @param string $event_name Canonical event name.
	 * @param int    $refund_id  Refund id, when applicable.
	 * @return string
	 */
	private static function order_event_id( $order, $event_name, $refund_id = 0 ) {
		return Event::stable_id(
			wp_salt( 'auth' ) . '|site:' . get_current_blog_id(),
			'woocommerce:' . (int) $order->get_id() . ':' . $event_name . ':' . (int) $refund_id
		);
	}

	/**
	 * Denied consent categories for an order, failing closed with no snapshot.
	 *
	 * Orders that never went through checkout snapshotting (admin-created,
	 * API, subscription renewal, imported, pre-plugin) have no consent
	 * evidence. In Require/Cookieless mode missing metadata returns null so
	 * EventBus and destinations fail closed; only Off mode tracks them.
	 *
	 * @param object $order WC_Order instance.
	 * @return string[]|null
	 */
	private function snapshot_denied_categories( $order ) {
		$denied = $order->get_meta( self::ORDER_DENIED_CONSENT_META );
		// A legacy checkout tracking timestamp alone is not evidence of consent.
		if ( ! is_array( $denied ) ) {
			return null;
		}

		return $denied;
	}

	/**
	 * Persist tracking metadata without saving unrelated order properties.
	 *
	 * @param object $order WooCommerce order instance.
	 * @return void
	 */
	private function save_tracking_meta( $order ) {
		if ( method_exists( $order, 'save_meta_data' ) ) {
			$order->save_meta_data();
		} else {
			$order->save();
		}
	}

	/**
	 * Build standard order properties for commerce events.
	 *
	 * @param object $order WC_Order instance.
	 * @return array<string,mixed>
	 */
	private function order_properties( $order ) {
		$total = (float) $order->get_total();

		$properties = array(
			'order_id'   => (int) $order->get_id(),
			'value'      => $total,
			'revenue'    => $total,
			'currency'   => (string) $order->get_currency(),
			'item_count' => (int) $order->get_item_count(),
		);

		if ( method_exists( $order, 'get_shipping_total' ) ) {
			$properties['shipping'] = (float) $order->get_shipping_total();
		}

		if ( method_exists( $order, 'get_total_tax' ) ) {
			$properties['tax'] = (float) $order->get_total_tax();
		}

		if ( method_exists( $order, 'get_discount_total' ) ) {
			$properties['discount'] = (float) $order->get_discount_total();
		}

		if ( method_exists( $order, 'get_coupon_codes' ) ) {
			$coupons = array_filter( array_map( 'strval', (array) $order->get_coupon_codes() ) );
			if ( ! empty( $coupons ) ) {
				$properties['coupon'] = implode( ', ', $coupons );
			}
		}

		if ( method_exists( $order, 'get_items' ) ) {
			$products = array();
			foreach ( (array) $order->get_items() as $item ) {
				if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) ) {
					continue;
				}
				$pid      = (int) $item->get_product_id();
				$qty      = method_exists( $item, 'get_quantity' ) ? max( 1, (int) $item->get_quantity() ) : 1;
				$line_tot = method_exists( $item, 'get_total' ) ? (float) $item->get_total() : 0.0;
				$product  = method_exists( $item, 'get_product' ) ? $item->get_product() : null;

				$entry = array(
					'product_id' => $pid,
					'name'       => method_exists( $item, 'get_name' ) ? (string) $item->get_name() : '',
					'quantity'   => $qty,
					'price'      => round( $line_tot / $qty, 2 ),
				);

				if ( method_exists( $item, 'get_variation_id' ) && (int) $item->get_variation_id() > 0 ) {
					$entry['variation_id'] = (int) $item->get_variation_id();
				}

				if ( $product && method_exists( $product, 'get_sku' ) ) {
					$sku = (string) $product->get_sku();
					if ( '' !== $sku ) {
						$entry['sku'] = $sku;
					}
				}

				$category = $this->primary_category( $pid );
				if ( '' !== $category ) {
					$entry['category'] = $category;
				}

				$products[] = $entry;
			}
			if ( ! empty( $products ) ) {
				$properties['products'] = $products;
			}
		}

		return $properties;
	}

	/**
	 * Build normalized properties for a product object.
	 *
	 * @param object $product WC_Product instance.
	 * @return array<string,mixed>
	 */
	private function product_properties( $product ) {
		$product_id = (int) $product->get_id();
		$properties = array(
			'product_id' => $product_id,
			'name'       => (string) $product->get_name(),
			'price'      => (float) $product->get_price(),
			'currency'   => get_woocommerce_currency(),
		);

		if ( method_exists( $product, 'get_sku' ) ) {
			$sku = (string) $product->get_sku();
			if ( '' !== $sku ) {
				$properties['sku'] = $sku;
			}
		}

		$category = $this->primary_category( $product_id );
		if ( '' !== $category ) {
			$properties['category'] = $category;
		}

		return $properties;
	}

	/**
	 * Primary product category name, or '' if unavailable.
	 *
	 * @param int $product_id Product id.
	 * @return string
	 */
	private function primary_category( $product_id ) {
		if ( $product_id <= 0 || ! function_exists( 'get_the_terms' ) ) {
			return '';
		}

		$terms = get_the_terms( $product_id, 'product_cat' );
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return '';
		}

		$first = reset( $terms );
		return ( is_object( $first ) && isset( $first->name ) ) ? (string) $first->name : '';
	}
}
