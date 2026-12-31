<?php
/**
 * Tests for the Webhooks module (settings, payload, HMAC signature, dispatch).
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Modules\Webhooks;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Modules\Webhooks\Dispatcher;
use Tagbridge\Modules\Webhooks\Module;
use Tagbridge\Modules\Webhooks\Queue;
use Tagbridge\Modules\Webhooks\Settings;
use Tagbridge\Platform\Settings\Options;
use Tagbridge\Platform\Settings\GlobalSettings;

#[CoversClass( Module::class )]
#[CoversClass( Settings::class )]
#[CoversClass( Dispatcher::class )]
final class WebhooksTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		Settings::flush_cache();
		GlobalSettings::flush_cache();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'home_url' )->justReturn( 'https://store.example.com' );
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( $v ) {
				return trim( (string) $v );
			}
		);
	}

	protected function tearDown(): void {
		Options::flush_cache();
		Settings::flush_cache();
		GlobalSettings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_build_payload_and_hmac_signature() {
		$event   = new Event(
			Schema::ORDER_COMPLETED,
			array(
				'order_id' => 99,
				'value'    => 42.5,
			),
			array( 'source' => 'woocommerce' ),
			'uuid-99',
			1700000000
		);
		$payload = Dispatcher::build_payload( $event );

		$this->assertSame( 'uuid-99', $payload['event_id'] );
		$this->assertSame( 'order_completed', $payload['event'] );
		$this->assertSame( '2023-11-14T22:13:20+00:00', $payload['timestamp'] );
		$this->assertSame( 'https://store.example.com', $payload['site_url'] );
		$this->assertSame( 'woocommerce', $payload['source'] );
		$this->assertSame( 99, $payload['properties']['order_id'] );

		$sig = Dispatcher::sign( '{"hello":"world"}', 'whsec_test' );
		$this->assertSame( 'sha256=' . hash_hmac( 'sha256', '{"hello":"world"}', 'whsec_test' ), $sig );
	}

	public function test_send_posts_signed_payload_and_respects_per_event_toggle() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'webhooks' => array(
					'endpoint_url' => 'https://hooks.example.com/in',
					'secret'       => 'my-secret',
					'events'       => array(
						Schema::ORDER_COMPLETED => true,
						Schema::PRODUCT_VIEWED  => false,
					),
				),
			)
		);

		$captured = array();
		Functions\when( 'wp_safe_remote_post' )->alias(
			static function ( $url, $args ) use ( &$captured ) {
				$captured[] = array(
					'url'  => $url,
					'args' => $args,
				);
				return array( 'response' => array( 'code' => 200 ) );
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );

		$skipped = Dispatcher::send( new Event( Schema::PRODUCT_VIEWED, array( 'product_id' => 5 ) ), false );
		$this->assertFalse( $skipped['ok'] );
		$this->assertCount( 0, $captured );

		$sent = Dispatcher::send( new Event( Schema::ORDER_COMPLETED, array( 'order_id' => 12 ), array(), 'ev-12' ), true );
		$this->assertTrue( $sent['ok'] );
		$this->assertSame( 200, $sent['code'] );
		$this->assertCount( 1, $captured );
		$this->assertSame( 'https://hooks.example.com/in', $captured[0]['url'] );
		$this->assertSame( 0, $captured[0]['args']['redirection'] );
		$this->assertTrue( $captured[0]['args']['blocking'] );
		$this->assertSame(
			Dispatcher::sign( $captured[0]['args']['body'], 'my-secret' ),
			$captured[0]['args']['headers']['X-Tagbridge-Signature']
		);
	}

	public function test_module_before_save_validates_url() {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'esc_url_raw' )->alias(
			static function ( $url, $protocols = null ) {
				$scheme = wp_parse_url( (string) $url, PHP_URL_SCHEME );
				if ( is_array( $protocols ) && ! in_array( $scheme, $protocols, true ) ) {
					return '';
				}
				return (string) $url;
			}
		);
		$module = new Module();

		$sanitized_bad = $module->sanitize( array( 'endpoint_url' => 'ftp://invalid.example.com' ) );
		$bad           = $module->before_save( $sanitized_bad );
		$this->assertFalse( $bad['ok'] );

		$sanitized_good = $module->sanitize( array( 'endpoint_url' => 'https://hooks.example.com/path' ) );
		$good           = $module->before_save( $sanitized_good );
		$this->assertTrue( $good['ok'] );

		$empty = $module->before_save( $module->sanitize( array( 'endpoint_url' => '' ) ) );
		$this->assertTrue( $empty['ok'] );
	}

	public function test_queue_payload_is_allowlisted_and_does_not_include_raw_context() {
		$event   = new Event(
			Schema::ORDER_COMPLETED,
			array(
				'order_id' => 99,
				'value'    => 25.0,
				'email'    => 'private@example.test',
				'products' => array(
					array(
						'product_id'     => 4,
						'price'          => 25.0,
						'quantity'       => 1,
						'customer_phone' => 'not exported',
					),
				),
			),
			array(
				'source' => 'woocommerce',
				'user'   => array( 'email' => 'private@example.test' ),
			),
			'stable-99'
		);
		$payload = Queue::payload( $event );

		$this->assertSame( 'stable-99', $payload['event_id'] );
		$this->assertSame( 99, $payload['properties']['order_id'] );
		$this->assertArrayNotHasKey( 'email', $payload['properties'] );
		$this->assertArrayNotHasKey( 'user', $payload );
		$this->assertSame(
			array(
				'product_id' => 4,
				'price'      => 25.0,
				'quantity'   => 1,
			),
			$payload['properties']['products'][0]
		);
	}

	public function test_explicit_private_endpoint_uses_direct_http_without_redirects() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'webhooks' => array(
					'endpoint_url'           => 'http://internal.example.test',
					'allow_private_endpoint' => true,
				),
			)
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 429 );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '120' );
		Functions\expect( 'wp_safe_remote_post' )->never();
		Functions\expect( 'wp_remote_post' )->once()->with(
			'http://internal.example.test',
			\Mockery::on(
				static function ( $args ) {
					return 0 === $args['redirection'] && true === $args['blocking'];
				}
			)
		)->andReturn( array() );

		$result = Dispatcher::deliver_payload( '{}', 'evt-1', Schema::ORDER_COMPLETED );
		$this->assertSame( 429, $result['code'] );
		$this->assertSame( '120', $result['retry_after'] );
	}

	public function test_secret_sanitize_keeps_blank_and_percent_secrets() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'webhooks' => array(
					'endpoint_url' => 'https://hooks.example.com/in?sig=%2Fabc%3D',
					'secret'       => 'whsec_saved%20secret',
					'events'       => array(),
				),
			)
		);
		Functions\when( 'esc_url_raw' )->alias(
			static function ( $url ) {
				return (string) $url;
			}
		);

		// Blank secret field (never echoed back) keeps the saved secret.
		$kept = Settings::sanitize( array( 'secret' => '' ) );
		$this->assertSame( 'whsec_saved%20secret', $kept['secret'] );

		// %-containing secrets and signed URLs survive sanitization intact.
		$replaced = Settings::sanitize(
			array(
				'secret'       => 'whsec_new%2Fsecret',
				'endpoint_url' => 'https://hooks.example.com/in?sig=%2Fabc%3D',
			)
		);
		$this->assertSame( 'whsec_new%2Fsecret', $replaced['secret'] );
		$this->assertArrayNotHasKey( '_endpoint_url_invalid', $replaced );
		Functions\when( 'wp_unslash' )->alias( 'stripslashes' );
		$this->assertSame( 'a\\b%2F', Settings::sanitize( array( 'secret' => 'a\\b%2F' ) )['secret'] );
		$this->assertSame( 'https://hooks.example.com/in?sig=%2Fabc%3D', $replaced['endpoint_url'] );

		$cleared = Settings::sanitize(
			array(
				'secret'       => '',
				'secret_clear' => '1',
			)
		);
		$this->assertSame( '', $cleared['secret'] );
	}

	public function test_native_provider_queued_webhooks_are_not_rejected_for_missing_consent_api() {
		Functions\when( 'get_option' )->alias(
			static function ( $key ) {
				return Options::OPTION_KEY === $key ? array(
					'modules'  => array( 'webhooks' => true ),
					'webhooks' => array( 'endpoint_url' => 'https://example.test/hook' ),
					'global'   => array(
						'consent_mode'     => 'require',
						'consent_provider' => 'native',
					),
				) : '';
			}
		);
		Functions\when( 'wp_salt' )->justReturn( 'synthetic-salt' );
		\Brain\Monkey\Filters\expectApplied( 'tagbridge_consent_api_active' )->andReturn( false );
		$row = array(
			'event_name'  => Schema::ORDER_COMPLETED,
			'fingerprint' => Queue::fingerprint(),
		);
		$this->assertTrue( Queue::can_send( $row ) );
	}

	public function test_external_provider_removal_invalidates_pending_webhooks_even_when_consent_api_remains() {
		Functions\when( 'get_option' )->alias(
			static function ( $key ) {
				return Options::OPTION_KEY === $key ? array(
					'modules'  => array( 'webhooks' => true ),
					'webhooks' => array( 'endpoint_url' => 'https://example.test/hook' ),
					'global'   => array(
						'consent_mode'     => 'require',
						'consent_provider' => 'external',
					),
				) : '';
			}
		);
		Functions\when( 'wp_salt' )->justReturn( 'synthetic-salt' );
		\Brain\Monkey\Filters\expectApplied( 'tagbridge_consent_api_active' )->andReturn( true );
		Functions\when( 'wp_has_consent' )->justReturn( true );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		$row = array(
			'event_name'  => Schema::ORDER_COMPLETED,
			'fingerprint' => Queue::fingerprint(),
		);
		$this->assertTrue( Queue::can_send( $row ) );
		Functions\when( 'wp_get_consent_type' )->justReturn( false );
		$this->assertFalse( Queue::can_send( $row ) );
		$this->assertNotSame( $row['fingerprint'], Queue::fingerprint() );
	}
}
