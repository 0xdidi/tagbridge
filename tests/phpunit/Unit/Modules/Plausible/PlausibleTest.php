<?php
/**
 * Plausible configuration tests.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Modules\Plausible;

use PHPUnit\Framework\TestCase;
use Tagbridge\Modules\Plausible\Settings;
use Tagbridge\Modules\Plausible\Revenue;

final class PlausibleTest extends TestCase {

	public function test_scripts_must_be_official_or_same_origin() {
		$this->assertTrue( Settings::valid_script( 'https://plausible.io/js/pa-test_123.js' ) );
		$this->assertTrue( Settings::valid_script( '/analytics/plausible.js' ) );
		foreach ( array( '//evil.test/a.js', 'https://plausible.io.evil.test/js/pa-test.js', '/a/../b.js', '/a.js?x=y', '/a.js#fragment', 'http://plausible.io/js/pa-test.js', '/%2f/a.js' ) as $url ) {
			$this->assertFalse( Settings::valid_script( $url ) );
		}
	}

	public function test_proxy_requires_same_origin_event_endpoint() {
		$config               = Settings::defaults();
		$config['script_url'] = '/analytics/script.js';
		$this->assertFalse( Settings::valid( $config ) );
		$config['proxy_endpoint'] = 'https://evil.test/api/event';
		$this->assertFalse( Settings::valid( $config ) );
		$config['proxy_endpoint'] = '/analytics/event';
		$this->assertTrue( Settings::valid( $config ) );
	}
	public function test_purchase_revenue_is_opt_in_cloud_only_and_payload_has_no_identity() {
		$config                  = Settings::defaults();
		$config['script_url']    = 'https://plausible.io/js/pa-test.js';
		$config['purchase_goal'] = true;
		$this->assertFalse( Settings::revenue_configured( $config ) );
		$config['site_domain'] = 'example.test';
		$this->assertTrue( Settings::revenue_configured( $config ) );
		$config['proxy_endpoint'] = '/api/event';
		$this->assertFalse( Settings::revenue_configured( $config ) );
		$this->assertSame(
			array(
				'name'    => 'Purchase',
				'domain'  => 'example.test',
				'url'     => 'https://example.test/',
				'revenue' => array(
					'amount'   => '25.50',
					'currency' => 'USD',
				),
			),
			Revenue::payload( 'example.test', 'https://example.test/', '25.50', 'USD' )
		);
		$this->assertNull( Revenue::payload( 'https://wrong.test', 'https://example.test/', 25, 'USD' ) );
		$this->assertNull( Revenue::payload( 'example.test', 'https://example.test/', -1, 'USD' ) );
	}
}
