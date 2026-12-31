<?php
/**
 * Klaviyo lifecycle payload, transport and consent tests.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Modules\Klaviyo;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Modules\Klaviyo\Module;
use Tagbridge\Modules\Klaviyo\Payload;
use Tagbridge\Modules\Klaviyo\Settings;
use Tagbridge\Modules\Klaviyo\Transport;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

final class KlaviyoTest extends TestCase {

	/** Current mocked options.
	 *
	 * @var array
	 */
	private $options;

	/** Consent fixture.
	 *
	 * @var bool
	 */
	private $consent = true;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		GlobalSettings::flush_cache();
		$this->options = array(
			'modules' => array( 'klaviyo' => true ),
			'global'  => array( 'consent_mode' => Policy::CONSENT_REQUIRE ),
			'klaviyo' => array( 'private_key' => 'pk_synthetic_test_key' ),
		);
		Functions\when( 'get_option' )->alias(
			function ( $key, $fallback = false ) {
				return 'tagbridge' === $key ? $this->options : $fallback;
			}
		);
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->alias(
			function ( $category ) {
				return ConsentCategory::MARKETING === $category && $this->consent;
			}
		);
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_salt' )->justReturn( 'synthetic_salt' );
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_placed_order_fanout_has_stable_distinct_ids_and_minimal_profile() {
		$event    = new Event(
			Schema::ORDER_COMPLETED,
			array(
				'order_id'   => 42,
				'value'      => 19.0,
				'currency'   => 'USD',
				'item_count' => 3,
				'products'   => array(
					array(
						'product_id'   => 4,
						'variation_id' => 5,
						'price'        => 7.5,
						'quantity'     => 2,
						'name'         => 'Private personalization',
					),
					array(
						'product_id' => 6,
						'price'      => 4.0,
						'quantity'   => 1,
					),
				),
			),
			array(),
			'synthetic-order-event',
			1730000000
		);
		$payloads = Payload::map( $event, ' BUYER@EXAMPLE.TEST ', true );
		$this->assertCount( 3, $payloads );
		$this->assertSame( wp_json_encode( $payloads ), wp_json_encode( Payload::map( $event, 'buyer@example.test', true ) ) );
		$rows   = array_values( $payloads );
		$placed = $rows[0]['data']['attributes'];
		$this->assertSame( 'Placed Order', $placed['metric']['data']['attributes']['name'] );
		$this->assertSame( 'synthetic-order-event', $placed['unique_id'] );
		$this->assertSame( 19.0, $placed['value'] );
		$this->assertSame( 'USD', $placed['value_currency'] );
		$this->assertSame( array( 'email' => 'buyer@example.test' ), $placed['profile']['data']['attributes'] );
		$this->assertSame( 'Ordered Product', $rows[1]['data']['attributes']['metric']['data']['attributes']['name'] );
		$this->assertSame( 15.0, $rows[1]['data']['attributes']['value'] );
		$this->assertNotSame( $rows[1]['data']['attributes']['unique_id'], $rows[2]['data']['attributes']['unique_id'] );
		$this->assertStringNotContainsString( 'Private personalization', wp_json_encode( $payloads ) );
		$this->assertStringNotContainsString( 'subscriptions', wp_json_encode( $payloads ) );
		$this->assertCount( 1, Payload::map( $event, 'buyer@example.test', false ) );
		$this->assertSame( array(), Payload::map( $event, 'not-an-email', true ) );
	}

	public function test_marketing_consent_is_strict_and_delayed_snapshot_required() {
		$dest  = Module::destination();
		$event = new Event( Schema::ORDER_COMPLETED );
		$this->assertTrue( $dest->allows_event( $event ) );
		$this->consent = false;
		$this->assertFalse( $dest->allows_event( $event ) );
		$late = $event->with_context( array( 'skip_session_consent' => true ) );
		$this->assertFalse( $dest->allows_event( $late ) );
		$this->assertFalse( $dest->allows_event( $late->with_context( array( 'denied_consent_categories' => array( ConsentCategory::MARKETING ) ) ) ) );
		$this->assertTrue( $dest->allows_event( $late->with_context( array( 'denied_consent_categories' => array() ) ) ) );
		$this->options['global']['consent_mode'] = Policy::CONSENT_OFF;
		Options::flush_cache();
		GlobalSettings::flush_cache();
		$this->assertFalse( $dest->allows_event( $late->with_context( array( 'denied_consent_categories' => array() ) ) ) );
	}

	public function test_transport_only_accepts_202_and_keeps_key_in_header() {
		$calls = array();
		Functions\when( 'wp_safe_remote_post' )->alias(
			static function ( $url, $args ) use ( &$calls ) {
				$calls[] = array( $url, $args );
				return array( 'code' => 202 );
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $response ) => $response['code'] );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
		$this->assertTrue( Transport::deliver( '{"data":{}}' )['accepted'] );
		$this->assertSame( 'https://a.klaviyo.com/api/events', $calls[0][0] );
		$this->assertSame( 'Klaviyo-API-Key pk_synthetic_test_key', $calls[0][1]['headers']['Authorization'] );
		$this->assertSame( Transport::REVISION, $calls[0][1]['headers']['revision'] );
		$this->assertSame( 0, $calls[0][1]['redirection'] );
		$this->assertStringNotContainsString( 'pk_synthetic_test_key', $calls[0][1]['body'] );
		Functions\when( 'wp_safe_remote_post' )->justReturn( array( 'code' => 200 ) );
		$this->assertFalse( Transport::deliver( '{}' )['accepted'] );
		$this->assertSame( 'pk_synthetic_test_key', Settings::sanitize( array( 'private_key' => '' ) )['private_key'] );
		$this->assertSame( '', Settings::sanitize( array( 'clear_key' => 1 ) )['private_key'] );
	}
}
