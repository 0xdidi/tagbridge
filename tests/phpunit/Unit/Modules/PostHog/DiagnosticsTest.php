<?php
/**
 * Exercise the actual diagnostics action with no provider requests.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Modules\PostHog;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use Tagbridge\Modules\PostHog\Module;
use Tagbridge\Modules\PostHog\Settings;
use Tagbridge\Platform\Settings\Options;

final class DiagnosticsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		Settings::flush_cache();
	}

	protected function tearDown(): void {
		Options::flush_cache();
		Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_admin_diagnostics_without_key_reports_validation_error_not_fatal() {
		if ( ! defined( 'DAY_IN_SECONDS' ) ) {
			define( 'DAY_IN_SECONDS', 86400 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress test constant.
		}
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( '__' )->returnArg();
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->assertFalse( $value['ok'] );
				$this->assertStringContainsString( 'Enter your PostHog project API key', $value['message'] );
				throw new \RuntimeException( 'Captured diagnostic result before redirect' );
			}
		);
		$this->expectExceptionMessage( 'Captured diagnostic result before redirect' );
		( new Module() )->handle_test_event();
	}
}
