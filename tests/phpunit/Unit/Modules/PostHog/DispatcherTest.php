<?php
/**
 * Tests for PostHog Dispatcher property enrichment and person_profiles conformance.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Modules\PostHog;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Identity\Resolver;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Modules\PostHog\Events\Dispatcher;
use Tagbridge\Modules\PostHog\Settings;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

#[CoversClass( Dispatcher::class )]
final class DispatcherTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Settings::flush_cache();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( $v ) {
				return trim( (string) $v );
			}
		);
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value ) {
				return 'tagbridge_trusted_proxy_header' === $tag ? 'HTTP_CF_CONNECTING_IP' : $value;
			}
		);
	}

	protected function tearDown(): void {
		$_COOKIE = array();
		unset( $_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['REMOTE_ADDR'] );
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_sets_process_person_profile_false_for_anonymous_ids_when_identified_only() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'posthog' => array(
					'project_api_key' => 'phc_key_1',
					'client'          => array( 'person_profiles' => 'identified_only' ),
				),
				'global'  => array( 'consent_mode' => Policy::CONSENT_OFF ),
			)
		);

		$dispatcher = new Dispatcher();
		$anon_props = $dispatcher->prepare_properties( '0190-anon-id', array() );
		$user_props = $dispatcher->prepare_properties( 'wp_deadbeef', array() );

		$this->assertFalse( $anon_props['$process_person_profile'] );
		$this->assertArrayNotHasKey( '$process_person_profile', $user_props );
	}

	public function test_omits_process_person_profile_when_mode_is_always() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'posthog' => array(
					'project_api_key' => 'phc_key_1',
					'client'          => array( 'person_profiles' => 'always' ),
				),
				'global'  => array( 'consent_mode' => Policy::CONSENT_OFF ),
			)
		);

		$dispatcher = new Dispatcher();
		$props      = $dispatcher->prepare_properties( '0190-anon-id', array() );

		$this->assertArrayNotHasKey( '$process_person_profile', $props );
	}

	public function test_stamps_session_id_ip_and_user_agent_onto_server_events() {
		$now                              = (int) round( microtime( true ) * 1000 );
		$cookie_name                      = Resolver::cookie_name( 'phc_key_1' );
		$_COOKIE[ $cookie_name ]          = rawurlencode( '{"distinct_id":"anon-1","$sesid":[' . ( $now - 1000 ) . ',"0190-sess",' . ( $now - 5000 ) . ']}' );
		$_SERVER['HTTP_USER_AGENT']       = 'Mozilla/5.0 Test';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '8.8.8.55';
		$_SERVER['REMOTE_ADDR']           = '10.0.0.1'; // Local proxy: forwarding headers trusted.

		Functions\when( 'get_option' )->justReturn(
			array(
				'posthog' => array( 'project_api_key' => 'phc_key_1' ),
				'global'  => array( 'consent_mode' => Policy::CONSENT_OFF ),
			)
		);

		$dispatcher = new Dispatcher();
		$props      = $dispatcher->prepare_properties( 'anon-1', array() );

		$this->assertSame( '0190-sess', $props['$session_id'] );
		$this->assertSame( '8.8.8.55', $props['$ip'] );
		$this->assertSame( 'Mozilla/5.0 Test', $props['$raw_user_agent'] );

		$delayed = $dispatcher->prepare_properties( 'order-customer', array(), false );
		$this->assertArrayNotHasKey( '$session_id', $delayed );
		$this->assertArrayNotHasKey( '$ip', $delayed );
		$this->assertArrayNotHasKey( '$raw_user_agent', $delayed );
	}
	public function test_queued_payload_keeps_occurrence_uuid_and_minimizes_properties() {
		Functions\when( 'get_option' )->justReturn( array( 'posthog' => array( 'project_api_key' => 'synthetic-key' ) ) );
		$event      = new Event(
			Schema::ORDER_COMPLETED,
			array(
				'order_id' => 42,
				'value'    => 25,
				'email'    => 'private@example.test',
				'products' => array(
					array(
						'product_id' => 4,
						'address'    => 'private',
					),
				),
			),
			array(),
			'synthetic-id',
			1730000000
		);
		$dispatcher = new Dispatcher();
		$payload    = $dispatcher->payload( $event, 'wp_synthetic', false );
		$this->assertSame( $payload, $dispatcher->payload( $event, 'wp_synthetic', false ) );
		$this->assertSame( '2024-10-27T03:33:20+00:00', $payload['timestamp'] );
		$this->assertSame( 'synthetic-id', $payload['properties']['$insert_id'] );
		$this->assertSame( array( array( 'product_id' => 4 ) ), $payload['properties']['products'] );
		$this->assertArrayNotHasKey( 'email', $payload['properties'] );
		$this->assertArrayNotHasKey( 'api_key', $payload );
		$this->assertArrayNotHasKey( '$ip', $payload['properties'] );
	}

	public function test_lifecycle_payload_omits_ambient_admin_or_gateway_session() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'posthog' => array( 'project_api_key' => 'phc_key_1' ),
				'global'  => array( 'consent_mode' => Policy::CONSENT_OFF ),
			)
		);
		$_SERVER['REMOTE_ADDR']     = '8.8.8.55';
		$_SERVER['HTTP_USER_AGENT'] = 'Synthetic Gateway';
		$props                      = ( new Dispatcher() )->prepare_properties( 'wp_customer', array( 'order_id' => 23 ), false );
		$this->assertArrayNotHasKey( '$ip', $props );
		$this->assertArrayNotHasKey( '$raw_user_agent', $props );
		$this->assertArrayNotHasKey( '$session_id', $props );
		$this->assertSame( 23, $props['order_id'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_lifecycle_capture_is_not_accepted_if_sdk_flush_fails() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'posthog' => array(
					'project_api_key' => 'phc_test',
					'server_events'   => array(
						'enabled'         => true,
						'order_completed' => true,
					),
				),
			)
		);
		$client = new \Tagbridge\Core\Events\ServerClient();
		$this->assertTrue( $client->init( 'phc_test', 'https://example.invalid' ) );
		$sdk = new class( 'phc_test', array( 'consumer' => 'noop' ) ) extends \PostHog\Client {
			public function capture( array $message ) {
				return true; }
			public function flush() {
				return false; }
		};
		\PostHog\PostHog::init( null, array(), $sdk );
		$dispatcher = new Dispatcher();
		( new \ReflectionProperty( Dispatcher::class, 'client' ) )->setValue( $dispatcher, $client );
		( new \ReflectionProperty( Dispatcher::class, 'attempted' ) )->setValue( $dispatcher, true );
		$this->assertFalse( $dispatcher->capture( 'order_completed', 'test-user', array(), false ) );
	}
}
