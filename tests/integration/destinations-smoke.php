<?php
/**
 * WordPress/MySQL shared destination integration smoke test.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Integration;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Modules\Alerts\Module as Alerts;
use Tagbridge\Modules\Alerts\Message;
use Tagbridge\Modules\Klaviyo\Module as Klaviyo;
use Tagbridge\Modules\Klaviyo\Payload;
use Tagbridge\Platform\Delivery\Destination;
use Tagbridge\Platform\Delivery\Store;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'TAGBRIDGE_DELIVERY_SMOKE_TEST' ) || ! TAGBRIDGE_DELIVERY_SMOKE_TEST || ! defined( 'TAGBRIDGE_VERSION' ) || function_exists( 'wp_has_consent' ) ) {
	exit( 1 );
}

require __DIR__ . '/fixtures/marketing-consent.php';

/** Fail an isolated CLI assertion.
 *
 * @param bool   $condition Result.
 * @param string $message Failure.
 * @return void
 * @throws \RuntimeException On failure.
 */
function tagbridge_destinations_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test only.
	}
}

$tagbridge_ids = array( 'slack-alerts', 'discord-alerts', 'klaviyo' );
foreach ( $tagbridge_ids as $tagbridge_id ) {
	tagbridge_destinations_assert( empty( Store::recent( $tagbridge_id ) ), 'Use an isolated test site without existing deliveries.' );
}
tagbridge_destinations_assert( ! Options::is_module_enabled( Alerts::ID ) && ! Options::is_module_enabled( Klaviyo::ID ), 'Use an isolated test site with alerts and Klaviyo disabled.' );

$tagbridge_old      = get_option( Options::OPTION_KEY, null );
$tagbridge_requests = array();
$tagbridge_mock     = static function ( $pre, $args, $url ) use ( &$tagbridge_requests ) {
	$responses = array(
		'https://hooks.slack.com/services/TTEST/BTEST/synthetic' => array( 200, 'ok' ),
		'https://discord.com/api/webhooks/12345/synthetic?wait=true' => array( 200, '{"id":"test-message"}' ),
		'https://a.klaviyo.com/api/events' => array( 202, '' ),
	);
	if ( ! isset( $responses[ $url ] ) ) {
		return new \WP_Error( 'tagbridge_test_blocked', 'Unexpected HTTP request.' );
	}
	$tagbridge_requests[] = $url;
	return array(
		'headers'  => array(),
		'body'     => $responses[ $url ][1],
		'response' => array(
			'code'    => $responses[ $url ][0],
			'message' => 'Mocked response',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $tagbridge_mock, 10, 3 );
try {
	$tagbridge_settings = array(
		'modules'   => array(
			'posthog'   => false,
			Alerts::ID  => true,
			Klaviyo::ID => true,
		),
		'global'    => array( 'consent_mode' => 'off' ),
		Alerts::ID  => array(
			'slack'   => array( 'url' => 'https://hooks.slack.com/services/TTEST/BTEST/synthetic' ),
			'discord' => array( 'url' => 'https://discord.com/api/webhooks/12345/synthetic' ),
		),
		Klaviyo::ID => array( 'private_key' => 'pk_synthetic_test_key' ),
	);
	update_option( Options::OPTION_KEY, $tagbridge_settings );
	Options::flush_cache();
	GlobalSettings::flush_cache();
	$tagbridge_event = new Event(
		Schema::ORDER_COMPLETED,
		array(
			'order_id' => 42,
			'value'    => 25,
			'currency' => 'USD',
		)
	);
	foreach ( array( 'slack', 'discord' ) as $tagbridge_provider ) {
		$tagbridge_dest = Alerts::destination( $tagbridge_provider );
		$tagbridge_dest->register();
		tagbridge_destinations_assert( $tagbridge_dest->enqueue( $tagbridge_event, Message::payload( $tagbridge_provider, $tagbridge_event ) ), 'Could not enqueue provider alert.' );
	}
	tagbridge_destinations_assert( empty( $tagbridge_requests ), 'Alert enqueue made a synchronous request.' );
	foreach ( array( 'slack', 'discord' ) as $tagbridge_provider ) {
		Alerts::destination( $tagbridge_provider )->run();
		$tagbridge_receipts = Store::recent( $tagbridge_provider . '-alerts' );
		tagbridge_destinations_assert( 'accepted' === $tagbridge_receipts[0]['status'], 'Alert provider acknowledgement missing.' );
	}
	$tagbridge_dest     = Klaviyo::destination();
	$tagbridge_payloads = Payload::map( $tagbridge_event, 'synthetic@example.test', false );
	$tagbridge_payload  = reset( $tagbridge_payloads );
	tagbridge_destinations_assert( ! $tagbridge_dest->enqueue( $tagbridge_event, $tagbridge_payload ), 'Klaviyo accepted consent-Off event.' );
	$tagbridge_settings['global']['consent_mode'] = 'require';
	update_option( Options::OPTION_KEY, $tagbridge_settings );
	Options::flush_cache();
	GlobalSettings::flush_cache();
	$tagbridge_dest->register();
	$GLOBALS['tagbridge_test_marketing_consent'] = false;
	tagbridge_destinations_assert( ! $tagbridge_dest->enqueue( $tagbridge_event, $tagbridge_payload ), 'Klaviyo accepted denied consent.' );
	$GLOBALS['tagbridge_test_marketing_consent'] = true;
	tagbridge_destinations_assert( $tagbridge_dest->enqueue( $tagbridge_event, $tagbridge_payload ) && 2 === count( $tagbridge_requests ), 'Klaviyo enqueue was not asynchronous.' );
	$tagbridge_dest->run();
	$tagbridge_receipts = Store::recent( 'klaviyo' );
	tagbridge_destinations_assert( 'accepted' === $tagbridge_receipts[0]['status'] && 3 === count( $tagbridge_requests ), 'Klaviyo did not accept mocked 202.' );
	Options::set_module_enabled( Alerts::ID, false );
	Options::set_module_enabled( Klaviyo::ID, false );
	foreach ( $tagbridge_ids as $tagbridge_id ) {
		tagbridge_destinations_assert( empty( Store::recent( $tagbridge_id ) ) && false === wp_next_scheduled( Destination::hook( $tagbridge_id ) ), 'Disabling a module did not clear its destination.' );
	}
	\WP_CLI::success( 'Slack, Discord and Klaviyo: asynchronous delivery, acknowledgement, strict marketing consent and disable smoke tests passed.' );
} finally {
	remove_filter( 'pre_http_request', $tagbridge_mock, 10 );
	foreach ( $tagbridge_ids as $tagbridge_id ) {
		Destination::stop( $tagbridge_id );
	}
	if ( null === $tagbridge_old ) {
		delete_option( Options::OPTION_KEY );
	} else {
		update_option( Options::OPTION_KEY, $tagbridge_old );
	}
}
