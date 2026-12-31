<?php
/**
 * Test the plugin's WooCommerce feature declaration hook.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Platform;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\TestCase;

final class WooCompatibilityTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bootstrap_declares_hpos_and_blocks_before_woocommerce_init() {
		Monkey\setUp();
		try {
			$hooks = array();
			Functions\when( 'plugin_dir_path' )->alias(
				static function ( $path ) {
					return dirname( $path ) . '/';
				}
			);
			Functions\when( 'plugin_dir_url' )->justReturn( 'https://example.test/wp-content/plugins/tagbridge/' );
			Functions\when( 'register_activation_hook' )->justReturn( true );
			Functions\when( 'register_deactivation_hook' )->justReturn( true );
			Functions\when( 'add_action' )->alias(
				static function ( $hook, $callback ) use ( &$hooks ) {
					$hooks[ $hook ] = $callback;
				}
			);
			define( 'ABSPATH', '/synthetic/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Simulate WordPress bootstrap.
			require dirname( __DIR__, 4 ) . '/tagbridge.php';
			$this->assertArrayHasKey( 'before_woocommerce_init', $hooks );
			// No WooCommerce present: callback is safe to invoke.
			$hooks['before_woocommerce_init']();
			class_alias( WooFeaturesStub::class, 'Automattic\\WooCommerce\\Utilities\\FeaturesUtil' );
			$hooks['before_woocommerce_init']();
			$this->assertSame( array( array( 'custom_order_tables', TAGBRIDGE_FILE, true ), array( 'cart_checkout_blocks', TAGBRIDGE_FILE, true ) ), WooFeaturesStub::$calls );
		} finally {
			Monkey\tearDown();
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local WooCommerce SDK stub.
final class WooFeaturesStub {
	/**
	 * Recorded compatibility declarations.
	 *
	 * @var array
	 */
	public static $calls = array();

	public static function declare_compatibility( $feature, $file, $compatible ) {
		self::$calls[] = array( $feature, $file, $compatible );
	}
}
