<?php
/**
 * Durable local delivery outbox and metadata-only receipt storage.
 *
 * @package Tagbridge\Platform
 */

namespace Tagbridge\Platform\Delivery;

use Tagbridge\Core\Delivery\RetryPolicy;
use Tagbridge\Core\Events\Event;

// Custom table operations require direct prepared queries; no object-cache copies
// of mutable queue rows are used. The table name comes from WordPress's prefix.
// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/** One queue per WordPress site, shared by opted-in delivery modules. */
final class Store {

	const SCHEMA_OPTION = 'tagbridge_outbox_schema';
	const SCHEMA        = '1';
	const MAX_ROWS      = 5000;
	const MAX_BYTES     = 65536;
	const LEASE_SECONDS = 120;
	const RECEIPT_AGE   = 604800;

	/**
	 * Site-specific outbox table name.
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'tagbridge_outbox';
	}

	/**
	 * Whether the outbox schema was installed for this site.
	 *
	 * @return bool
	 */
	public static function ready() {
		return self::SCHEMA === get_option( self::SCHEMA_OPTION, '' );
	}

	/**
	 * Install the table lazily on first use, including upgrades and multisite.
	 *
	 * @return bool
	 */
	public static function install() {
		if ( self::ready() ) {
			return true;
		}
		global $wpdb;
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				destination varchar(32) NOT NULL,
				event_id varchar(64) NOT NULL,
				event_name varchar(64) NOT NULL,
				payload longtext NOT NULL,
				fingerprint char(64) NOT NULL,
				status varchar(16) NOT NULL,
				attempts smallint unsigned NOT NULL DEFAULT 0,
				http_code smallint unsigned NOT NULL DEFAULT 0,
				available_at bigint unsigned NOT NULL,
				lease_until bigint unsigned NOT NULL DEFAULT 0,
				lease_token char(36) NOT NULL DEFAULT '',
				created_at bigint unsigned NOT NULL,
				updated_at bigint unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY destination_event (destination,event_id),
				KEY due (destination,status,available_at),
				KEY leases (destination,status,lease_until),
				KEY history (destination,updated_at)
			) {$collate};"
		);

		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return false;
		}
		update_option( self::SCHEMA_OPTION, self::SCHEMA, false );
		return true;
	}

	/**
	 * Persist a bounded destination-ready event. Duplicate IDs are no-ops.
	 *
	 * @param string $destination Destination module id.
	 * @param string $event_id    Stable event id.
	 * @param string $event_name  Event name.
	 * @param string $payload     Encoded, allowlisted destination payload.
	 * @param string $fingerprint Configuration fingerprint.
	 * @param int    $now         Current timestamp.
	 * @return bool
	 */
	public static function enqueue( $destination, $event_id, $event_name, $payload, $fingerprint, $now ) {
		if (
			! preg_match( '/^[a-z0-9_-]{1,32}$/D', $destination ) ||
			! preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $event_id ) ||
			! preg_match( '/^[a-z0-9_-]{1,64}$/D', $event_name ) ||
			! preg_match( '/^[a-f0-9]{64}$/D', $fingerprint ) ||
			'' === $payload || strlen( $payload ) > self::MAX_BYTES ||
			! self::install()
		) {
			return false;
		}
		global $wpdb;

		// Bound queue growth without evicting pending deliveries. The soft cap
		// may be briefly exceeded by simultaneous producers.
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}tagbridge_outbox WHERE destination = %s", $destination ) );
		if ( null === $count ) {
			return false;
		}
		if ( (int) $count >= self::MAX_ROWS ) {
			// Prefer delivery capacity to keeping old terminal receipts.
			$removed = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->prefix}tagbridge_outbox WHERE destination = %s AND status IN ('accepted','failed','skipped') ORDER BY updated_at ASC,id ASC LIMIT 100",
					$destination
				)
			);
			if ( ! $removed || (int) $count - $removed >= self::MAX_ROWS ) {
				return false;
			}
		}

		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}tagbridge_outbox
				(destination,event_id,event_name,payload,fingerprint,status,available_at,created_at,updated_at)
				VALUES (%s,%s,%s,%s,%s,'queued',%d,%d,%d)
				ON DUPLICATE KEY UPDATE id = id",
				$destination,
				$event_id,
				$event_name,
				$payload,
				$fingerprint,
				$now,
				$now,
				$now
			)
		);
		return false !== $result;
	}

	/**
	 * Atomically claim one due row. Expired worker leases are recoverable.
	 *
	 * @param string $destination Destination module id.
	 * @param int    $now         Current timestamp.
	 * @param bool   $recover_leases Recover expired worker claims.
	 * @return array|null
	 */
	public static function claim( $destination, $now, $recover_leases = true ) {
		if ( ! self::ready() ) {
			return null;
		}
		global $wpdb;
		$token = Event::generate_id();

		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}tagbridge_outbox
				SET status = 'processing', attempts = attempts + 1, lease_token = %s,
				    lease_until = %d, updated_at = %d
				WHERE destination = %s AND created_at > %d AND attempts < %d
				AND ((status = 'queued' AND available_at <= %d) OR (status = 'processing' AND lease_until <= %d AND %d = 1))
				ORDER BY available_at ASC, id ASC LIMIT 1",
				$token,
				$now + self::LEASE_SECONDS,
				$now,
				$destination,
				$now - RetryPolicy::MAX_AGE,
				RetryPolicy::MAX_ATTEMPTS,
				$now,
				$now,
				$recover_leases ? 1 : 0
			)
		);
		if ( 1 !== $claimed ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}tagbridge_outbox WHERE destination = %s AND lease_token = %s", $destination, $token ), ARRAY_A );
	}

	/**
	 * Finish a claim. A stale or invalidated worker may not alter the receipt.
	 *
	 * @param array  $row          Claimed row.
	 * @param string $status       accepted, failed, skipped or queued for retry.
	 * @param int    $code         HTTP status, or zero.
	 * @param int    $available_at Next attempt timestamp.
	 * @param int    $now          Current timestamp.
	 * @return bool
	 */
	public static function finish( array $row, $status, $code, $available_at, $now ) {
		if ( ! in_array( $status, array( 'accepted', 'failed', 'skipped', 'queued' ), true ) ) {
			return false;
		}
		global $wpdb;
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}tagbridge_outbox SET status = %s, http_code = %d, available_at = %d, updated_at = %d,
				lease_until = 0, lease_token = '',
				payload = CASE WHEN %s = 'queued' THEN payload ELSE '' END,
				fingerprint = CASE WHEN %s = 'queued' THEN fingerprint ELSE '' END
				WHERE id = %d AND status = 'processing' AND lease_token = %s",
				$status,
				$code,
				$available_at,
				$now,
				$status,
				$status,
				(int) $row['id'],
				$row['lease_token']
			)
		);
		return 1 === $result;
	}

	/**
	 * Expire old jobs (or exhausted stale leases) and delete old receipts.
	 *
	 * @param string $destination Destination module id.
	 * @param int    $now         Current timestamp.
	 * @param bool   $recover_leases Recover expired worker claims.
	 * @return void
	 */
	public static function prune( $destination, $now, $recover_leases = true ) {
		if ( ! self::ready() ) {
			return;
		}
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}tagbridge_outbox SET status = 'failed', payload = '', fingerprint = '', lease_token = '', lease_until = 0, updated_at = %d
				WHERE destination = %s AND status IN ('queued','processing') AND (status = 'queued' OR lease_until <= %d)
				AND (created_at <= %d OR attempts >= %d OR (status = 'processing' AND %d = 0))",
				$now,
				$destination,
				$now,
				$now - RetryPolicy::MAX_AGE,
				RetryPolicy::MAX_ATTEMPTS,
				$recover_leases ? 1 : 0
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}tagbridge_outbox WHERE destination = %s AND status IN ('accepted','failed','skipped') AND updated_at <= %d",
				$destination,
				$now - self::RECEIPT_AGE
			)
		);
	}

	/**
	 * Cancel queued work after a configuration or privacy change.
	 *
	 * @param string $destination Destination module id.
	 * @param int    $now         Current timestamp.
	 * @return void
	 */
	public static function invalidate( $destination, $now ) {
		if ( ! self::ready() ) {
			return;
		}
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}tagbridge_outbox SET status = 'skipped', payload = '', fingerprint = '', lease_token = '', lease_until = 0, updated_at = %d
				WHERE destination = %s AND status IN ('queued','processing')",
				$now,
				$destination
			)
		);
	}

	/**
	 * Remove records when an integration is disabled.
	 *
	 * @param string $destination Destination module id.
	 * @return void
	 */
	public static function clear( $destination ) {
		if ( self::ready() ) {
			global $wpdb;
			$wpdb->delete( self::table(), array( 'destination' => $destination ), array( '%s' ) );
		}
	}

	/**
	 * Recent metadata-only activity. Never select the stored payload or fingerprint.
	 *
	 * @param string $destination Destination module id.
	 * @return array[]
	 */
	public static function recent( $destination ) {
		if ( ! self::ready() ) {
			return array();
		}
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT event_id,event_name,status,attempts,http_code,updated_at FROM {$wpdb->prefix}tagbridge_outbox
				WHERE destination = %s ORDER BY updated_at DESC,id DESC LIMIT 20",
				$destination
			),
			ARRAY_A
		);
	}
}
