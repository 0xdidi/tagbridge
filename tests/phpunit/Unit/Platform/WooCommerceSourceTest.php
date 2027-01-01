<?php
/**
 * Tests for the WooCommerce Event Source (idempotency, privacy snapshots, admin-safe completion).
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Platform;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Events\EventBus;
use Tagbridge\Platform\Events\Sources\WooCommerceSource;
use Tagbridge\Platform\Events\Sources\OrderDeliveryClaim;
use Tagbridge\Platform\Modules\EventSubscriberInterface;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

#[CoversClass( WooCommerceSource::class )]
final class WooCommerceSourceTest extends TestCase {

	/**
	 * Previously registered database connection.
	 *
	 * @var object|null
	 */
	private $original_db;

	/**
	 * Shared in-memory claim table: actual SQL is also exercised in the
	 * disposable database integration test.
	 *
	 * @return object
	 */
	private function claim_db() {
		return new class() {
			/**
			 * Site options table.
			 *
			 * @var string
			 */
			public $options = 'wp_options';

			/**
			 * Synthetic persistent claims.
			 *
			 * @var array
			 */
			public $rows = array();

			/**
			 * Simulate release between the insert and expiry check.
			 *
			 * @var bool
			 */
			public $release_during_cas = false;

			public function prepare( $sql, ...$params ) {
				return array( $sql, $params );
			}

			public function query( $prepared ) {
				list( $sql, $params ) = $prepared;
				if ( str_starts_with( $sql, 'INSERT IGNORE ' ) ) {
					list( $key, $token ) = $params;
					if ( isset( $this->rows[ $key ] ) ) {
						return 0;
					}
					$this->rows[ $key ] = $token;
					return 1;
				}
				if ( str_starts_with( $sql, 'UPDATE ' ) ) {
					list( $token, $key, $now ) = $params;
					if ( is_string( $now ) ) {
						if ( ( $this->rows[ $key ] ?? null ) !== $now ) {
							return 0;
						}
						if ( isset( $params[3] ) && (int) $this->rows[ $key ] <= $params[3] ) {
							return 0;
						}
						$this->rows[ $key ] = $token;
						return 1;
					}
					if ( $this->release_during_cas ) {
						unset( $this->rows[ $key ] );
						$this->release_during_cas = false;
					}
					if ( isset( $this->rows[ $key ] ) && (int) $this->rows[ $key ] <= $now ) {
						$this->rows[ $key ] = $token;
						return 1;
					}
					return 0;
				}
				list( $key, $token ) = $params;
				if ( ( $this->rows[ $key ] ?? null ) === $token ) {
					unset( $this->rows[ $key ] );
					return 1;
				}
				return 0;
			}
		};
	}

	protected function setUp(): void {
		parent::setUp();
		$this->original_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $this->claim_db(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Unit test database double.
		Monkey\setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Functions\when( 'wp_salt' )->justReturn( 'test-site-secret' );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
	}

	protected function tearDown(): void {
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Monkey\tearDown();
		$GLOBALS['wpdb'] = $this->original_db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Unit test database double.
		parent::tearDown();
	}

	/**
	 * Create a fake HPOS-style order object.
	 *
	 * @param int                 $id          Order id.
	 * @param int                 $customer_id Customer user id.
	 * @param float               $total       Order total.
	 * @param array<string,mixed> $meta        Initial meta values.
	 * @return object
	 */
	private function make_order( $id, $customer_id = 0, $total = 49.50, array $meta = array() ) {
		return new class( $id, $customer_id, $total, $meta ) {
			/**
			 * Order id.
			 *
			 * @var int
			 */
			private $id;

			/**
			 * Customer user id.
			 *
			 * @var int
			 */
			private $customer_id;

			/**
			 * Order total.
			 *
			 * @var float
			 */
			private $total;

			/**
			 * Order metadata map.
			 *
			 * @var array<string,mixed>
			 */
			public $meta;

			/**
			 * Number of save() calls.
			 *
			 * @var int
			 */
			public $saves = 0;

			/**
			 * Simulate a lost metadata write.
			 *
			 * @var bool
			 */
			public $drop_write = false;

			/**
			 * Simulate a failing order property read.
			 *
			 * @var bool
			 */
			public $fail_total = false;

			/**
			 * Shared persisted metadata for independent instances.
			 *
			 * @var array|null
			 */
			public $shared_meta = null;

			/**
			 * Optional callback invoked after persisting metadata in save().
			 *
			 * @var callable|null
			 */
			public $on_save = null;

			public function read_meta_data( $force = false ) {
				if ( $force && is_array( $this->shared_meta ) ) {
					$this->meta = $this->shared_meta; }
			}

			public function __construct( $id, $customer_id, $total, array $meta ) {
				$this->id          = $id;
				$this->customer_id = $customer_id;
				$this->total       = $total;
				$this->meta        = $meta;
			}

			public function get_id() {
				return $this->id;
			}

			public function get_customer_id() {
				return $this->customer_id;
			}

			public function get_total() {
				if ( $this->fail_total ) {
					throw new \RuntimeException( 'Synthetic order property failure' );
				}
				return $this->total;
			}

			public function get_currency() {
				return 'USD';
			}

			public function get_item_count() {
				return 2;
			}

			public function get_meta( $key ) {
				return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
			}

			public function update_meta_data( $key, $value ) {
				$this->meta[ $key ] = $value;
			}

			public function delete_meta_data( $key ) {
				unset( $this->meta[ $key ] );
			}

			public function save() {
				++$this->saves;
				if ( $this->drop_write ) {
					return;
				}
				if ( is_array( $this->shared_meta ) ) {
					$this->shared_meta = $this->meta; }
				if ( is_callable( $this->on_save ) ) {
					( $this->on_save )( $this );
				}
			}
		};
	}

	/**
	 * Create a subscriber collecting dispatched Event objects.
	 *
	 * @param string $consent_category Consent category.
	 * @param array  $log              Reference array receiving events.
	 * @return EventSubscriberInterface
	 */
	private function make_collector( $consent_category, array &$log ) {
		return new class( $consent_category, $log ) implements EventSubscriberInterface {
			/**
			 * Consent category.
			 *
			 * @var string
			 */
			private $category;

			/**
			 * Collected events log.
			 *
			 * @var array<int,Event>
			 */
			private $log;

			public function __construct( $category, array &$log ) {
				$this->category = $category;
				$this->log      = &$log;
			}

			public function id() {
				return 'collector_' . $this->category;
			}

			public function label() {
				return 'Collector';
			}

			public function description() {
				return '';
			}

			public function icon() {
				return 'dashicons-yes';
			}

			public function category() {
				return 'analytics';
			}

			public function consent_category() {
				return $this->category;
			}

			public function boot() {}

			public function handle_event( Event $event ) {
				$this->log[] = $event;
			}
		};
	}

	public function test_order_completed_is_idempotent_across_repeated_status_transitions() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( true );

		$order = $this->make_order( 101, 0, 120.00 );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );

		$source = new WooCommerceSource( $bus );
		$order->update_meta_data( WooCommerceSource::ORDER_COMPLETED_TRACKED_META, 'pending:' . time() );
		$source->on_order_completed( 101 );
		$this->assertCount( 0, $events );
		$order->update_meta_data( WooCommerceSource::ORDER_COMPLETED_TRACKED_META, 'pending:1' );
		$source->on_order_completed( 101 );
		$source->on_order_completed( 101 );

		$this->assertCount( 1, $events );
		$this->assertSame( Schema::ORDER_COMPLETED, $events[0]->name() );
		// The database claim is independent of order meta; one receipt write.
		$this->assertSame( 1, $order->saves );
		$this->assertNotSame( '', $order->get_meta( WooCommerceSource::ORDER_COMPLETED_TRACKED_META ) );
	}

	public function test_checkout_persists_privacy_snapshot_and_module_meta() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'   => Policy::CONSENT_REQUIRE,
					'excluded_roles' => array( 'administrator' ),
					'respect_dnt'    => false,
				),
			)
		);

		$buyer = (object) array(
			'ID'    => 12,
			'roles' => array( 'administrator' ),
		);
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( $buyer );
		Functions\when( 'get_userdata' )->justReturn( $buyer );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->alias(
			function ( $category ) {
				return ConsentCategory::MARKETING !== $category;
			}
		);

		Filters\expectApplied( 'tagbridge_order_checkout_meta' )->never();

		$order = $this->make_order( 201, 12, 75.00 );

		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );

		$source = new WooCommerceSource( $bus );
		$source->on_checkout( 201, array(), $order );

		$this->assertCount( 0, $events );
		$this->assertSame( '1', $order->get_meta( WooCommerceSource::ORDER_EXCLUDED_META ) );
		$this->assertSame( array( ConsentCategory::MARKETING ), $order->get_meta( WooCommerceSource::ORDER_DENIED_CONSENT_META ) );
		$this->assertSame( '', $order->get_meta( '_tagbridge_distinct_id' ) );
		$this->assertNotSame( '', $order->get_meta( WooCommerceSource::ORDER_CHECKOUT_TRACKED_META ) );
	}

	public function test_admin_completing_customer_order_tracks_customer_while_excluded_buyer_stays_excluded() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'   => Policy::CONSENT_OFF,
					'excluded_roles' => array( 'administrator' ),
					'respect_dnt'    => false,
				),
			)
		);

		$admin_user    = (object) array(
			'ID'    => 1,
			'roles' => array( 'administrator' ),
		);
		$customer_user = (object) array(
			'ID'    => 55,
			'roles' => array( 'customer' ),
		);

		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( $admin_user );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( true );
		Functions\when( 'get_userdata' )->alias(
			function ( $user_id ) use ( $admin_user, $customer_user ) {
				return 55 === (int) $user_id ? $customer_user : $admin_user;
			}
		);

		$customer_order = $this->make_order( 301, 55, 89.00 );
		$excluded_order = $this->make_order( 302, 0, 15.00, array( WooCommerceSource::ORDER_EXCLUDED_META => '1' ) );

		Functions\when( 'wc_get_order' )->alias(
			function ( $order_id ) use ( $customer_order, $excluded_order ) {
				return 301 === (int) $order_id ? $customer_order : $excluded_order;
			}
		);

		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );

		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 301 );
		$source->on_order_completed( 302 );

		$this->assertCount( 1, $events );
		$this->assertSame( 301, $events[0]->context( 'order_id' ) );
	}

	public function test_paid_status_triggers_order_completed_once_with_enriched_properties() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( true );
		Functions\when( 'get_the_terms' )->justReturn( array( (object) array( 'name' => 'Apparel' ) ) );

		$rich_order = new class() {
			/**
			 * Order metadata.
			 *
			 * @var array<string,mixed>
			 */
			public $meta = array();

			public function get_id() {
				return 401;
			}

			public function get_customer_id() {
				return 0;
			}

			public function get_total() {
				return 115.00;
			}

			public function get_currency() {
				return 'EUR';
			}

			public function get_item_count() {
				return 2;
			}

			public function get_shipping_total() {
				return 10.00;
			}

			public function get_total_tax() {
				return 15.00;
			}

			public function get_discount_total() {
				return 10.00;
			}

			public function get_coupon_codes() {
				return array( 'SAVE10' );
			}

			public function get_items() {
				return array(
					new class() {
						public function get_product_id() {
							return 12;
						}

						public function get_name() {
							return 'Hoodie';
						}

						public function get_quantity() {
							return 2;
						}

						public function get_total() {
							return 100.00;
						}

						public function get_product() {
							return new class() {
								public function get_sku() {
									return 'HD-01';
								}
							};
						}
					},
				);
			}

			public function get_meta( $key ) {
				return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
			}

			public function update_meta_data( $key, $value ) {
				$this->meta[ $key ] = $value;
			}

			public function delete_meta_data( $key ) {
				unset( $this->meta[ $key ] );
			}

			public function save() {
			}
		};

		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );

		$source = new WooCommerceSource( $bus );
		$source->on_order_status_changed( 401, 'checkout-draft', 'pending', $rich_order );
		$source->on_order_status_changed( 401, 'pending', 'processing', $rich_order );
		$source->on_order_status_changed( 401, 'processing', 'completed', $rich_order );

		$this->assertCount( 1, $events );
		$props = $events[0]->properties();
		$this->assertSame( 115.0, $props['value'] );
		$this->assertSame( 115.0, $props['revenue'] );
		$this->assertSame( 10.0, $props['shipping'] );
		$this->assertSame( 15.0, $props['tax'] );
		$this->assertSame( 10.0, $props['discount'] );
		$this->assertSame( 'SAVE10', $props['coupon'] );
		$this->assertCount( 1, $props['products'] );
		$this->assertSame( 'HD-01', $props['products'][0]['sku'] );
		$this->assertSame( 'Apparel', $props['products'][0]['category'] );
		$this->assertSame( 50.0, $props['products'][0]['price'] );
	}

	public function test_refund_cancelled_and_failed_lifecycle_events_respect_idempotency() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( true );

		$order  = $this->make_order( 501, 0, 75.00 );
		$refund = new class() {
			public function get_amount() {
				return 25.00;
			}
		};

		Functions\when( 'wc_get_order' )->alias(
			static function ( $id ) use ( $order, $refund ) {
				return 901 === (int) $id ? $refund : $order;
			}
		);

		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );

		$source = new WooCommerceSource( $bus );
		$source->on_order_refunded( 501, 901 );
		$source->on_order_refunded( 501, 901 );
		$source->on_order_cancelled( 501, $order );
		$source->on_order_cancelled( 501, $order );
		$source->on_payment_failed( 501, $order );

		$this->assertCount( 3, $events );
		$this->assertSame( Schema::ORDER_REFUNDED, $events[0]->name() );
		$this->assertSame( 25.0, $events[0]->properties()['refund_amount'] );
		$this->assertSame( Schema::ORDER_CANCELLED, $events[1]->name() );
		$this->assertSame( Schema::PAYMENT_FAILED, $events[2]->name() );
	}

	public function test_checkout_records_empty_consent_snapshot_and_delayed_event_uses_it() {
		Functions\when( 'get_option' )->justReturn(
			array( 'global' => array( 'consent_mode' => Policy::CONSENT_REQUIRE ) )
		);
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( true );

		$order  = $this->make_order( 601 );
		$legacy = $this->make_order( 602 );
		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		$source = new WooCommerceSource( $bus );

		$source->on_store_api_checkout( $order );
		$this->assertSame( array(), $order->get_meta( WooCommerceSource::ORDER_DENIED_CONSENT_META ) );

		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( false );
		$source->on_order_completed( 601, $order );
		$source->on_order_completed( 602, $legacy );

		$this->assertCount( 2, $events );
		$this->assertSame( Schema::CHECKOUT_STARTED, $events[0]->name() );
		$this->assertSame( Schema::ORDER_COMPLETED, $events[1]->name() );
		$this->assertSame( 601, $events[1]->context( 'order_id' ) );
	}

	public function test_duplicate_order_callbacks_share_an_id_but_distinct_orders_and_event_types_do_not() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		$order_a = $this->make_order( 701 );
		$order_b = $this->make_order( 701 );
		$order_c = $this->make_order( 702 );
		$events  = array();
		$bus     = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		$source = new WooCommerceSource( $bus );

		// Independent copies simulate two requests reading before either saves.
		$source->on_order_completed( 701, $order_a );
		$source->on_order_completed( 701, $order_b );
		$source->on_order_completed( 702, $order_c );
		$source->on_order_cancelled( 701, $order_a );

		$this->assertCount( 4, $events );
		$this->assertSame( $events[0]->id(), $events[1]->id() );
		$this->assertNotSame( $events[0]->id(), $events[2]->id() );
		$this->assertNotSame( $events[0]->id(), $events[3]->id() );

		Functions\when( 'get_current_blog_id' )->justReturn( 2 );
		$source->on_order_completed( 701, $this->make_order( 701 ) );
		$this->assertNotSame( $events[0]->id(), $events[4]->id() );
	}

	public function test_order_without_consent_snapshot_is_not_assumed_consented_in_require_mode() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'   => Policy::CONSENT_REQUIRE,
					'excluded_roles' => array(),
					'respect_dnt'    => false,
				),
			)
		);
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( true );

		// Admin/API/pre-plugin order: no checkout snapshot meta at all.
		$order = $this->make_order( 601, 0, 60.00 );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );

		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 601 );
		$order->update_meta_data( WooCommerceSource::ORDER_CHECKOUT_TRACKED_META, '100' );
		$source->on_order_completed( 601, $order );

		$this->assertCount( 0, $events );
		// Not marked tracked: a later retry (e.g. mode change) can still send.
		$this->assertSame( '', $order->get_meta( WooCommerceSource::ORDER_COMPLETED_TRACKED_META ) );
	}

	public function test_denied_delivery_is_not_marked_tracked_and_can_retry() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'   => Policy::CONSENT_REQUIRE,
					'excluded_roles' => array(),
					'respect_dnt'    => false,
				),
			)
		);
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( false );

		$order = $this->make_order(
			602,
			0,
			60.00,
			array(
				WooCommerceSource::ORDER_CONSENT_SNAPSHOT_META => '1',
				WooCommerceSource::ORDER_DENIED_CONSENT_META   => array( ConsentCategory::STATISTICS ),
			)
		);
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );

		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 602 );
		$this->assertCount( 0, $events );
		$this->assertSame( '', $order->get_meta( WooCommerceSource::ORDER_COMPLETED_TRACKED_META ) );
	}

	public function test_fresh_pending_claim_blocks_duplicate_dispatch() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( true );

		$order = $this->make_order(
			603,
			0,
			60.00,
			array( WooCommerceSource::ORDER_COMPLETED_TRACKED_META => 'pending:' . time() )
		);
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );

		( new WooCommerceSource( $bus ) )->on_order_completed( 603 );
		$this->assertCount( 0, $events );
	}

	public function test_stale_claim_retries_with_stable_occurrence_id() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$order = $this->make_order( 604, 0, 60.00, array( WooCommerceSource::ORDER_COMPLETED_TRACKED_META => 'pending:1' ) );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		$bus    = new EventBus();
		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 604 );
		$this->assertSame( 0, $order->saves );
		$events = array();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		$source->on_order_completed( 604 );
		$this->assertCount( 1, $events );
		$first_id = $events[0]->id();
		$order->delete_meta_data( WooCommerceSource::ORDER_COMPLETED_TRACKED_META );
		$source->on_order_completed( 604 );
		$this->assertSame( $first_id, $events[1]->id() );
	}

	public function test_preparation_failure_releases_pending_claim() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$order             = $this->make_order( 605 );
		$order->fail_total = true;
		Functions\when( 'wc_get_order' )->justReturn( $order );
		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 605 );
		$this->assertCount( 0, $events );
		$this->assertSame( '', $order->get_meta( WooCommerceSource::ORDER_COMPLETED_TRACKED_META ) );
		$order->fail_total = false;
		$source->on_order_completed( 605 );
		$this->assertCount( 1, $events );
	}
	public function test_independent_stale_order_instances_do_not_duplicate_completed_delivery() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$shared           = array();
		$one              = $this->make_order( 607 );
		$two              = $this->make_order( 607 );
		$one->shared_meta = &$shared;
		$two->shared_meta = &$shared;
		$order            = $one;
		Functions\when( 'wc_get_order' )->alias(
			static function () use ( &$order ) {
				return $order;
			}
		);
		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 607 );
		$order = $two;
		$source->on_order_completed( 607 );
		$this->assertCount( 1, $events );
	}

	public function test_keyed_lifecycle_callback_waits_for_claim_owner_and_retries_after_release() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$order  = $this->make_order( 608 );
		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		$source = new WooCommerceSource( $bus );
		$claim  = OrderDeliveryClaim::acquire( 608, WooCommerceSource::ORDER_COMPLETED_TRACKED_META, $GLOBALS['wpdb'] );
		$this->assertNotNull( $claim );
		$source->on_order_completed( 608, $order );
		$this->assertCount( 0, $events );
		$claim->release();
		$source->on_order_completed( 608, $order );
		$this->assertCount( 1, $events );
		$this->assertSame( array(), $GLOBALS['wpdb']->rows );
	}

	public function test_expired_claim_can_be_replaced_and_old_release_cannot_remove_it() {
		$db  = $GLOBALS['wpdb'];
		$one = OrderDeliveryClaim::acquire( 609, 'completed', $db );
		$this->assertNotNull( $one );
		$this->assertNull( OrderDeliveryClaim::acquire( 609, 'completed', $db ) );
		$key              = array_key_first( $db->rows );
		$db->rows[ $key ] = '1:' . explode( ':', $db->rows[ $key ] )[1];
		$two              = OrderDeliveryClaim::acquire( 609, 'completed', $db );
		$this->assertNotNull( $two );
		$this->assertFalse( $one->renew() );
		$one->release();
		$this->assertNull( OrderDeliveryClaim::acquire( 609, 'completed', $db ) );
		$two->release();
		$this->assertSame( array(), $db->rows );
	}

	public function test_a_failed_subscriber_can_retry_without_replaying_a_successful_subscriber() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$order = $this->make_order( 711 );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		$accepted = array();
		$attempts = 0;
		$bus      = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $accepted ) );
		$provider = $this->createMock( EventSubscriberInterface::class );
		$provider->method( 'id' )->willReturn( 'retry-provider' );
		$provider->method( 'consent_category' )->willReturn( ConsentCategory::STATISTICS );
		$provider->method( 'handle_event' )->willReturnCallback(
			static function () use ( &$attempts ) {
				++$attempts;
				return $attempts > 1;
			}
		);
		$bus->subscribe( $provider );
		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 711 );
		$source->on_order_completed( 711 );
		$source->on_order_completed( 711 );
		$this->assertSame( 2, $attempts );
		$this->assertCount( 1, $accepted );
	}

	public function test_claim_retries_insert_if_previous_owner_releases_during_expiry_check() {
		$db    = $GLOBALS['wpdb'];
		$first = OrderDeliveryClaim::acquire( 712, 'completed', $db );
		$this->assertNotNull( $first );
		$db->release_during_cas = true;
		$next                   = OrderDeliveryClaim::acquire( 712, 'completed', $db );
		$this->assertNotNull( $next );
		$first->release();
		$this->assertNull( OrderDeliveryClaim::acquire( 712, 'completed', $db ) );
		$next->release();
	}

	public function test_lost_reservation_never_sends_or_escapes_and_can_retry() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$order              = $this->make_order( 807 );
		$order->shared_meta = array();
		$order->drop_write  = true;
		$events             = array();
		$bus                = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 807, $order );
		$this->assertCount( 0, $events );
		$this->assertSame( array(), $GLOBALS['wpdb']->rows );
		$order->drop_write = false;
		$source->on_order_completed( 807, $order );
		$source->on_order_completed( 807, $order );
		$this->assertCount( 1, $events );
	}

	public function test_refusals_are_bounded_and_late_subscribers_do_not_receive_old_sales() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$order    = $this->make_order( 808 );
		$bus      = new EventBus();
		$provider = $this->createMock( EventSubscriberInterface::class );
		$provider->method( 'id' )->willReturn( 'refusal' );
		$provider->method( 'consent_category' )->willReturn( ConsentCategory::STATISTICS );
		$provider->expects( $this->exactly( 3 ) )->method( 'handle_event' )->willReturn( false );
		$bus->subscribe( $provider );
		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 808, $order );
		$events = array();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		for ( $i = 0; $i < 5; ++$i ) {
			$source->on_order_completed( 808, $order );
		}
		$this->assertCount( 0, $events );
	}

	public function test_malformed_receipts_cannot_reopen_an_order() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$order  = $this->make_order( 809 );
		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		$source = new WooCommerceSource( $bus );
		foreach ( array( 'receipts:', 'receipts:{"0":"other"}', 'receipts:v2:{"until":1,"remaining":[]}' ) as $marker ) {
			$order->update_meta_data( WooCommerceSource::ORDER_COMPLETED_TRACKED_META, $marker );
			$source->on_order_completed( 809, $order );
		}
		$this->assertCount( 0, $events );
	}

	public function test_mid_dispatch_subscriber_fails_safe_without_warning() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$order  = $this->make_order( 810 );
		$events = array();
		$late   = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		$late_subscriber = $this->make_collector( ConsentCategory::MARKETING, $late );
		Filters\expectApplied( 'tagbridge_event' )->andReturnUsing(
			static function ( $event ) use ( $bus, $late_subscriber ) {
				$bus->subscribe( $late_subscriber );
				return $event;
			}
		);
		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 810, $order );
		$this->assertCount( 1, $events );
		$this->assertCount( 0, $late );
	}

	public function test_two_subscribers_refusing_keep_independent_retry_counts() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$order  = $this->make_order( 811 );
		$bus    = new EventBus();
		$calls  = array(
			'sub_a' => 0,
			'sub_b' => 0,
		);
		$accept = array(
			'sub_a' => false,
			'sub_b' => false,
		);
		foreach ( array( 'sub_a', 'sub_b' ) as $id ) {
			$sub = $this->createMock( EventSubscriberInterface::class );
			$sub->method( 'id' )->willReturn( $id );
			$sub->method( 'consent_category' )->willReturn( ConsentCategory::STATISTICS );
			$sub->method( 'handle_event' )->willReturnCallback(
				static function () use ( &$calls, &$accept, $id ) {
					++$calls[ $id ];
					return $accept[ $id ];
				}
			);
			$bus->subscribe( $sub );
		}
		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 811, $order );
		$state = json_decode( substr( (string) $order->get_meta( WooCommerceSource::ORDER_COMPLETED_TRACKED_META ), 12 ), true );
		$this->assertSame(
			array(
				'sub_a' => 2,
				'sub_b' => 2,
			),
			$state['remaining']
		);
		$accept['sub_b'] = true;
		$source->on_order_completed( 811, $order );
		$state = json_decode( substr( (string) $order->get_meta( WooCommerceSource::ORDER_COMPLETED_TRACKED_META ), 12 ), true );
		$this->assertSame( array( 'sub_a' => 1 ), $state['remaining'] );
		$source->on_order_completed( 811, $order );
		$source->on_order_completed( 811, $order );
		$this->assertSame(
			array(
				'sub_a' => 3,
				'sub_b' => 2,
			),
			$calls
		);
	}

	public function test_malformed_v2_receipts_fail_closed() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$order  = $this->make_order( 812 );
		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		$source = new WooCommerceSource( $bus );
		$future = time() + 3600;
		$bad    = array(
			'receipts:v2:"str"',
			'receipts:v2:123',
			'receipts:v2:{"until":' . $future . ',"remaining":{"unknown":2}}',
			'receipts:v2:{"until":' . $future . ',"remaining":[2]}',
			'receipts:v2:{"until":' . $future . ',"remaining":{"collector_statistics":2,"unknown":1}}',
		);
		foreach ( $bad as $marker ) {
			$order->update_meta_data( WooCommerceSource::ORDER_COMPLETED_TRACKED_META, $marker );
			$source->on_order_completed( 812, $order );
		}
		$this->assertCount( 0, $events );
	}

	public function test_legacy_v1_fully_receipted_marker_rewrites_to_v2() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$order = $this->make_order(
			813,
			0,
			49.50,
			array( WooCommerceSource::ORDER_COMPLETED_TRACKED_META => 'receipts:["collector_statistics"]' )
		);
		$stats = array();
		$bus   = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $stats ) );
		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 813, $order );
		$marker = (string) $order->get_meta( WooCommerceSource::ORDER_COMPLETED_TRACKED_META );
		$this->assertCount( 0, $stats );
		$this->assertStringStartsWith( 'receipts:v2:', $marker );
		$state = json_decode( substr( $marker, 12 ), true );
		$this->assertIsInt( $state['until'] );
		$this->assertGreaterThan( time(), $state['until'] );
		$this->assertSame( array(), $state['remaining'] );
		$marketing = array();
		$bus->subscribe( $this->make_collector( ConsentCategory::MARKETING, $marketing ) );
		$source->on_order_completed( 813, $order );
		$this->assertCount( 0, $marketing );
	}

	public function test_legacy_v1_marker_older_than_seven_days_refuses_retry() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$order  = new class() {
			/**
			 * Order metadata map.
			 *
			 * @var array<string,mixed>
			 */
			public $meta = array( WooCommerceSource::ORDER_COMPLETED_TRACKED_META => 'receipts:[]' );

			public function get_id() {
				return 814;
			}

			public function get_customer_id() {
				return 0;
			}

			public function get_total() {
				return 49.50;
			}

			public function get_currency() {
				return 'USD';
			}

			public function get_item_count() {
				return 1;
			}

			public function get_date_created() {
				return new \DateTimeImmutable( '-8 days' );
			}

			public function get_meta( $key ) {
				return $this->meta[ $key ] ?? '';
			}

			public function update_meta_data( $key, $value ) {
				$this->meta[ $key ] = $value;
			}

			public function save() {}
		};
		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 814, $order );
		$this->assertCount( 0, $events );
		$this->assertSame( 'receipts:[]', $order->get_meta( WooCommerceSource::ORDER_COMPLETED_TRACKED_META ) );
	}

	public function test_expired_uncontested_claim_cannot_be_renewed() {
		$db    = $GLOBALS['wpdb'];
		$claim = OrderDeliveryClaim::acquire( 815, 'completed', $db );
		$this->assertNotNull( $claim );
		$key              = array_key_first( $db->rows );
		$expired          = '1:expiredtoken';
		$db->rows[ $key ] = $expired;
		$token_prop       = new \ReflectionProperty( OrderDeliveryClaim::class, 'token' );
		$token_prop->setAccessible( true );
		$token_prop->setValue( $claim, $expired );
		$this->assertFalse( $claim->renew() );
		$this->assertSame( $expired, $db->rows[ $key ] );
	}

	public function test_external_marker_overwrite_before_save_aborts_delivery() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$external = 'receipts:v2:{"until":' . ( time() + 3600 ) . ',"remaining":[]}';
		$order    = new class( $external ) {
			/**
			 * External marker written by another worker.
			 *
			 * @var string
			 */
			private $external;

			/**
			 * Number of forced meta reads.
			 *
			 * @var int
			 */
			private $reads = 0;

			/**
			 * Shared persisted metadata.
			 *
			 * @var array<string,mixed>
			 */
			public $shared_meta = array();

			/**
			 * Order metadata map.
			 *
			 * @var array<string,mixed>
			 */
			public $meta = array();

			public function __construct( $external ) {
				$this->external = $external;
			}

			public function read_meta_data( $force = false ) {
				if ( $force ) {
					++$this->reads;
					if ( 2 === $this->reads ) {
						$this->shared_meta[ WooCommerceSource::ORDER_COMPLETED_TRACKED_META ] = $this->external;
					}
					$this->meta = $this->shared_meta;
				}
			}

			public function get_id() {
				return 816;
			}

			public function get_customer_id() {
				return 0;
			}

			public function get_total() {
				return 49.50;
			}

			public function get_currency() {
				return 'USD';
			}

			public function get_item_count() {
				return 1;
			}

			public function get_meta( $key ) {
				return $this->meta[ $key ] ?? '';
			}

			public function update_meta_data( $key, $value ) {
				$this->meta[ $key ] = $value;
			}

			public function save() {
				$this->shared_meta = $this->meta;
			}
		};
		$events   = array();
		$bus      = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );
		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 816, $order );
		$this->assertCount( 0, $events );
		$this->assertSame( $external, $order->shared_meta[ WooCommerceSource::ORDER_COMPLETED_TRACKED_META ] );
	}

	public function test_claim_takeover_during_marker_save_fails_closed() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( true );

		$order              = $this->make_order( 817 );
		$order->shared_meta = array();
		$claim_key          = 'tagbridge_wc_claim_' . hash( 'sha256', 817 . ':' . WooCommerceSource::ORDER_COMPLETED_TRACKED_META );
		$takeover_token     = ( time() + OrderDeliveryClaim::TTL ) . ':replacement';
		$order->on_save     = static function () use ( $claim_key, $takeover_token ) {
			$GLOBALS['wpdb']->rows[ $claim_key ] = $takeover_token;
		};

		$events = array();
		$bus    = new EventBus();
		$bus->subscribe( $this->make_collector( ConsentCategory::STATISTICS, $events ) );

		$source = new WooCommerceSource( $bus );
		$source->on_order_completed( 817, $order );

		$this->assertCount( 0, $events );
		$this->assertSame( 1, $order->saves );
		$this->assertStringStartsWith( 'receipts:v2:', (string) $order->shared_meta[ WooCommerceSource::ORDER_COMPLETED_TRACKED_META ] );
		$this->assertSame( $takeover_token, $GLOBALS['wpdb']->rows[ $claim_key ] );
	}
}
