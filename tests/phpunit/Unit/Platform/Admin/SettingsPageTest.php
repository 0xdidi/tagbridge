<?php
/**
 * Native admin integration navigation.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Platform\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Tagbridge\Platform\Admin\SettingsPage;
use Tagbridge\Platform\Modules\Registry;
use Tagbridge\Platform\Settings\Options;

final class SettingsPageTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return strtolower( preg_replace( '/[^A-Za-z0-9_-]/', '', $key ) );
			}
		);
	}

	protected function tearDown(): void {
		Options::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_enabled_modules_get_native_submenus_and_disabled_modules_do_not() {
		$stored = array(
			'modules' => array(
				'ga4'       => true,
				'meta-capi' => false,
			),
		);
		Functions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		$manifest = array();
		foreach ( array(
			'ga4'       => 'Google Analytics 4',
			'meta-capi' => 'Meta Pixel & Conversions API',
		) as $id => $label ) {
			$manifest[ $id ] = array(
				'label'            => $label,
				'description'      => 'Test integration',
				'category'         => 'analytics',
				'consent_category' => 'statistics',
				'icon'             => 'assets/icons/ga4.svg',
				'default'          => false,
			);
		}
		$menus = array();
		Functions\when( 'add_menu_page' )->justReturn( 'toplevel_page_tagbridge' );
		Functions\when( 'add_submenu_page' )->alias(
			static function ( $parent_slug, $title, $label, $capability, $slug, $callback = '' ) use ( &$menus ) {
				$menus[ $slug ] = array( $parent_slug, $title, $label, $capability, $callback );
				return ( '' === $parent_slug ? 'admin_page_' : 'tagbridge_page_' ) . $slug;
			}
		);
		Functions\when( 'remove_submenu_page' )->alias(
			static function ( $parent_slug, $slug ) use ( &$menus ) {
				unset( $menus[ $slug ] );
			}
		);
		Functions\when( 'admin_url' )->alias(
			static function ( $path ) {
				return 'https://example.test/wp-admin/' . $path;
			}
		);
		$page = new SettingsPage( new Registry( $manifest ) );
		$page->add_menu();
		$this->assertSame( array( 'tagbridge', 'tagbridge-integration-ga4' ), array_keys( $menus ) );
		$this->assertSame( 'Overview', $menus['tagbridge'][2] );
		$this->assertSame( '', $menus['tagbridge'][4] );
		$this->assertSame( array( 'tagbridge', 'Google Analytics 4', 'Google Analytics 4', 'manage_options' ), array_slice( $menus['tagbridge-integration-ga4'], 0, 4 ) );
		$this->assertIsCallable( $menus['tagbridge-integration-ga4'][4] );
		$this->assertTrue( SettingsPage::is_screen( 'tagbridge_page_tagbridge-integration-ga4' ) );
		$this->assertTrue( SettingsPage::is_screen( 'admin_page_tagbridge-integration-meta-capi' ) );

		$previous = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve test globals.
		try {
			$_GET = array(
				'page'   => 'tagbridge',
				'module' => 'ga4',
			);
			$this->assertSame( 'tagbridge-integration-ga4', $page->highlight_submenu( null, 'tagbridge' ) );
			$this->assertSame(
				'https://example.test/wp-admin/admin.php?page=tagbridge-integration-ga4',
				$page->legacy_module_target(
					array(
						'page'   => 'tagbridge',
						'module' => 'ga4',
					)
				)
			);
			$this->assertNull(
				$page->legacy_module_target(
					array(
						'page'   => 'tagbridge',
						'module' => 'invalid',
					)
				)
			);
			$_GET = array( 'page' => 'tagbridge-integration-ga4' );
			$this->assertSame( 'tagbridge-integration-ga4', $page->highlight_submenu( null, 'tagbridge' ) );
			$this->assertSame( 'other-submenu', $page->highlight_submenu( 'other-submenu', 'other' ) );

			// A new request after toggling integrations must rebuild the menu.
			$stored['modules'] = array(
				'ga4'       => false,
				'meta-capi' => true,
			);
			Options::flush_cache();
			$menus = array();
			$page->add_menu();
			$this->assertSame( array( 'tagbridge', 'tagbridge-integration-meta-capi' ), array_keys( $menus ) );
			$this->assertTrue( SettingsPage::is_screen( 'admin_page_tagbridge-integration-ga4' ) );
			$this->assertTrue( SettingsPage::is_screen( 'tagbridge_page_tagbridge-integration-meta-capi' ) );
			$_GET = array(
				'page'   => 'tagbridge',
				'module' => 'ga4',
			);
			$this->assertSame( 'tagbridge', $page->highlight_submenu( null, 'tagbridge' ) );
			$this->assertSame(
				'https://example.test/wp-admin/admin.php?page=tagbridge-integration-ga4',
				$page->legacy_module_target(
					array(
						'page'   => 'tagbridge',
						'module' => 'ga4',
					)
				)
			);
		} finally {
			$_GET = $previous;
		}
	}
}
