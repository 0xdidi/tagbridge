<?php
/**
 * Retry policy for HTTP event delivery.
 *
 * @package Tagbridge\Core
 */

namespace Tagbridge\Core\Delivery;

/** Decides whether and when a delivery should be retried. */
final class RetryPolicy {

	const MAX_ATTEMPTS = 5;
	const MAX_AGE      = 86400;

	/**
	 * Decide the outcome of a completed attempt.
	 *
	 * @param int    $code        HTTP status, or 0 for transport failure.
	 * @param int    $attempt     Attempt number, starting at one.
	 * @param int    $created_at  When the delivery was enqueued.
	 * @param int    $now         Current Unix timestamp.
	 * @param string $retry_after Optional server Retry-After header.
	 * @return array{status:string,available_at:int}
	 */
	public static function decide( $code, $attempt, $created_at, $now, $retry_after = '' ) {
		if ( $code >= 200 && $code < 300 ) {
			return array(
				'status'       => 'accepted',
				'available_at' => 0,
			);
		}

		$transient = 0 === $code || 408 === $code || 429 === $code || ( $code >= 500 && $code < 600 );
		if ( $transient && $attempt < self::MAX_ATTEMPTS ) {
			$delay = 60 * ( 2 ** max( 0, $attempt - 1 ) );
			$delay = max( $delay, self::retry_after_seconds( $retry_after, $now ) );
			if ( $delay < self::MAX_AGE && $now + $delay < $created_at + self::MAX_AGE ) {
				return array(
					'status'       => 'queued',
					'available_at' => $now + $delay,
				);
			}
		}

		return array(
			'status'       => 'failed',
			'available_at' => 0,
		);
	}

	/**
	 * Parse a Retry-After delta-seconds or HTTP-date header.
	 *
	 * @param string $header Header value.
	 * @param int    $now    Current timestamp.
	 * @return int
	 */
	private static function retry_after_seconds( $header, $now ) {
		$header = trim( $header );
		if ( '' === $header ) {
			return 0;
		}
		if ( ctype_digit( $header ) ) {
			return min( self::MAX_AGE, (int) $header );
		}
		$date = strtotime( $header, $now );
		return false === $date ? 0 : min( self::MAX_AGE, max( 0, $date - $now ) );
	}
}
