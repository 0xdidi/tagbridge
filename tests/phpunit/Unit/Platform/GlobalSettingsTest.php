<?php
/**
 * Tests for GlobalSettings and Options global slice persistence.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Platform;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

#[CoversClass( GlobalSettings::class )]
#[CoversClass( Options::class )]
final class GlobalSettingsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		GlobalSettings::flush_cache();

		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias(
			function ( $value ) {
				return trim( (string) $value );
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
	}

	protected function tearDown(): void {
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_defaults_when_option_is_empty() {
		Functions\when( 'get_option' )->justReturn( array() );

		$this->assertSame(
			array(
				'excluded_roles'   => array(),
				'consent_mode'     => Policy::CONSENT_OFF,
				'consent_provider' => 'auto',
				'respect_dnt'      => false,
			),
			GlobalSettings::all()
		);
		$this->assertSame( array(), GlobalSettings::excluded_roles() );
		$this->assertSame( Policy::CONSENT_OFF, GlobalSettings::consent_mode() );
		$this->assertFalse( GlobalSettings::respect_dnt() );
	}

	public function test_sanitize_filters_roles_validates_consent_mode_and_clears_unchecked_roles() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'excluded_roles' => array( 'administrator' ),
					'consent_mode'   => Policy::CONSENT_REQUIRE,
					'respect_dnt'    => true,
				),
			)
		);

		$sanitized = GlobalSettings::sanitize(
			array(
				'present'        => '1',
				'roles_present'  => '1',
				'excluded_roles' => array( 'Administrator', 'editor', 'invalid_role', 'editor' ),
				'consent_mode'   => 'bogus_mode',
			),
			array( 'administrator', 'editor', 'subscriber' )
		);

		$this->assertSame( array( 'administrator', 'editor' ), $sanitized['excluded_roles'] );
		// Invalid input keeps the current mode instead of downgrading to Off.
		$this->assertSame( Policy::CONSENT_REQUIRE, $sanitized['consent_mode'] );
		$this->assertFalse( $sanitized['respect_dnt'] );

		$cleared = GlobalSettings::sanitize(
			array(
				'present'       => '1',
				'roles_present' => '1',
				'consent_mode'  => Policy::CONSENT_COOKIELESS,
				'respect_dnt'   => '1',
			)
		);

		$this->assertSame( array(), $cleared['excluded_roles'] );
		$this->assertSame( Policy::CONSENT_COOKIELESS, $cleared['consent_mode'] );
		$this->assertTrue( $cleared['respect_dnt'] );
	}

	public function test_save_global_data_preserves_existing_modules_and_posthog_slices() {
		$stored = array(
			'modules' => array( 'posthog' => true ),
			'posthog' => array( 'project_api_key' => 'phc_existing' ),
		);

		Functions\when( 'get_option' )->alias(
			function () use ( &$stored ) {
				return $stored;
			}
		);

		$saved_option = null;
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) use ( &$stored, &$saved_option ) {
				$saved_option = array(
					'key'   => $key,
					'value' => $value,
				);
				$stored       = $value;
				return true;
			}
		);

		GlobalSettings::save(
			array(
				'excluded_roles' => array( 'administrator' ),
				'consent_mode'   => Policy::CONSENT_REQUIRE,
				'respect_dnt'    => true,
			)
		);

		$this->assertSame( Options::OPTION_KEY, $saved_option['key'] );
		$this->assertSame( array( 'posthog' => true ), $saved_option['value']['modules'] );
		$this->assertSame( array( 'project_api_key' => 'phc_existing' ), $saved_option['value']['posthog'] );
		$this->assertSame( array( 'administrator' ), $saved_option['value']['global']['excluded_roles'] );
	}

	public function test_legacy_saved_privacy_settings_do_not_activate_native_banner() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global'  => array( 'consent_mode' => Policy::CONSENT_REQUIRE ),
				'posthog' => array( 'project_api_key' => 'phc_existing' ),
			)
		);
		$this->assertSame( 'external', GlobalSettings::all()['consent_provider'] );
		$this->assertSame( Policy::CONSENT_REQUIRE, GlobalSettings::consent_mode() );
	}

	public function test_stored_invalid_consent_mode_fails_closed() {
		Functions\when( 'get_option' )->justReturn(
			array( 'global' => array( 'consent_mode' => 'corrupted' ) )
		);
		$this->assertSame( Policy::CONSENT_REQUIRE, GlobalSettings::consent_mode() );
	}

	public function test_persist_disables_autoload_and_migration_marks_existing_option() {
		$stored = array( 'posthog' => array( 'project_api_key' => 'phc_secret' ) );
		Functions\when( 'get_option' )->alias(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$autoload_args = array();
		Functions\when( 'update_option' )->alias(
			function ( $key, $value, $autoload = null ) use ( &$stored, &$autoload_args ) {
				$autoload_args[] = $autoload;
				$stored          = $value;
				return true;
			}
		);

		Options::maybe_migrate_autoload();
		$this->assertSame( array( false ), $autoload_args );
		$this->assertSame( 1, $stored['_autoload_migrated'] );

		// Second call is a no-op once migrated.
		Options::maybe_migrate_autoload();
		$this->assertCount( 1, $autoload_args );

		Options::save_module_data( 'ga4', array( 'api_secret' => 'sec' ) );
		$this->assertSame( array( false, false ), $autoload_args );
		$this->assertSame( 'phc_secret', $stored['posthog']['project_api_key'] );
	}

	public function test_invalid_stored_consent_fails_closed() {
		foreach ( array( null, array( 'bad' ), '' ) as $mode ) {
			Functions\when( 'get_option' )->justReturn( array( 'global' => array( 'consent_mode' => $mode ) ) );
			Options::flush_cache();
			GlobalSettings::flush_cache();
			$this->assertSame( Policy::CONSENT_REQUIRE, GlobalSettings::consent_mode() );
		}
		$this->assertSame( Policy::CONSENT_REQUIRE, GlobalSettings::sanitize( array( 'consent_mode' => array( 'off' ) ) )['consent_mode'] );
	}
}
