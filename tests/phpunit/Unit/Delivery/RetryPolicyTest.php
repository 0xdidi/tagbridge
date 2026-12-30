<?php
/**
 * Tests for delivery retry limits and HTTP classifications.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Delivery;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Delivery\RetryPolicy;

#[CoversClass( RetryPolicy::class )]
final class RetryPolicyTest extends TestCase {

	public function test_success_and_permanent_failure_are_terminal() {
		foreach ( array( 200, 201, 204, 299 ) as $code ) {
			$this->assertSame( 'accepted', RetryPolicy::decide( $code, 1, 1000, 1000 )['status'] );
		}
		foreach ( array( 301, 400, 401, 403, 404, 422 ) as $code ) {
			$this->assertSame( 'failed', RetryPolicy::decide( $code, 1, 1000, 1000 )['status'] );
		}
	}

	public function test_retries_transient_failures_with_backoff() {
		foreach ( array( 0, 408, 429, 500, 502, 503 ) as $code ) {
			$first = RetryPolicy::decide( $code, 1, 1000, 1000 );
			$this->assertSame( 'queued', $first['status'] );
			$this->assertSame( 1060, $first['available_at'] );
			$this->assertSame( 1240, RetryPolicy::decide( $code, 3, 1000, 1000 )['available_at'] );
		}
	}

	public function test_retry_after_and_expiration() {
		$now = 1700000000;
		$this->assertSame( $now + 300, RetryPolicy::decide( 429, 1, $now, $now, '300' )['available_at'] );
		$this->assertSame( $now + 300, RetryPolicy::decide( 503, 1, $now, $now, gmdate( 'D, d M Y H:i:s', $now + 300 ) . ' GMT' )['available_at'] );
		$this->assertSame( $now + 60, RetryPolicy::decide( 429, 1, $now, $now, '3' )['available_at'] );
		$this->assertSame( 'failed', RetryPolicy::decide( 503, 5, $now, $now )['status'] );
		$this->assertSame( 'failed', RetryPolicy::decide( 429, 1, $now, $now, '86400' )['status'] );
		$this->assertSame( 'failed', RetryPolicy::decide( 503, 1, $now - 86390, $now )['status'] );
	}
}
