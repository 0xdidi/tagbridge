<?php
/**
 * Shared bounded delivery worker.
 *
 * @package Tagbridge\Platform
 */

namespace Tagbridge\Platform\Delivery;

use Tagbridge\Core\Delivery\RetryPolicy;

/** Drains one destination without coupling the store to provider APIs. */
final class Worker {

	/**
	 * Drain a bounded batch of due jobs, rechecking authorization per claim.
	 *
	 * @param string   $destination Destination identifier.
	 * @param callable $can_send    Checks current destination configuration.
	 * @param callable $deliver     Returns code, retry_after, and optional accepted.
	 * @param bool     $recover_leases Whether crashed claims can be retried.
	 * @return void
	 */
	public static function drain( $destination, callable $can_send, callable $deliver, $recover_leases = true ) {
		if ( ! Store::ready() ) {
			return;
		}

		Store::prune( $destination, time(), $recover_leases );
		$started = time();
		for ( $i = 0; $i < 10; ++$i ) {
			if ( time() - $started >= 20 ) {
				break;
			}
			$row = Store::claim( $destination, time(), $recover_leases );
			if ( ! is_array( $row ) ) {
				break;
			}

			if ( ! $can_send( $row ) ) {
				Store::finish( $row, 'skipped', 0, 0, time() );
				continue;
			}

			$delivery = $deliver( $row );
			$now      = time();
			$result   = RetryPolicy::decide( $delivery['code'], (int) $row['attempts'], (int) $row['created_at'], $now, $delivery['retry_after'] );
			// A provider may return HTTP 2xx without acknowledging the event.
			if ( ( 'accepted' === $result['status'] && isset( $delivery['accepted'] ) && ! $delivery['accepted'] ) || ( 'queued' === $result['status'] && isset( $delivery['retryable'] ) && ! $delivery['retryable'] ) ) {
				$result = array(
					'status'       => 'failed',
					'available_at' => 0,
				);
			}
			Store::finish( $row, $result['status'], $delivery['code'], $result['available_at'], $now );
		}
	}
}
