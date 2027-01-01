<?php
/**
 * Tests for module default states and upgrade-safe migration.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Platform;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Modules\PostHog\Module as PostHogModule;
use Tagbridge\Modules\PostHog\Settings as PostHogSettings;
use Tagbridge\Modules\Webhooks\Dispatcher;
use Tagbridge\Modules\Webhooks\Queue;
use Tagbridge\Modules\Webhooks\Settings as WebhooksSettings;
use Tagbridge\Platform\Admin\Onboarding;
use Tagbridge\Platform\Modules\Registry;
use Tagbridge\Platform\Plugin;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

#[CoversClass( Options::class )]
#[CoversClass( Plugin::class )]
#[CoversClass( Registry::class )]
#[CoversClass( Dispatcher::class )]
#[CoversClass( Queue::class )]
#[CoversClass( PostHogModule::class )]
#[CoversClass( Onboarding::class )]
#[CoversClass( GlobalSettings::class )]
final class ModuleDefaultsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		GlobalSettings::flush_cache();
		PostHogSettings::flush_cache();
		WebhooksSettings::flush_cache();

		Functions\when( '__' )->returnArg();
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value ) {
				unset( $tag );
				return $value;
			}
		);
	}

	protected function tearDown(): void {
		Options::flush_cache();
		GlobalSettings::flush_cache();
		PostHogSettings::flush_cache();
		WebhooksSettings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_fresh_install_writes_marker_without_module_seeds_and_uses_new_defaults() {
		$stored = array();
		$writes = array();

		Functions\when( 'get_option' )->alias(
			static function ( $key, $default_value = false ) use ( &$stored ) {
				return Options::OPTION_KEY === $key ? $stored : $default_value;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value, $autoload = null ) use ( &$stored, &$writes ) {
				$writes[] = array(
					'key'      => $key,
					'value'    => $value,
					'autoload' => $autoload,
				);
				$stored   = $value;
				return true;
			}
		);

		Options::maybe_migrate_module_defaults();

		$this->assertCount( 1, $writes );
		$this->assertSame( Options::OPTION_KEY, $writes[0]['key'] );
		$this->assertFalse( $writes[0]['autoload'] );
		$this->assertSame( 1, $stored['_module_defaults_migrated'] );
		$this->assertSame( 1, $stored['_autoload_migrated'] );
		$this->assertArrayNotHasKey( 'modules', $stored );

		$registry = Plugin::instance()->registry();
		$this->assertTrue( $registry->meta( 'webhooks' )['default'] );
		$this->assertTrue( $registry->is_enabled( 'webhooks' ) );

		foreach ( array( 'posthog', 'ga4', 'meta-capi', 'slack', 'klaviyo', 'plausible', 'intercom', 'clarity' ) as $id ) {
			$this->assertFalse( $registry->meta( $id )['default'], $id . ' should default to false.' );
			$this->assertFalse( $registry->is_enabled( $id ), $id . ' should start disabled.' );
		}

		$this->assertTrue( Onboarding::is_fresh() );
		$this->assertTrue( Onboarding::should_show() );
		$this->assertSame( 'auto', GlobalSettings::all()['consent_provider'] );
	}

	public function test_configured_posthog_without_toggle_seeds_posthog_true() {
		$stored = array(
			'posthog' => array(
				'project_api_key' => 'phc_existing',
			),
		);

		Functions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$stored ) {
				unset( $key );
				$stored = $value;
				return true;
			}
		);

		Options::maybe_migrate_module_defaults();

		$this->assertSame( 1, $stored['_module_defaults_migrated'] );
		$this->assertTrue( $stored['modules']['posthog'] );
		$this->assertArrayNotHasKey( 'webhooks', $stored['modules'] );

		$registry = Plugin::instance()->registry();
		$this->assertTrue( $registry->is_enabled( 'posthog' ) );
		$this->assertTrue( $registry->is_enabled( 'webhooks' ) );
	}

	public function test_configured_webhooks_without_toggle_seeds_webhooks_false() {
		$stored = array(
			'webhooks' => array(
				'endpoint_url' => 'https://hooks.example.com/in',
			),
		);

		Functions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$stored ) {
				unset( $key );
				$stored = $value;
				return true;
			}
		);

		Options::maybe_migrate_module_defaults();

		$this->assertSame( 1, $stored['_module_defaults_migrated'] );
		$this->assertFalse( $stored['modules']['webhooks'] );
		$this->assertArrayNotHasKey( 'posthog', $stored['modules'] );

		$registry = Plugin::instance()->registry();
		$this->assertFalse( $registry->is_enabled( 'webhooks' ) );
		$this->assertFalse( $registry->is_enabled( 'posthog' ) );
	}

	public function test_both_configured_without_toggles_seeds_posthog_true_and_webhooks_false() {
		$stored = array(
			'posthog'  => array(
				'project_api_key' => 'phc_existing',
			),
			'webhooks' => array(
				'endpoint_url' => 'https://hooks.example.com/in',
			),
		);

		Functions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$stored ) {
				unset( $key );
				$stored = $value;
				return true;
			}
		);

		Options::maybe_migrate_module_defaults();

		$this->assertSame( 1, $stored['_module_defaults_migrated'] );
		$this->assertSame(
			array(
				'posthog'  => true,
				'webhooks' => false,
			),
			$stored['modules']
		);

		$registry = Plugin::instance()->registry();
		$this->assertTrue( $registry->is_enabled( 'posthog' ) );
		$this->assertFalse( $registry->is_enabled( 'webhooks' ) );
	}

	public function test_existing_stored_toggles_are_preserved() {
		$stored = array(
			'modules'  => array(
				'posthog'  => false,
				'webhooks' => true,
				'ga4'      => true,
			),
			'posthog'  => array(
				'project_api_key' => 'phc_existing',
			),
			'webhooks' => array(
				'endpoint_url' => 'https://hooks.example.com/in',
			),
		);

		Functions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$stored ) {
				unset( $key );
				$stored = $value;
				return true;
			}
		);

		Options::maybe_migrate_module_defaults();

		$this->assertSame( 1, $stored['_module_defaults_migrated'] );
		$this->assertFalse( $stored['modules']['posthog'] );
		$this->assertTrue( $stored['modules']['webhooks'] );
		$this->assertTrue( $stored['modules']['ga4'] );

		$registry = Plugin::instance()->registry();
		$this->assertFalse( $registry->is_enabled( 'posthog' ) );
		$this->assertTrue( $registry->is_enabled( 'webhooks' ) );
		$this->assertTrue( $registry->is_enabled( 'ga4' ) );
	}

	public function test_existing_unconfigured_install_sets_marker_without_module_seeds() {
		$stored = array(
			'global'   => array(
				'respect_dnt' => true,
			),
			'posthog'  => array(
				'project_api_key' => '',
			),
			'webhooks' => array(
				'endpoint_url' => '',
			),
		);

		Functions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$stored ) {
				unset( $key );
				$stored = $value;
				return true;
			}
		);

		Options::maybe_migrate_module_defaults();

		$this->assertSame( 1, $stored['_module_defaults_migrated'] );
		$this->assertTrue( $stored['global']['respect_dnt'] );
		$this->assertArrayNotHasKey( 'modules', $stored );

		$registry = Plugin::instance()->registry();
		$this->assertFalse( $registry->is_enabled( 'posthog' ) );
		$this->assertTrue( $registry->is_enabled( 'webhooks' ) );
	}

	public function test_marker_already_set_skips_write_even_with_configured_modules_without_toggles() {
		$stored = array(
			'_module_defaults_migrated' => 1,
			'posthog'                   => array(
				'project_api_key' => 'phc_later',
			),
			'webhooks'                  => array(
				'endpoint_url' => 'https://hooks.example.com/later',
			),
		);

		Functions\when( 'get_option' )->justReturn( $stored );
		Functions\expect( 'update_option' )->never();

		Options::maybe_migrate_module_defaults();

		$registry = Plugin::instance()->registry();
		$this->assertFalse( $registry->is_enabled( 'posthog' ) );
		$this->assertTrue( $registry->is_enabled( 'webhooks' ) );
	}

	public function test_second_run_after_migration_performs_no_further_write() {
		$stored = array(
			'posthog' => array(
				'project_api_key' => 'phc_existing',
			),
		);
		$writes = 0;

		Functions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$stored, &$writes ) {
				unset( $key );
				++$writes;
				$stored = $value;
				return true;
			}
		);

		Options::maybe_migrate_module_defaults();
		$this->assertSame( 1, $writes );

		Options::maybe_migrate_module_defaults();
		$this->assertSame( 1, $writes );

		Options::flush_cache();
		Options::maybe_migrate_module_defaults();
		$this->assertSame( 1, $writes );
	}

	public function test_non_array_modules_value_is_normalized_when_seeding() {
		$stored = array(
			'modules' => 'corrupted',
			'posthog' => array(
				'project_api_key' => 'phc_existing',
			),
		);

		Functions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$stored ) {
				unset( $key );
				$stored = $value;
				return true;
			}
		);

		Options::maybe_migrate_module_defaults();

		$this->assertSame( 1, $stored['_module_defaults_migrated'] );
		$this->assertSame( array( 'posthog' => true ), $stored['modules'] );
	}

	public function test_unconfigured_webhooks_dispatcher_sends_nothing() {
		$stored = array();

		Functions\when( 'get_option' )->alias(
			static function ( $key, $default_value = false ) use ( &$stored ) {
				return Options::OPTION_KEY === $key ? $stored : $default_value;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( &$stored ) {
				unset( $key );
				$stored = $value;
				return true;
			}
		);
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'wp_safe_remote_post' )->never();
		Functions\expect( 'wp_json_encode' )->never();
		Functions\expect( 'set_transient' )->never();

		Options::maybe_migrate_module_defaults();

		$event = new Event( Schema::ORDER_COMPLETED, array( 'order_id' => 1 ) );

		$async_result = Dispatcher::send( $event, false );
		$this->assertFalse( $async_result['ok'] );
		$this->assertSame( 0, $async_result['code'] );

		$sync_result = Dispatcher::send( $event, true );
		$this->assertFalse( $sync_result['ok'] );
		$this->assertSame( 0, $sync_result['code'] );

		$this->assertFalse( Queue::enqueue( $event ) );
	}

	public function test_default_on_webhooks_queue_can_send_and_settings_changed() {
		$stored = array(
			'_module_defaults_migrated' => 1,
			'webhooks'                  => array(
				'endpoint_url' => 'https://hooks.example.com/in',
			),
			'global'                    => array(
				'consent_mode'     => Policy::CONSENT_OFF,
				'consent_provider' => 'native',
			),
		);

		Functions\when( 'get_option' )->alias(
			static function ( $key, $default_value = false ) use ( &$stored ) {
				return Options::OPTION_KEY === $key ? $stored : $default_value;
			}
		);
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_salt' )->justReturn( 'synthetic-salt' );

		$row = array(
			'event_name'  => Schema::ORDER_COMPLETED,
			'fingerprint' => Queue::fingerprint(),
		);
		$this->assertTrue( Queue::can_send( $row ) );

		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( Queue::HOOK );
		Functions\expect( 'update_option' )->once()->with( Queue::EPOCH_KEY, \Mockery::type( 'string' ), false );
		Functions\expect( 'delete_transient' )->twice();

		// Unrelated option slice change with no explicit webhooks toggle must not stop the queue.
		$with_other_change           = $stored;
		$with_other_change['global'] = $stored['global'];
		$with_other_change['ga4']    = array( 'measurement_id' => 'G-TEST' );
		Queue::settings_changed( $stored, $with_other_change );

		// Explicitly disabling webhooks must stop the queue.
		$disabled                        = $stored;
		$disabled['modules']['webhooks'] = false;
		Queue::settings_changed( $stored, $disabled );
	}

	public function test_posthog_destination_defaults_to_disabled() {
		$stored = array(
			'_module_defaults_migrated' => 1,
			'posthog'                   => array(
				'project_api_key' => 'phc_new_install',
				'server_events'   => array(
					'enabled'         => true,
					'order_completed' => true,
				),
			),
			'global'                    => array(
				'consent_mode'     => Policy::CONSENT_OFF,
				'consent_provider' => 'native',
			),
		);

		Functions\when( 'get_option' )->alias(
			static function ( $key, $default_value = false ) use ( &$stored ) {
				return Options::OPTION_KEY === $key ? $stored : $default_value;
			}
		);
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_salt' )->justReturn( 'synthetic-salt' );

		$destination = PostHogModule::destination();
		$event       = new Event( Schema::ORDER_COMPLETED, array( 'order_id' => 99 ) );
		$row         = array(
			'event_name'  => Schema::ORDER_COMPLETED,
			'fingerprint' => $destination->fingerprint(),
		);

		$this->assertFalse( $destination->enqueue( $event, array( 'event' => 'order_completed' ) ) );
		$this->assertFalse( $destination->can_send( $row ) );

		$stored['modules'] = array( 'posthog' => true );
		Options::flush_cache();
		$this->assertTrue( $destination->can_send( $row ) );
	}

	public function test_onboarding_apply_selection_treats_marker_only_options_as_fresh() {
		$marker_only = array(
			'_autoload_migrated'        => 1,
			'_module_defaults_migrated' => 1,
		);
		$known       = array( 'posthog', 'webhooks', 'ga4' );
		$next        = Onboarding::apply_selection( $marker_only, $known, array( 'ga4' ), array( 'webhooks' ) );

		$this->assertSame( 1, $next['_autoload_migrated'] );
		$this->assertSame( 1, $next['_module_defaults_migrated'] );
		$this->assertSame(
			array(
				'consent_mode'     => Policy::CONSENT_REQUIRE,
				'consent_provider' => 'auto',
			),
			$next['global']
		);
		$this->assertSame(
			array(
				'posthog'  => false,
				'webhooks' => false,
				'ga4'      => true,
			),
			$next['modules']
		);
		$this->assertSame( array( 'ga4' ), $next['onboarding']['selected'] );
		$this->assertSame( 'active', $next['onboarding']['status'] );
	}
}
