<?php
/**
 * Alert destination and transport tests.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Modules\Alerts;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Modules\Alerts\Message;
use Tagbridge\Modules\Alerts\Module;
use Tagbridge\Modules\Alerts\Settings;
use Tagbridge\Modules\Alerts\Transport;
use Tagbridge\Platform\Delivery\Destination;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

final class AlertsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'get_option' )->justReturn(
			array(
				'slack' => array(
					'slack'   => array( 'url' => 'https://hooks.slack.com/services/T123/B123/SYNTHETIC' ),
					'discord' => array( 'url' => 'https://discord.com/api/webhooks/123/SYNTHETIC' ),
				),
			)
		);
	}

	protected function tearDown(): void {
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_queue_changes_are_scoped_to_provider_except_for_shared_privacy() {
		$options            = Options::all();
		$options['modules'] = array( Module::ID => true );
		$rotated            = array();
		Functions\when( 'wp_salt' )->justReturn( 'test' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_option' )->alias(
			static function ( $key, $fallback ) use ( &$options ) {
				return Options::OPTION_KEY === $key ? $options : $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key ) use ( &$rotated ) {
				$rotated[] = $key;
			}
		);
		foreach ( array( 'slack', 'discord', 'privacy' ) as $change ) {
			Options::flush_cache();
			GlobalSettings::flush_cache();
			$before = array();
			foreach ( Settings::providers() as $provider ) {
				$before[ $provider ] = Module::destination( $provider )->fingerprint();
			}
			$old     = $options;
			$rotated = array();
			if ( 'privacy' === $change ) {
				$options['global']['respect_dnt'] = true;
			} else {
				$options[ Module::ID ][ $change ]['url'] .= '2';
			}
			Options::flush_cache();
			GlobalSettings::flush_cache();
			$expected = array();
			foreach ( Settings::providers() as $provider ) {
				$queue    = Module::destination( $provider );
				$affected = $provider === $change || 'privacy' === $change;
				$queue->settings_changed( $old, $options );
				$this->assertSame( $affected, $before[ $provider ] !== $queue->fingerprint() );
				if ( $affected ) {
					$expected[] = Destination::epoch( $provider . '-alerts' );
				}
			}
			$this->assertSame( $expected, $rotated );
		}
	}

	public function test_only_fixed_provider_endpoint_patterns_are_allowed() {
		$this->assertTrue( Settings::valid_url( 'slack', 'https://hooks.slack.com/services/T1/B1/TOKEN' ) );
		$this->assertTrue( Settings::valid_url( 'discord', 'https://discord.com/api/webhooks/123/TOKEN' ) );
		foreach ( array( 'http://hooks.slack.com/services/T1/B1/TOKEN', 'https://hooks.slack.com.evil.test/services/T1/B1/TOKEN', 'https://hooks.slack.com@evil.test/services/T1/B1/TOKEN', 'https://hooks.slack.com/services/T1/B1/TOKEN?x=1', 'https://127.0.0.1/services/T1/B1/TOKEN', 'https://hooks.slack.com/services/T1/B1/TOKEN/../' ) as $url ) {
			$this->assertFalse( Settings::valid_url( 'slack', $url ) );
		}
		$this->assertFalse( Settings::valid_url( 'discord', 'https://discord.com/api/webhooks/123/TOKEN?wait=true' ) );
	}

	public function test_alerts_allowlist_fields_and_suppress_mentions() {
		$event   = new Event(
			Schema::ORDER_COMPLETED,
			array(
				'order_id' => 12,
				'value'    => 42.5,
				'currency' => 'USD',
				'email'    => 'private@example.test',
				'name'     => '@everyone',
			)
		);
		$slack   = Message::payload( 'slack', $event );
		$discord = Message::payload( 'discord', $event );
		$this->assertSame( 'Tagbridge: Paid order #12 — USD 42.50', $slack['text'] );
		$this->assertFalse( $slack['mrkdwn'] );
		$this->assertSame( $slack['text'], $discord['content'] );
		$this->assertSame( array(), $discord['allowed_mentions']['parse'] );
		$this->assertNull( Message::payload( 'slack', new Event( Schema::USER_LOGGED_IN ) ) );
		$this->assertSame( 'Tagbridge: New form submission', Message::text( new Event( Schema::FORM_SUBMITTED, array( 'form_name' => '@everyone' ) ) ) );
	}

	public function test_independent_secret_retention_and_event_routing() {
		$config = Settings::sanitize(
			array(
				'slack'   => array(
					'present' => 1,
					'events'  => array( Schema::USER_REGISTERED => 1 ),
				),
				'discord' => array( 'clear_url' => 1 ),
			)
		);
		$this->assertSame( 'https://hooks.slack.com/services/T123/B123/SYNTHETIC', $config['slack']['url'] );
		$this->assertSame( '', $config['discord']['url'] );
		$this->assertTrue( $config['slack']['events'][ Schema::USER_REGISTERED ] );
		$this->assertFalse( $config['slack']['events'][ Schema::ORDER_COMPLETED ] );
		$this->assertTrue( $config['discord']['events'][ Schema::ORDER_COMPLETED ] );
	}

	public function test_transport_checks_provider_acknowledgement_and_no_redirects() {
		$calls = array();
		Functions\when( 'wp_safe_remote_post' )->alias(
			static function ( $url, $args ) use ( &$calls ) {
				$calls[] = array( $url, $args );
				return array(
					'code' => 200,
					'body' => str_contains( $url, 'discord.com' ) ? '{"id":"123"}' : 'ok',
				);
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $response ) => $response['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $response ) => $response['body'] );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
		$this->assertTrue( Transport::deliver( 'slack', '{"text":"synthetic"}' )['accepted'] );
		$this->assertTrue( Transport::deliver( 'discord', '{"content":"synthetic"}' )['accepted'] );
		$this->assertSame( 'https://discord.com/api/webhooks/123/SYNTHETIC?wait=true', $calls[1][0] );
		$this->assertSame( 0, $calls[1][1]['redirection'] );
		Functions\when( 'wp_safe_remote_post' )->justReturn(
			array(
				'code' => 200,
				'body' => '{}',
			)
		);
		$this->assertFalse( Transport::deliver( 'discord', '{}' )['accepted'] );
		Functions\when( 'wp_safe_remote_post' )->justReturn(
			array(
				'code' => 429,
				'body' => '{}',
			)
		);
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '30' );
		$this->assertSame(
			array(
				'code'        => 429,
				'retry_after' => '30',
				'accepted'    => false,
			),
			Transport::deliver( 'slack', '{}' )
		);
	}
}
