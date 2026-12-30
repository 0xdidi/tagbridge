<?php
/**
 * Real WordPress/MySQL Meta delivery smoke test, using a mocked endpoint.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Integration;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Modules\Meta\Module;
use Tagbridge\Modules\Meta\Queue;
use Tagbridge\Modules\Meta\Transport;
use Tagbridge\Platform\Delivery\Store;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'TAGBRIDGE_DELIVERY_SMOKE_TEST' ) || ! TAGBRIDGE_DELIVERY_SMOKE_TEST || ! defined( 'TAGBRIDGE_VERSION' ) || function_exists( 'wp_has_consent' ) ) {
	exit( 1 );
}

require __DIR__ . '/fixtures/marketing-consent.php';

/**
 * Fail on a failed assertion.
 *
 * @param bool   $condition Assertion.
 * @param string $message Test message.
 * @return void
 * @throws \RuntimeException When a check fails.
 */
function tagbridge_meta_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test only.
	}
}

$tagbridge_old = get_option( Options::OPTION_KEY, null );
tagbridge_meta_assert( ! Options::is_module_enabled( Module::ID ) && empty( Store::recent( Module::ID ) ), 'Use an isolated test site without active Meta deliveries.' );

$tagbridge_http_requests = array();
$tagbridge_http_mock     = static function ( $pre, $args, $url ) use ( &$tagbridge_http_requests ) {
	if ( 'https://graph.facebook.com/' . Transport::API_VERSION . '/123456789/events' !== $url ) {
		return new \WP_Error( 'tagbridge_test_blocked', 'Unexpected HTTP request.' );
	}
	$tagbridge_http_requests[] = $args;
	return array(
		'headers'  => array(),
		'body'     => 1 === count( $tagbridge_http_requests ) ? '{"events_received":0}' : '{"events_received":1}',
		'response' => array(
			'code'    => 200,
			'message' => 'Mocked Meta response',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};

add_filter( 'pre_http_request', $tagbridge_http_mock, 10, 3 );
$tagbridge_post = 0;

try {
	$tagbridge_post = wp_insert_post(
		array(
			'post_title'  => 'Synthetic Meta smoke test',
			'post_status' => 'publish',
		)
	);
	tagbridge_meta_assert( $tagbridge_post > 0, 'Could not create test post.' );
	update_option(
		Options::OPTION_KEY,
		array(
			'modules'  => array(
				Module::ID => true,
				'posthog'  => false,
			),
			'global'   => array( 'consent_mode' => 'require' ),
			Module::ID => array(
				'pixel_id'        => '123456789',
				'access_token'    => 'synthetic_access_token',
				'test_event_code' => 'TEST123',
			),
		)
	);
	Options::flush_cache();
	GlobalSettings::flush_cache();
	Queue::register();
	tagbridge_meta_assert( false !== wp_next_scheduled( Queue::HOOK ), 'Meta cron registration failed.' );

	// No real network traffic. Only synthetic browser context is used.
	$_SERVER['REMOTE_ADDR']                      = '8.8.8.8';
	$_SERVER['HTTP_USER_AGENT']                  = 'Tagbridge synthetic browser';
	$GLOBALS['tagbridge_test_marketing_consent'] = false;
	$tagbridge_event                             = new Event(
		Schema::PRODUCT_VIEWED,
		array(
			'product_id' => $tagbridge_post,
			'price'      => 15,
			'currency'   => 'USD',
		)
	);
	tagbridge_meta_assert( ! Queue::enqueue( $tagbridge_event ) && empty( Store::recent( Module::ID ) ), 'Denied marketing consent did not block queuing.' );

	$GLOBALS['tagbridge_test_marketing_consent'] = true;
	tagbridge_meta_assert( Queue::enqueue( $tagbridge_event ) && empty( $tagbridge_http_requests ), 'Meta event did not queue asynchronously.' );
	Queue::run();
	$tagbridge_receipt = Store::recent( Module::ID )[0];
	tagbridge_meta_assert( 'failed' === $tagbridge_receipt['status'], 'HTTP 200 without event acknowledgement was incorrectly accepted.' );
	$tagbridge_next = new Event(
		Schema::PRODUCT_VIEWED,
		array(
			'product_id' => $tagbridge_post,
			'price'      => 15,
			'currency'   => 'USD',
		)
	);
	tagbridge_meta_assert( Queue::enqueue( $tagbridge_next ), 'Second event did not queue.' );
	Queue::run();
	$tagbridge_receipt = Store::recent( Module::ID )[0];
	tagbridge_meta_assert( 'accepted' === $tagbridge_receipt['status'] && 2 === count( $tagbridge_http_requests ), 'Acknowledged event was not accepted.' );
	$tagbridge_payload = json_decode( $tagbridge_http_requests[1]['body'], true );
	tagbridge_meta_assert( 'TEST123' === $tagbridge_payload['test_event_code'] && $tagbridge_next->id() === $tagbridge_payload['data'][0]['event_id'], 'Test code or event ID missing.' );
	tagbridge_meta_assert( 'Bearer synthetic_access_token' === $tagbridge_http_requests[1]['headers']['Authorization'] && ! str_contains( $tagbridge_http_requests[1]['body'], 'synthetic_access_token' ), 'Token was not isolated from the payload.' );

	$tagbridge_third = new Event( Schema::PRODUCT_VIEWED, array( 'product_id' => $tagbridge_post ) );
	tagbridge_meta_assert( Queue::enqueue( $tagbridge_third ), 'Third event did not queue.' );
	$tagbridge_settings                 = Options::module_data( Module::ID );
	$tagbridge_settings['access_token'] = 'rotated_token';
	Options::save_module_data( Module::ID, $tagbridge_settings );
	Queue::run();
	tagbridge_meta_assert( 'skipped' === Store::recent( Module::ID )[0]['status'] && 2 === count( $tagbridge_http_requests ), 'Settings change did not invalidate Meta boundary.' );
	Options::set_module_enabled( Module::ID, false );
	tagbridge_meta_assert( empty( Store::recent( Module::ID ) ) && false === wp_next_scheduled( Queue::HOOK ), 'Disabling Meta did not clear delivery work.' );

	\WP_CLI::success( 'Meta: strict consent, asynchronous queue, acknowledgement, Test Events, credential isolation, configuration invalidation and disable smoke tests passed.' );
} finally {
	remove_filter( 'pre_http_request', $tagbridge_http_mock, 10 );
	Queue::stop();
	if ( $tagbridge_post > 0 ) {
		wp_delete_post( $tagbridge_post, true );
	}
	if ( null === $tagbridge_old ) {
		delete_option( Options::OPTION_KEY );
	} else {
		update_option( Options::OPTION_KEY, $tagbridge_old );
	}
}
