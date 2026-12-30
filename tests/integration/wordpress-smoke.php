<?php
/**
 * Real WordPress/MySQL smoke test, run only in wp-env tests-cli.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Integration;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Modules\Webhooks\Dispatcher;
use Tagbridge\Modules\Webhooks\Queue;
use Tagbridge\Modules\Webhooks\Settings;
use Tagbridge\Platform\Delivery\Store;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'TAGBRIDGE_DELIVERY_SMOKE_TEST' ) || ! TAGBRIDGE_DELIVERY_SMOKE_TEST ) {
	exit( 1 );
}

/**
 * Fail loudly when a live WordPress assertion fails.
 *
 * @param bool   $condition Assertion condition.
 * @param string $message   Assertion details.
 * @return void
 * @throws \RuntimeException When an assertion fails.
 */
function tagbridge_smoke_assert( $condition, $message ) {
	if ( ! $condition ) {
		// CLI-only assertions use fixed developer messages, not browser output.
		throw new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}
}

if ( ! defined( 'TAGBRIDGE_VERSION' ) ) {
	\WP_CLI::error( 'Activate Tagbridge in the wp-env test site first.' );
}

$tagbridge_header = get_file_data( TAGBRIDGE_DIR . 'readme.txt', array( 'tested' => 'Tested up to' ) );
$tagbridge_wp     = get_bloginfo( 'version' );
tagbridge_smoke_assert( $tagbridge_header['tested'] === $tagbridge_wp || str_starts_with( $tagbridge_wp, $tagbridge_header['tested'] . '.' ), 'Installed WordPress version must match Tested up to.' );

$tagbridge_original = get_option( Options::OPTION_KEY, null );
tagbridge_smoke_assert( ! Options::is_module_enabled( 'webhooks' ) && empty( Store::recent( 'webhooks' ) ), 'Use an isolated test site with no active Webhooks deliveries.' );
$tagbridge_dest        = 'smoke';
$tagbridge_now         = time();
$tagbridge_fingerprint = str_repeat( 'a', 64 );
$tagbridge_id          = Event::generate_id();
$tagbridge_table       = $GLOBALS['wpdb']->prefix . 'tagbridge_outbox';
$tagbridge_requests    = array();

$tagbridge_http = static function ( $pre, $args, $url ) use ( &$tagbridge_requests ) {
	if ( 'https://webhook.example.invalid/smoke' !== $url ) {
		return new \WP_Error( 'tagbridge_test_blocked', 'Unexpected HTTP request.' );
	}
	$tagbridge_requests[] = $args;
	return array(
		'headers'  => array(),
		'body'     => '',
		'response' => array(
			'code'    => 1 === count( $tagbridge_requests ) ? 503 : 204,
			'message' => 'Smoke test',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};

add_filter( 'pre_http_request', $tagbridge_http, 10, 3 );

try {
	tagbridge_smoke_assert( Store::install(), 'Outbox table installation failed.' );
	Store::clear( $tagbridge_dest );

	// Uniqueness, atomic leases, lease recovery and stale-worker fencing.
	tagbridge_smoke_assert( Store::enqueue( $tagbridge_dest, $tagbridge_id, 'order_completed', '{"test":true}', $tagbridge_fingerprint, $tagbridge_now ), 'Enqueue failed.' );
	tagbridge_smoke_assert( Store::enqueue( $tagbridge_dest, $tagbridge_id, 'order_completed', '{"test":true}', $tagbridge_fingerprint, $tagbridge_now ), 'Duplicate enqueue failed.' );
	$tagbridge_first = Store::claim( $tagbridge_dest, $tagbridge_now );
	tagbridge_smoke_assert( is_array( $tagbridge_first ) && 1 === (int) $tagbridge_first['attempts'], 'First claim failed.' );
	tagbridge_smoke_assert( null === Store::claim( $tagbridge_dest, $tagbridge_now ), 'A duplicate or leased row was claimed.' );
	$tagbridge_second = Store::claim( $tagbridge_dest, $tagbridge_now + Store::LEASE_SECONDS );
	tagbridge_smoke_assert( is_array( $tagbridge_second ) && 2 === (int) $tagbridge_second['attempts'], 'Expired claim did not recover.' );
	tagbridge_smoke_assert( ! Store::finish( $tagbridge_first, 'accepted', 204, 0, $tagbridge_now ), 'Stale claim overwrote an active claim.' );
	tagbridge_smoke_assert( Store::finish( $tagbridge_second, 'accepted', 204, 0, $tagbridge_now + Store::LEASE_SECONDS ), 'Finishing valid claim failed.' );
	$tagbridge_receipt = Store::recent( $tagbridge_dest )[0];
	tagbridge_smoke_assert( 'accepted' === $tagbridge_receipt['status'] && ! isset( $tagbridge_receipt['payload'] ) && ! isset( $tagbridge_receipt['fingerprint'] ), 'Receipt exposed payload or incorrect status.' );

	// Real WP-Cron registration and real HTTP API with a deterministic mocked endpoint.
	update_option(
		Options::OPTION_KEY,
		array(
			'modules'  => array(
				'webhooks' => true,
				'posthog'  => false,
			),
			'webhooks' => array(
				'endpoint_url'           => 'https://webhook.example.invalid/smoke',
				'secret'                 => 'test-secret',
				'allow_private_endpoint' => true,
			),
		)
	);
	Options::flush_cache();
	Settings::flush_cache();
	GlobalSettings::flush_cache();
	Queue::register();
	tagbridge_smoke_assert( false !== wp_next_scheduled( Queue::HOOK ), 'Delivery cron not registered.' );

	$tagbridge_event  = new Event( Schema::ORDER_COMPLETED, array( 'order_id' => 101 ), array( 'source' => 'woocommerce' ) );
	$tagbridge_result = Dispatcher::send( $tagbridge_event );
	tagbridge_smoke_assert( $tagbridge_result['ok'] && empty( $tagbridge_requests ), 'Normal event delivery blocked on HTTP or failed to queue.' );
	Queue::run();
	$tagbridge_pending = Store::recent( 'webhooks' )[0];
	tagbridge_smoke_assert( 'queued' === $tagbridge_pending['status'] && 503 === (int) $tagbridge_pending['http_code'], 'HTTP 503 was not retried.' );

	// Fast-forward just this test delivery instead of sleeping for a minute.
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( $wpdb->prepare( "UPDATE {$tagbridge_table} SET available_at = %d WHERE destination = 'webhooks' AND event_id = %s", time(), $tagbridge_event->id() ) );
	Queue::run();
	$tagbridge_receipt = Store::recent( 'webhooks' )[0];
	tagbridge_smoke_assert( 'accepted' === $tagbridge_receipt['status'] && 2 === count( $tagbridge_requests ), 'Retry did not accept delivery.' );
	tagbridge_smoke_assert( $tagbridge_requests[0]['body'] === $tagbridge_requests[1]['body'], 'Retry changed the signed payload.' );
	tagbridge_smoke_assert( $tagbridge_event->id() === $tagbridge_requests[1]['headers']['X-Tagbridge-Id'], 'Retry changed the event ID.' );
	tagbridge_smoke_assert( Dispatcher::sign( $tagbridge_requests[1]['body'], 'test-secret' ) === $tagbridge_requests[1]['headers']['X-Tagbridge-Signature'], 'Retry signature is invalid.' );

	// A change to module settings invalidates the payload before any transmission.
	$tagbridge_new_event = new Event( Schema::ORDER_COMPLETED, array( 'order_id' => 102 ) );
	tagbridge_smoke_assert( Dispatcher::send( $tagbridge_new_event )['ok'], 'Second event did not queue.' );
	$tagbridge_config           = Settings::all();
	$tagbridge_config['secret'] = 'changed-secret';
	Options::save_module_data( 'webhooks', $tagbridge_config );
	Queue::run();
	tagbridge_smoke_assert( 'skipped' === Store::recent( 'webhooks' )[0]['status'] && 2 === count( $tagbridge_requests ), 'Config change failed to invalidate delivery.' );

	Options::set_module_enabled( 'webhooks', false );
	tagbridge_smoke_assert( empty( Store::recent( 'webhooks' ) ) && false === wp_next_scheduled( Queue::HOOK ), 'Disabling Webhooks did not clear deliveries and cron.' );
	\WP_CLI::success( 'WordPress ' . $tagbridge_wp . ': delivery schema, duplicate suppression, leases, retries, HMAC, invalidation and disable smoke tests passed.' );
} finally {
	remove_filter( 'pre_http_request', $tagbridge_http, 10 );
	Queue::stop();
	Store::clear( $tagbridge_dest );
	if ( null === $tagbridge_original ) {
		delete_option( Options::OPTION_KEY );
	} else {
		update_option( Options::OPTION_KEY, $tagbridge_original );
	}
}
