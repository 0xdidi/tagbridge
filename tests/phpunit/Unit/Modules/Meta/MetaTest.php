<?php
/**
 * Meta privacy, conversion payload and transport regression tests.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Modules\Meta;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Modules\Meta\Consent;
use Tagbridge\Modules\Meta\Conversion;
use Tagbridge\Modules\Meta\Module;
use Tagbridge\Modules\Meta\Queue;
use Tagbridge\Modules\Meta\Settings;
use Tagbridge\Modules\Meta\Transport;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

final class MetaTest extends TestCase {

	/** Settings fixture.
	 *
	 * @var array
	 */
	private $options;
	/** Marketing consent state.
	 *
	 * @var bool
	 */
	private $consent = true;
	/** Captured HTTP requests.
	 *
	 * @var array
	 */
	private $requests = array();
	/** Mock HTTP response.
	 *
	 * @var array
	 */
	private $response = array();
	/** Original server superglobal.
	 *
	 * @var array
	 */
	private $server_backup;
	/** Original cookies.
	 *
	 * @var array
	 */
	private $cookie_backup;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		GlobalSettings::flush_cache();
		$this->server_backup        = $_SERVER;
		$this->cookie_backup        = $_COOKIE;
		$this->options              = array(
			'modules'  => array( Module::ID => true ),
			'global'   => array( 'consent_mode' => Policy::CONSENT_REQUIRE ),
			Module::ID => array(
				'pixel_id'     => '123456789',
				'access_token' => 'synthetic_token',
			),
		);
		$this->consent              = true;
		$this->requests             = array();
		$this->response             = array(
			'code' => 200,
			'body' => '{"events_received":1}',
		);
		$_SERVER['HTTP_USER_AGENT'] = 'Synthetic test browser';
		$_SERVER['REMOTE_ADDR']     = '8.8.8.8';
		$_COOKIE                    = array(
			'_fbp'    => 'fb.1.1700000000000.123456',
			'session' => 'must-not-leave-site',
		);

		Functions\when( 'get_option' )->alias(
			function ( $key, $fallback = false ) {
				return 'tagbridge' === $key ? $this->options : $fallback;
			}
		);
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->alias(
			function ( $category ) {
				return ConsentCategory::MARKETING === $category && $this->consent;
			}
		);
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'home_url' )->justReturn( 'https://shop.example/' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_permalink' )->justReturn( 'https://shop.example/product/example/?email=secret@example.com#secret' );
		Functions\when( 'wc_get_checkout_url' )->justReturn( 'https://shop.example/checkout/?key=secret' );
		Functions\when( 'wp_safe_remote_post' )->alias(
			function ( $url, $args ) {
				$this->requests[] = array( $url, $args );
				return $this->response;
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $response ) => $response['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $response ) => $response['body'] );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
	}

	protected function tearDown(): void {
		$_SERVER = $this->server_backup;
		$_COOKIE = $this->cookie_backup;
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_marketing_consent_is_mandatory_even_in_cookieless_or_off_modes() {
		$event = new Event( Schema::PRODUCT_VIEWED, array( 'product_id' => 7 ) );
		$this->assertTrue( Consent::allowed( $event ) );
		$this->consent = false;
		$this->assertNull( Conversion::build( $event ) );
		$this->options['global']['consent_mode'] = Policy::CONSENT_COOKIELESS;
		Options::flush_cache();
		GlobalSettings::flush_cache();
		$this->assertFalse( Consent::allowed( $event ) );
		$this->consent                           = true;
		$this->options['global']['consent_mode'] = Policy::CONSENT_OFF;
		Options::flush_cache();
		GlobalSettings::flush_cache();
		$this->assertFalse( Consent::allowed( $event ) );
		$this->assertFalse( Queue::enqueue( $event ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_conversion_uses_allowlisted_identity_and_strips_query() {
		$event   = new Event(
			Schema::PRODUCT_VIEWED,
			array(
				'product_id' => 7,
				'price'      => 10,
				'currency'   => 'USD',
				'email'      => 'raw@example.com',
			)
		);
		$payload = Conversion::build( $event );
		$this->assertSame( 'ViewContent', $payload['event_name'] );
		$this->assertSame( $event->id(), $payload['event_id'] );
		$this->assertSame( 'https://shop.example/product/example/', $payload['event_source_url'] );
		$this->assertSame( 'website', $payload['action_source'] );
		$this->assertSame( 'fb.1.1700000000000.123456', $payload['user_data']['fbp'] );
		$this->assertSame( '8.8.8.8', $payload['user_data']['client_ip_address'] );
		$this->assertArrayNotHasKey( 'em', $payload['user_data'] );
		$this->assertStringNotContainsString( 'raw@example.com', wp_json_encode( $payload ) );
		$this->assertStringNotContainsString( 'must-not-leave-site', wp_json_encode( $payload ) );
	}

	public function test_delayed_purchase_never_uses_current_request_context() {
		$order = new class() {
			/** Checkout fingerprint.
			 *
			 * @var string
			 */
			public $marker = '';
			public function get_meta( $key ) {
				return Conversion::ORDER_MARKER === $key ? $this->marker : '';
			}
			public function get_customer_user_agent() {
				return 'Checkout browser';
			}
			public function get_customer_ip_address() {
				return '1.1.1.1';
			}
			public function get_billing_email() {
				return ' BUYER@EXAMPLE.COM ';
			}
		};
		$this->options[ Module::ID ]['advanced_match'] = true;
		Options::flush_cache();
		$event = new Event(
			Schema::ORDER_COMPLETED,
			array(
				'order_id' => 42,
				'value'    => 59,
				'currency' => 'USD',
			),
			array(
				'order'                     => $order,
				'skip_session_consent'      => true,
				'denied_consent_categories' => array(),
			)
		);
		$this->assertNull( Conversion::build( $event ) );
		$order->marker = Queue::fingerprint();
		$this->consent = false; // The unrelated worker session is not the customer.
		$data          = Conversion::build( $event );
		$this->assertSame( 'Purchase', $data['event_name'] );
		$this->assertSame( 'Checkout browser', $data['user_data']['client_user_agent'] );
		$this->assertSame( '1.1.1.1', $data['user_data']['client_ip_address'] );
		$this->assertSame( array( hash( 'sha256', 'buyer@example.com' ) ), $data['user_data']['em'] );
		$this->assertArrayNotHasKey( 'fbp', $data['user_data'] );
		$this->assertNull( Conversion::build( $event->with_context( array( 'denied_consent_categories' => array( ConsentCategory::MARKETING ) ) ) ) );
		$this->options[ Module::ID ]['access_token'] = 'rotated';
		Options::flush_cache();
		$this->assertNull( Conversion::build( $event ) );
	}

	public function test_transport_checks_acknowledgement_and_keeps_token_out_of_url_and_payload() {
		$this->options[ Module::ID ]['test_event_code'] = 'TEST123';
		Options::flush_cache();
		$data   = '{"event_id":"synthetic-event"}';
		$result = Transport::deliver( $data );
		$this->assertTrue( $result['accepted'] );
		$this->assertCount( 1, $this->requests );
		list( $url, $args ) = $this->requests[0];
		$this->assertSame( 'https://graph.facebook.com/' . Transport::API_VERSION . '/123456789/events', $url );
		$this->assertSame( 'Bearer synthetic_token', $args['headers']['Authorization'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertStringNotContainsString( 'synthetic_token', $args['body'] );
		$this->assertSame( 'TEST123', json_decode( $args['body'], true )['test_event_code'] );
		$this->response['body'] = '{"events_received":0}';
		$this->assertFalse( Transport::deliver( $data )['accepted'] );
		$this->response = array(
			'code' => 429,
			'body' => '{}',
		);
		$this->assertSame( 429, Transport::deliver( $data )['code'] );
	}

	public function test_settings_preserve_token_when_blank_and_clear_on_request() {
		$this->assertSame( 'synthetic_token', Settings::sanitize( array( 'access_token' => '' ) )['access_token'] );
		$this->assertSame( '', Settings::sanitize( array( 'clear_token' => true ) )['access_token'] );
		$this->assertFalse( ( new Module() )->before_save( array_merge( Settings::defaults(), array( 'pixel_id' => '../unsafe' ) ) )['ok'] );
		$this->assertFalse( Settings::defaults()['advanced_match'] );
		$this->assertFalse( Settings::defaults()['pageviews'] );
	}
}
