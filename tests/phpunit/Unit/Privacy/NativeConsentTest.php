<?php
/**
 * Native consent and provider selection tests.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Privacy;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Brain\Monkey\Filters;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Privacy\NativeConsent;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

#[CoversClass( NativeConsent::class )]
#[CoversClass( PrivacyGate::class )]
final class NativeConsentTest extends TestCase {

	/**
	 * Original request cookies.
	 *
	 * @var array
	 */
	private $cookies;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->cookies = $_COOKIE;
		$_COOKIE       = array();
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Options::flush_cache();
		GlobalSettings::flush_cache();
	}

	protected function tearDown(): void {
		$_COOKIE = $this->cookies;
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_native_defaults_to_denied_and_accepts_only_valid_categories() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'     => Policy::CONSENT_REQUIRE,
					'consent_provider' => 'native',
				),
			)
		);
		$this->assertFalse( PrivacyGate::decision( ConsentCategory::STATISTICS )['allowed'] );
		$_COOKIE[ NativeConsent::cookie_name() ] = '1.0010';
		$this->assertTrue( PrivacyGate::decision( ConsentCategory::STATISTICS )['allowed'] );
		$this->assertTrue( PrivacyGate::has_consent( ConsentCategory::STATISTICS_ANONYMOUS ) );
		$this->assertFalse( PrivacyGate::has_consent( ConsentCategory::MARKETING ) );
		$this->assertFalse( PrivacyGate::has_consent( 'unknown' ) );
		$_COOKIE[ NativeConsent::cookie_name() ] = '1.0000';
		$this->assertFalse( PrivacyGate::has_consent( ConsentCategory::STATISTICS ) );
		foreach ( array( '', '1.1111x', "1.1111\n", '2.1111', '1.111', array( '1.1111' ) ) as $value ) {
			$this->assertNull( NativeConsent::decode( $value ) );
			$_COOKIE[ NativeConsent::cookie_name() ] = $value;
			$this->assertFalse( PrivacyGate::has_consent( ConsentCategory::MARKETING ) );
		}
	}

	public function test_auto_falls_back_to_native_and_external_only_fails_closed() {
		Filters\expectApplied( 'tagbridge_consent_api_active' )->andReturn( false );
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'     => Policy::CONSENT_REQUIRE,
					'consent_provider' => 'auto',
				),
			)
		);
		$_COOKIE[ NativeConsent::cookie_name() ] = '1.1111';
		$this->assertSame( 'native', PrivacyGate::consent_provider() );
		$this->assertTrue( PrivacyGate::has_consent( ConsentCategory::MARKETING ) );
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'     => Policy::CONSENT_REQUIRE,
					'consent_provider' => 'external',
				),
			)
		);
		$this->assertSame( 'unavailable', PrivacyGate::consent_provider() );
		$this->assertFalse( PrivacyGate::has_consent( ConsentCategory::MARKETING ) );
	}

	public function test_auto_never_merges_native_choices_with_external_provider() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'     => Policy::CONSENT_REQUIRE,
					'consent_provider' => 'auto',
				),
			)
		);
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( false );
		$_COOKIE[ NativeConsent::cookie_name() ] = '1.1111';
		$this->assertSame( 'external', PrivacyGate::consent_provider() );
		$this->assertFalse( PrivacyGate::has_consent( ConsentCategory::MARKETING ) );
		Functions\when( 'wp_has_consent' )->justReturn( true );
		$this->assertTrue( PrivacyGate::has_consent( ConsentCategory::MARKETING ) );
	}

	public function test_bare_api_cannot_grant_consent_and_configured_provider_can_be_unavailable() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'global' => array(
					'consent_mode'     => Policy::CONSENT_REQUIRE,
					'consent_provider' => 'auto',
				),
			)
		);
		Functions\when( 'wp_has_consent' )->justReturn( true );
		Functions\when( 'wp_get_consent_type' )->justReturn( false );
		Functions\when( 'has_filter' )->justReturn( false );
		$this->assertSame( 'native', PrivacyGate::consent_provider() );
		$this->assertFalse( PrivacyGate::has_consent( ConsentCategory::MARKETING ) );
		Functions\when( 'has_filter' )->justReturn( true );
		$this->assertSame( 'unavailable', PrivacyGate::consent_provider() );
		$this->assertFalse( PrivacyGate::has_consent( ConsentCategory::MARKETING ) );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optout' );
		$this->assertSame( 'external', PrivacyGate::consent_provider() );
		$this->assertTrue( PrivacyGate::has_consent( ConsentCategory::MARKETING ) );
	}
}
