<?php
/**
 * Onboarding selection and upgrade safety tests.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Platform\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Tagbridge\Platform\Admin\Onboarding;
use Tagbridge\Platform\Admin\SettingsPage;
use Tagbridge\Platform\Modules\Registry;
use Tagbridge\Platform\Settings\Options;

final class OnboardingTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
	}

	protected function tearDown(): void {
		Options::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_installed_plugin_settings_link_respects_capability() {
		$page  = new SettingsPage( new Registry( array() ) );
		$links = array( 'deactivate' => 'Deactivate' );
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( $links, $page->plugin_action_links( $links ) );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->alias(
			static function ( $path ) {
				return 'https://example.test/wp-admin/' . $path;
			}
		);
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		$updated = $page->plugin_action_links( $links );
		$this->assertSame( '<a href="https://example.test/wp-admin/admin.php?page=tagbridge">Settings</a>', $updated['settings'] );
		$this->assertSame( 'Deactivate', $updated['deactivate'] );
	}

	public function test_fresh_selection_enables_only_selected_tools() {
		$known = array( 'posthog', 'ga4', 'meta-capi', 'klaviyo' );
		$next  = Onboarding::apply_selection( array(), $known, array( 'ga4', 'klaviyo', 'klaviyo', 'unknown', array( 'posthog' ) ), array( 'posthog' ) );
		$this->assertSame(
			array(
				'posthog'   => false,
				'ga4'       => true,
				'meta-capi' => false,
				'klaviyo'   => true,
			),
			$next['modules']
		);
		$this->assertSame( array( 'ga4', 'klaviyo' ), $next['onboarding']['selected'] );
		$this->assertSame( 'active', $next['onboarding']['status'] );
		$this->assertSame(
			array(
				'consent_mode'     => 'require',
				'consent_provider' => 'auto',
			),
			$next['global']
		);
	}

	public function test_empty_fresh_selection_does_not_enable_default_posthog() {
		$next = Onboarding::apply_selection( array(), array( 'posthog', 'ga4' ), array(), array( 'posthog' ) );
		$this->assertSame(
			array(
				'posthog' => false,
				'ga4'     => false,
			),
			$next['modules']
		);
		$this->assertSame( array(), $next['onboarding']['selected'] );
	}

	public function test_existing_site_selection_preserves_credentials_privacy_and_other_modules() {
		$existing = array(
			'modules'   => array(
				'posthog'          => true,
				'ga4'              => false,
				'custom-extension' => true,
			),
			'posthog'   => array( 'project_api_key' => 'synthetic-key' ),
			'ga4'       => array( 'api_secret' => 'synthetic-secret' ),
			'global'    => array(
				'consent_mode'   => 'require',
				'excluded_roles' => array( 'administrator' ),
			),
			'watchlist' => array( 'ga4', 'future-service' ),
		);
		$next     = Onboarding::apply_selection( $existing, array( 'posthog', 'ga4', 'klaviyo' ), array( 'ga4' ), array( 'posthog' ) );
		$this->assertSame(
			array(
				'posthog'          => true,
				'ga4'              => true,
				'custom-extension' => true,
			),
			$next['modules']
		);
		$this->assertSame( $existing['posthog'], $next['posthog'] );
		$this->assertSame( $existing['ga4'], $next['ga4'] );
		$this->assertSame( $existing['global'], $next['global'] );
		$this->assertSame( array( 'future-service' ), $next['watchlist'] );
		$this->assertSame( array( 'posthog', 'ga4' ), $next['onboarding']['selected'] );
	}

	public function test_onboarding_only_automatically_applies_to_fresh_or_active_sites() {
		$options = array();
		Functions\when( 'get_option' )->alias(
			static function () use ( &$options ) {
				return $options;
			}
		);
		$this->assertTrue( Onboarding::is_fresh() );
		$this->assertTrue( Onboarding::should_show() );
		$this->assertFalse( Onboarding::is_active() );
		$options = array( 'posthog' => array( 'project_api_key' => 'existing' ) );
		Options::flush_cache();
		$this->assertFalse( Onboarding::is_fresh() );
		$this->assertFalse( Onboarding::should_show() );
		$this->assertFalse( Onboarding::is_active() );
		$options['onboarding'] = array( 'status' => 'active' );
		Options::flush_cache();
		$this->assertTrue( Onboarding::is_active() );
		$this->assertTrue( Onboarding::should_show() );
		$this->assertFalse( Onboarding::is_complete() );
		$options['onboarding']['status'] = 'complete';
		Options::flush_cache();
		$this->assertTrue( Onboarding::is_complete() );
		$this->assertFalse( Onboarding::should_show() );
		$this->assertFalse( Onboarding::is_active() );
	}
}
