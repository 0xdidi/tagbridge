<?php
/**
 * Intercom signature and same-origin endpoint tests.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Modules\Intercom;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Intercom\Token;
use Tagbridge\Modules\Intercom\Session;
use Tagbridge\Modules\Intercom\Settings;

final class IntercomTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_signed_identity_contains_only_expected_claims() {
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode the JWT segments for signature verification.
		$token                               = Token::sign( 'wp_synthetic', 'test-secret', 1730000000 );
		list( $header, $claims, $signature ) = explode( '.', $token );
		$this->assertSame(
			array(
				'alg' => 'HS256',
				'typ' => 'JWT',
			),
			json_decode( base64_decode( strtr( $header, '-_', '+/' ) ), true )
		);
		$this->assertSame(
			array(
				'user_id' => 'wp_synthetic',
				'iat'     => 1730000000,
				'exp'     => 1730000900,
			),
			json_decode( base64_decode( strtr( $claims, '-_', '+/' ) ), true )
		);
		$this->assertSame( hash_hmac( 'sha256', $header . '.' . $claims, 'test-secret', true ), base64_decode( strtr( $signature, '-_', '+/' ) ) );
		$this->assertStringNotContainsString( 'test-secret', $token );
		$this->assertSame( '', Token::sign( 'wp_synthetic', '', 1730000000 ) );
		// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	public function test_cross_origin_and_non_post_requests_are_rejected() {
		$headers = array(
			'REQUEST_METHOD'           => 'POST',
			'HTTP_X_TAGBRIDGE_SESSION' => '1',
			'HTTP_ORIGIN'              => 'https://site.test:8443',
			'HTTP_SEC_FETCH_SITE'      => 'same-origin',
		);
		$this->assertTrue( Session::same_origin( $headers, 'https://site.test:8443/shop/' ) );
		foreach ( array(
			'REQUEST_METHOD'           => 'GET',
			'HTTP_X_TAGBRIDGE_SESSION' => '',
			'HTTP_ORIGIN'              => 'https://evil.test',
			'HTTP_SEC_FETCH_SITE'      => 'same-site',
		) as $key => $value ) {
			$this->assertFalse( Session::same_origin( array( $key => $value ) + $headers, 'https://site.test:8443/' ) );
		}
		$this->assertFalse( Session::same_origin( $headers, 'https://site.test/' ) );
		$this->assertTrue( Settings::valid_id( 'abcd1234' ) );
		$this->assertFalse( Settings::valid_id( 'x/../evil' ) );
		$this->assertSame( 'https://api-iam.eu.intercom.io', Settings::api_base( 'eu' ) );
		$this->assertSame( '', Settings::api_base( 'other' ) );
	}
	public function test_optional_commerce_claims_are_allowlisted_and_cannot_override_identity() {
		$token = Token::sign(
			'wp_synthetic',
			'secret',
			1730000000,
			array(
				'user_id'                     => 'attacker',
				'email'                       => 'private@example.test',
				'tagbridge_order_count'       => 3,
				'tagbridge_last_order_status' => 'completed',
			)
		);
		$parts = explode( '.', $token );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode signed JWT for the test.
		$claims = json_decode( base64_decode( strtr( $parts[1], '-_', '+/' ) ), true );
		$this->assertSame( 'wp_synthetic', $claims['user_id'] );
		$this->assertSame( 3, $claims['tagbridge_order_count'] );
		$this->assertSame( 'completed', $claims['tagbridge_last_order_status'] );
		$this->assertArrayNotHasKey( 'email', $claims );
	}

	public function test_messenger_signing_secret_preserves_punctuation() {
		\Tagbridge\Platform\Settings\Options::flush_cache();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( $value ) {
				return preg_replace( '/%[0-9a-fA-F]{2}/', '', strip_tags( $value ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Simulate destructive sanitization for this regression.
			}
		);
		$secret = 'abc%2F<suffix>+\\xyz';
		$this->assertSame( $secret, Settings::sanitize( array( 'secret' => $secret ) )['secret'] );
	}
}
