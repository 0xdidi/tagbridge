<?php
/**
 * Tests for the shared EventBus.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Platform;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Brain\Monkey\Filters;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Events\EventBus;
use Tagbridge\Platform\Modules\EventSubscriberInterface;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

#[CoversClass( EventBus::class )]
final class EventBusTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		GlobalSettings::flush_cache();

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->alias(
			function ( $category ) {
				return ConsentCategory::STATISTICS === $category;
			}
		);
	}

	protected function tearDown(): void {
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build an anonymous EventSubscriberInterface spy.
	 *
	 * @param string   $id               Module id.
	 * @param string   $consent_category Consent category.
	 * @param callable $callback         Handler invoked on event.
	 * @return EventSubscriberInterface
	 */
	private function make_subscriber( $id, $consent_category, callable $callback ) {
		return new class( $id, $consent_category, $callback ) implements EventSubscriberInterface {
			/**
			 * Module id.
			 *
			 * @var string
			 */
			private $id;

			/**
			 * Consent category.
			 *
			 * @var string
			 */
			private $category;

			/**
			 * Event handler callback.
			 *
			 * @var callable
			 */
			private $callback;

			public function __construct( $id, $category, callable $callback ) {
				$this->id       = $id;
				$this->category = $category;
				$this->callback = $callback;
			}

			public function id() {
				return $this->id;
			}

			public function label() {
				return $this->id;
			}

			public function description() {
				return '';
			}

			public function icon() {
				return 'dashicons-admin-generic';
			}

			public function category() {
				return 'analytics';
			}

			public function consent_category() {
				return $this->category;
			}

			public function boot() {}

			public function handle_event( Event $event ) {
				return call_user_func( $this->callback, $event );
			}
		};
	}

	public function test_fans_out_per_consent_category_and_isolates_failures() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'   => Policy::CONSENT_REQUIRE,
					'excluded_roles' => array(),
					'respect_dnt'    => false,
				),
			)
		);

		$received = array();
		$bus      = new EventBus();

		$bus->subscribe(
			$this->make_subscriber(
				'throwing_stats',
				ConsentCategory::STATISTICS,
				function () {
					throw new \RuntimeException( 'Simulated outage' );
				}
			)
		);

		$bus->subscribe(
			$this->make_subscriber(
				'denied_ads',
				ConsentCategory::MARKETING,
				function ( Event $event ) use ( &$received ) {
					$received['denied_ads'] = $event->name();
				}
			)
		);

		$bus->subscribe(
			$this->make_subscriber(
				'healthy_stats',
				ConsentCategory::STATISTICS,
				function ( Event $event ) use ( &$received ) {
					$received['healthy_stats'] = $event->id();
				}
			)
		);

		$event = new Event( 'product_viewed', array( 'product_id' => 99 ), array(), 'evt-abc' );
		$bus->dispatch( $event );

		$this->assertArrayNotHasKey( 'denied_ads', $received );
		$this->assertSame( 'evt-abc', $received['healthy_stats'] );
	}

	public function test_excluded_context_stops_all_subscribers() {
		Functions\when( 'get_option' )->justReturn( array() );

		$called = false;
		$bus    = new EventBus();
		$bus->subscribe(
			$this->make_subscriber(
				'stats',
				ConsentCategory::STATISTICS,
				function () use ( &$called ) {
					$called = true;
				}
			)
		);

		$bus->dispatch( new Event( 'order_completed', array(), array( 'excluded' => true ) ) );

		$this->assertFalse( $called );
	}

	public function test_skip_session_consent_respects_snapshot_denied_categories() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'   => Policy::CONSENT_COOKIELESS,
					'excluded_roles' => array(),
					'respect_dnt'    => false,
				),
			)
		);

		$seen = array();
		$bus  = new EventBus();

		$bus->subscribe(
			$this->make_subscriber(
				'stats',
				ConsentCategory::STATISTICS,
				function ( Event $event ) use ( &$seen ) {
					$seen['stats'] = $event->context( 'cookieless' );
				}
			)
		);

		$bus->subscribe(
			$this->make_subscriber(
				'ads',
				ConsentCategory::MARKETING,
				function ( Event $event ) use ( &$seen ) {
					$seen['ads'] = $event->context( 'cookieless' );
				}
			)
		);

		$event = new Event(
			'order_completed',
			array( 'value' => 50.0 ),
			array(
				'skip_session_consent'      => true,
				'denied_consent_categories' => array( ConsentCategory::MARKETING ),
				'excluded'                  => false,
			)
		);

		$bus->dispatch( $event );

		$this->assertFalse( $seen['stats'] );
		$this->assertArrayNotHasKey( 'ads', $seen );
	}

	public function test_missing_snapshot_is_not_consent_but_empty_snapshot_is() {
		Functions\when( 'get_option' )->justReturn(
			array( 'global' => array( 'consent_mode' => Policy::CONSENT_REQUIRE ) )
		);

		$received = array();
		$bus      = new EventBus();
		$bus->subscribe(
			$this->make_subscriber(
				'stats',
				ConsentCategory::STATISTICS,
				function ( Event $event ) use ( &$received ) {
					$received[] = $event->id();
				}
			)
		);

		$bus->dispatch( new Event( 'order_completed', array(), array( 'skip_session_consent' => true ), 'missing' ) );
		$bus->dispatch(
			new Event(
				'order_completed',
				array(),
				array(
					'skip_session_consent'      => true,
					'denied_consent_categories' => 'invalid',
				),
				'invalid'
			)
		);
		$bus->dispatch(
			new Event(
				'order_completed',
				array(),
				array(
					'skip_session_consent'      => true,
					'denied_consent_categories' => array(),
				),
				'granted'
			)
		);
		$this->assertSame( array( 'granted' ), $received );
	}

	public function test_cookieless_mode_does_not_send_server_events_before_live_consent() {
		Functions\when( 'get_option' )->justReturn(
			array( 'global' => array( 'consent_mode' => Policy::CONSENT_COOKIELESS ) )
		);

		$received = array();
		$bus      = new EventBus();
		$bus->subscribe(
			$this->make_subscriber(
				'ads',
				ConsentCategory::MARKETING,
				function ( Event $event ) use ( &$received ) {
					$received[] = $event->id();
				}
			)
		);

		$bus->dispatch( new Event( 'product_viewed', array(), array(), 'denied' ) );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( true );
		$bus->dispatch( new Event( 'product_viewed', array(), array(), 'granted' ) );

		$this->assertSame( array( 'granted' ), $received );
	}

	public function test_consent_required_blocks_when_no_provider_is_available() {
		Functions\when( 'get_option' )->justReturn(
			array( 'global' => array( 'consent_mode' => Policy::CONSENT_REQUIRE ) )
		);
		Filters\expectApplied( 'tagbridge_consent_api_active' )->andReturn( false );

		$called = false;
		$bus    = new EventBus();
		$bus->subscribe(
			$this->make_subscriber(
				'stats',
				ConsentCategory::STATISTICS,
				function () use ( &$called ) {
					$called = true;
				}
			)
		);

		$bus->dispatch( new Event( 'product_viewed' ) );
		$this->assertFalse( $called );
	}

	public function test_acceptance_counts_only_eligible_subscribers() {
		Functions\when( 'get_option' )->justReturn( array( 'global' => array( 'consent_mode' => Policy::CONSENT_REQUIRE ) ) );
		$bus   = new EventBus();
		$event = new Event( 'product_viewed' );
		$this->assertSame( 0, $bus->dispatch( $event ) );
		$bus->subscribe(
			$this->make_subscriber(
				'rejected',
				ConsentCategory::STATISTICS,
				static function () {
					return false;
				}
			)
		);
		$bus->subscribe(
			$this->make_subscriber(
				'denied',
				ConsentCategory::MARKETING,
				static function () {
					return true;
				}
			)
		);
		$this->assertSame( 0, $bus->dispatch( $event ) );
		$bus->subscribe(
			$this->make_subscriber(
				'accepted',
				ConsentCategory::STATISTICS,
				static function () {
					return true;
				}
			)
		);
		$this->assertSame( 1, $bus->dispatch( $event ) );
	}

	public function test_counts_only_accepted_subscribers() {
		Functions\when( 'get_option' )->justReturn( array() );
		$bus = new EventBus();
		foreach ( array( false, true, null ) as $index => $result ) {
			$bus->subscribe(
				$this->make_subscriber(
					'sub' . $index,
					ConsentCategory::STATISTICS,
					static function () use ( $result ) {
						return $result;
					}
				)
			);
		}
		$this->assertSame( 2, $bus->dispatch( new Event( 'order_completed' ) ) );
	}

	public function test_restore_attempt_exception_is_logged_and_does_not_abort_later_subscribers() {
		Functions\when( 'get_option' )->justReturn( array( 'global' => array( 'consent_mode' => Policy::CONSENT_REQUIRE ) ) );
		$received = array();
		$bus      = new EventBus();
		$bus->subscribe(
			$this->make_subscriber(
				'first',
				ConsentCategory::STATISTICS,
				static function () {
					return false;
				}
			)
		);
		$bus->subscribe(
			$this->make_subscriber(
				'second',
				ConsentCategory::STATISTICS,
				static function ( Event $event ) use ( &$received ) {
					$received[] = $event->id();
					return true;
				}
			)
		);
		$accepted = $bus->dispatch(
			new Event( 'order_completed', array(), array(), 'evt-restore' ),
			array(),
			null,
			static function ( $subscriber_id, $reserve ) {
				unset( $subscriber_id );
				if ( ! $reserve ) {
					throw new \RuntimeException( 'restore boom' );
				}
				return true;
			}
		);
		$this->assertSame( 1, $accepted );
		$this->assertSame( array( 'evt-restore' ), $received );
	}

	public function test_reserve_attempt_exception_propagates_fail_closed() {
		Functions\when( 'get_option' )->justReturn( array( 'global' => array( 'consent_mode' => Policy::CONSENT_REQUIRE ) ) );
		$called = array();
		$bus    = new EventBus();
		$bus->subscribe(
			$this->make_subscriber(
				'first',
				ConsentCategory::STATISTICS,
				static function () use ( &$called ) {
					$called[] = 'first';
					return true;
				}
			)
		);
		$bus->subscribe(
			$this->make_subscriber(
				'second',
				ConsentCategory::STATISTICS,
				static function () use ( &$called ) {
					$called[] = 'second';
					return true;
				}
			)
		);
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'reserve boom' );
		try {
			$bus->dispatch(
				new Event( 'order_completed', array(), array(), 'evt-reserve' ),
				array(),
				null,
				static function () {
					throw new \RuntimeException( 'reserve boom' );
				}
			);
		} finally {
			$this->assertSame( array(), $called );
		}
	}
}
