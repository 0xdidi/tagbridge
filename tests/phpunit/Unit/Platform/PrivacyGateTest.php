<?php
/**
 * Tests for the shared privacy gate.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Platform;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

final class PrivacyGateTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Functions\when( 'is_user_logged_in' )->justReturn( false );
	}

	protected function tearDown(): void {
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	#[RunInSeparateProcess]
	public function test_missing_provider_does_not_establish_consent() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'     => Policy::CONSENT_REQUIRE,
					'consent_provider' => 'external',
				),
			)
		);
		$this->assertFalse( PrivacyGate::is_consent_api_active() );
		$this->assertFalse( PrivacyGate::has_consent( ConsentCategory::STATISTICS ) );
		$this->assertFalse( PrivacyGate::decision()['allowed'] );
		$this->assertSame( ConsentCategory::all(), PrivacyGate::denied_consent_categories() );
	}

	public function test_api_without_policy_does_not_grant_tracking() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'     => Policy::CONSENT_REQUIRE,
					'consent_provider' => 'external',
				),
			)
		);
		Functions\when( 'wp_get_consent_type' )->justReturn( false );
		Functions\when( 'wp_has_consent' )->justReturn( true );
		$this->assertFalse( PrivacyGate::decision()['allowed'] );
	}

	public function test_consent_categories_are_independent() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'     => Policy::CONSENT_REQUIRE,
					'consent_provider' => 'external',
				),
			)
		);
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->alias(
			static function ( $category ) {
				return ConsentCategory::STATISTICS === $category;
			}
		);
		$this->assertTrue( PrivacyGate::decision( ConsentCategory::STATISTICS )['allowed'] );
		$this->assertFalse( PrivacyGate::decision( ConsentCategory::MARKETING )['allowed'] );
	}

	public function test_truthy_nonboolean_provider_result_is_not_consent() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'     => Policy::CONSENT_REQUIRE,
					'consent_provider' => 'external',
				),
			)
		);
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( 'deny' );
		$this->assertFalse( PrivacyGate::has_consent( ConsentCategory::STATISTICS ) );
		$this->assertFalse( PrivacyGate::decision()['allowed'] );
	}
}
