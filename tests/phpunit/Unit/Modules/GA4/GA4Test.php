<?php
/**
 * Tests for the Google Analytics 4 module (Enqueue Consent Mode v2, Dispatcher, Module).
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Modules\GA4;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Modules\GA4\Events\Dispatcher;
use Tagbridge\Modules\GA4\Frontend\Enqueue;
use Tagbridge\Modules\GA4\Module;
use Tagbridge\Modules\GA4\Settings;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

#[CoversClass( Module::class )]
#[CoversClass( Settings::class )]
#[CoversClass( Enqueue::class )]
#[CoversClass( Dispatcher::class )]
final class GA4Test extends TestCase {

	/**
	 * Captured inline scripts.
	 *
	 * @var array<int,array{js:string,attrs:array<string,string>}>
	 */
	private $printed = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Settings::flush_cache();
		$this->printed = array();

		Functions\when( '__' )->returnArg();
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_embed' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( $v ) {
				return trim( (string) $v );
			}
		);
		Functions\when( 'wp_print_inline_script_tag' )->alias(
			function ( $js, $attrs = array() ) {
				$this->printed[] = array(
					'js'    => (string) $js,
					'attrs' => (array) $attrs,
				);
			}
		);
	}

	protected function tearDown(): void {
		$_COOKIE = array();
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_enqueue_emits_consent_mode_v2_when_consent_policy_active() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'ga4'    => array( 'measurement_id' => 'G-TEST12345' ),
				'global' => array(
					'consent_mode'   => Policy::CONSENT_REQUIRE,
					'excluded_roles' => array(),
					'respect_dnt'    => false,
				),
			)
		);
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( true );

		( new Enqueue() )->print_snippet();

		$this->assertCount( 1, $this->printed );
		$this->assertSame( 'tagbridge-ga4-js', $this->printed[0]['attrs']['id'] );
		$this->assertStringContainsString( "gtag('consent','default'", $this->printed[0]['js'] );
		$this->assertStringContainsString( 'analytics_storage', $this->printed[0]['js'] );
		$this->assertStringContainsString( 'G-TEST12345', $this->printed[0]['js'] );
	}

	public function test_dispatcher_sends_measurement_protocol_purchase_event() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'ga4' => array(
					'measurement_id' => 'G-SHOP9999',
					'api_secret'     => 'sec%2F&#+\\z',
				),
			)
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				// WordPress add_query_arg builds newly supplied query values without encoding.
				$pairs = array();
				foreach ( $args as $key => $value ) {
					$pairs[] = $key . '=' . $value; }
				return $url . '?' . implode( '&', $pairs );
			}
		);

		$captured = array();
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( &$captured ) {
				$captured[] = array(
					'url'  => $url,
					'args' => $args,
				);
				return array( 'response' => array( 'code' => 204 ) );
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );

		$event  = new Event(
			Schema::ORDER_COMPLETED,
			array(
				'order_id' => 77,
				'value'    => 99.5,
				'currency' => 'USD',
			)
		);
		$result = Dispatcher::send( $event, '12345.67890', 'wp_abc', false );

		$this->assertTrue( $result['ok'] );
		$this->assertCount( 1, $captured );
		$this->assertStringContainsString( 'measurement_id=G-SHOP9999', $captured[0]['url'] );
		parse_str( (string) parse_url( $captured[0]['url'], PHP_URL_QUERY ), $query ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Unit test without WordPress.
		$this->assertSame( 'sec%2F&#+\\z', $query['api_secret'] );
		$body = json_decode( $captured[0]['args']['body'], true );
		$this->assertSame( '12345.67890', $body['client_id'] );
		$this->assertSame( 'wp_abc', $body['user_id'] );
		$this->assertSame( 'purchase', $body['events'][0]['name'] );
		$this->assertSame( '77', $body['events'][0]['params']['transaction_id'] );
	}

	public function test_module_before_save_validates_measurement_id() {
		$module = new Module();
		$this->assertFalse( $module->before_save( array( 'measurement_id' => 'UA-123' ) )['ok'] );
		$this->assertTrue( $module->before_save( array( 'measurement_id' => 'G-ABC12345' ) )['ok'] );
		$this->assertTrue( $module->before_save( array( 'measurement_id' => '' ) )['ok'] );
	}

	public function test_delayed_order_uses_saved_client_id_not_current_request_cookie() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'ga4' => array(
					'measurement_id' => 'G-SHOP9999',
					'api_secret'     => 'example_secret',
				),
			)
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );

		$captured = array();
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( &$captured ) {
				$captured[] = json_decode( $args['body'], true );
				return array( 'response' => array( 'code' => 204 ) );
			}
		);
		$_COOKIE['_ga'] = 'GA1.1.9999.8888';
		$module         = new Module();
		$order          = new class() {
			public function get_meta( $key ) {
				return Module::ORDER_CLIENT_ID_META === $key ? '1111.2222' : '';
			}
		};

		$event      = new Event(
			Schema::ORDER_COMPLETED,
			array(
				'order_id' => 42,
				'value'    => 20.0,
				'currency' => 'USD',
			),
			array(
				'order_id'             => 42,
				'order'                => $order,
				'skip_session_consent' => true,
			),
			'order-event',
			1730000000
		);
		$captured[] = $module::payload( $event );
		$captured[] = $module::payload( $event->with_context( array( 'order' => null ) ) );

		$this->assertCount( 2, $captured );
		$this->assertSame( 1730000000000000, $captured[0]['timestamp_micros'] );
		$this->assertSame( '1111.2222', $captured[0]['client_id'] );
		$this->assertSame( '42.1730000000', $captured[1]['client_id'] );
	}

	public function test_api_secret_preserves_backslash_and_blank_means_keep() {
		Functions\when( 'get_option' )->justReturn( array( 'ga4' => array( 'api_secret' => 'saved' ) ) );
		Functions\when( 'wp_unslash' )->alias( 'stripslashes' );
		$this->assertSame( 'saved', Settings::sanitize( array( 'api_secret' => '' ) )['api_secret'] );
		$this->assertSame( 'a\\b%2F', Settings::sanitize( array( 'api_secret' => 'a\\b%2F' ) )['api_secret'] );
		$this->assertSame( '', Settings::sanitize( array( 'api_secret_clear' => '1' ) )['api_secret'] );
		$this->assertFalse( ( new Module() )->handle_event( new Event( Schema::ORDER_COMPLETED ) ) );
	}
}
