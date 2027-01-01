<?php
/**
 * Atomic, expiring WooCommerce lifecycle delivery claim.
 *
 * @package Tagbridge\Platform
 */

namespace Tagbridge\Platform\Events\Sources;

/**
 * Serialize keyed lifecycle callbacks across workers and both Woo order stores.
 *
 * A non-autoloaded options row is acquired with a database unique-key insert.
 * The expiry permits recovery after a crashed request; release is token-scoped
 * so an expired owner cannot remove a replacement claim. The actual event id
 * and destination deduplication remain necessary for external delivery retries.
 */
final class OrderDeliveryClaim {

	/**
	 * Claim lifetime in seconds.
	 *
	 * @var int
	 */
	const TTL = 300;

	/**
	 * Database connection.
	 *
	 * @var object
	 */
	private $db;

	/**
	 * Site-local claim key.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Unique owner token.
	 *
	 * @var string
	 */
	private $token;

	/**
	 * Constructor.
	 *
	 * @param object $db Database connection.
	 * @param string $key Option name.
	 * @param string $token Unique owner token.
	 */
	private function __construct( $db, $key, $token ) {
		$this->db    = $db;
		$this->key   = $key;
		$this->token = $token;
	}

	/**
	 * Acquire the claim, or return null when held by another callback.
	 *
	 * @param int    $order_id Order id.
	 * @param string $occurrence Unique lifecycle marker.
	 * @param object $db WordPress database connection.
	 * @throws \RuntimeException On a database failure.
	 * @return self|null
	 */
	public static function acquire( $order_id, $occurrence, $db ) {
		if ( ! is_object( $db ) || ! isset( $db->options ) || $order_id <= 0 || '' === $occurrence ) {
			return null;
		}
		$key   = 'tagbridge_wc_claim_' . hash( 'sha256', $order_id . ':' . $occurrence );
		$now   = time();
		$token = ( $now + self::TTL ) . ':' . bin2hex( random_bytes( 16 ) );

		// Do not use the WP option/object cache for a cross-worker lock. The
		// options table's unique option_name index makes acquisition atomic.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Atomic private lock row; trusted wpdb table identifier.
		$acquired = $db->query(
			$db->prepare(
				"INSERT IGNORE INTO {$db->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$key,
				$token
			)
		);
		if ( 0 === $acquired ) {
			$acquired = $db->query(
				$db->prepare(
					"UPDATE {$db->options} SET option_value = %s WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= %d",
					$token,
					$key,
					$now
				)
			);
		}
		// The previous owner may release between INSERT IGNORE and the
		// expiry CAS. Try the unique-key insert once more; an active
		// replacement still wins and cannot be overwritten.
		if ( 0 === $acquired ) {
			$acquired = $db->query(
				$db->prepare(
					"INSERT IGNORE INTO {$db->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					$key,
					$token
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $acquired ) {
			throw new \RuntimeException( 'Order claim database write failed.' );
		}
		return 1 === $acquired ? new self( $db, $key, $token ) : null;
	}

	/**
	 * Fence stale workers before each durable change, even in the same second.
	 *
	 * @return bool
	 */
	public function renew() {
		$now  = time();
		$next = ( $now + self::TTL ) . ':' . bin2hex( random_bytes( 16 ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Atomic compare-and-swap on the site options table.
		$changed = $this->db->query(
			$this->db->prepare(
				"UPDATE {$this->db->options} SET option_value = %s WHERE option_name = %s AND option_value = %s AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) > %d",
				$next,
				$this->key,
				$this->token,
				$now
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 1 !== $changed ) {
			return false;
		}
		$this->token = $next;
		return true;
	}

	/**
	 * Release only this owner's claim, even after expiry and reacquisition.
	 *
	 * @return void
	 */
	public function release() {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Atomic private lock row; trusted wpdb table identifier.
		$deleted = $this->db->query(
			$this->db->prepare(
				"DELETE FROM {$this->db->options} WHERE option_name = %s AND option_value = %s",
				$this->key,
				$this->token
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $deleted ) {
			error_log( 'Tagbridge: unable to release WooCommerce claim; expiry will recover it.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
