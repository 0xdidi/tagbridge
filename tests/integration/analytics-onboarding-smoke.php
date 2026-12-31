<?php
/**
 * Real WordPress setup and queued analytics regression smoke tests.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Integration;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Modules\GA4\Module as GA4;
use Tagbridge\Modules\GA4\Settings as GA4Settings;
use Tagbridge\Modules\PostHog\Module as PostHog;
use Tagbridge\Modules\PostHog\Settings as PostHogSettings;
use Tagbridge\Modules\PostHog\Events\Dispatcher;
use Tagbridge\Platform\Admin\Onboarding;
use Tagbridge\Platform\Delivery\Destination;
use Tagbridge\Platform\Delivery\Store;
use Tagbridge\Platform\Plugin;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'TAGBRIDGE_DELIVERY_SMOKE_TEST' ) || ! TAGBRIDGE_DELIVERY_SMOKE_TEST || ! defined( 'TAGBRIDGE_VERSION' ) ) {
	exit( 1 );
}

/**
 * Assert a CLI-only test condition.
 *
 * @param bool   $condition Result.
 * @param string $message Failure message.
 * @return void
 * @throws \RuntimeException On failure.
 */
function tagbridge_analytics_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test only.
	}
}

$tagbridge_old = get_option( Options::OPTION_KEY, null );
tagbridge_analytics_assert( empty( Store::recent( 'ga4' ) ) && empty( Store::recent( 'posthog' ) ) && ! GA4Settings::is_mp_configured() && ! PostHogSettings::is_configured(), 'Use an isolated unconfigured test site.' );
$tagbridge_requests = array();
$tagbridge_mock     = static function ( $pre, $args, $url ) use ( &$tagbridge_requests ) {
	if ( ! str_starts_with( $url, 'https://www.google-analytics.com/mp/collect?' ) && 'https://us.i.posthog.com/i/v0/e/' !== $url ) {
		return new \WP_Error( 'tagbridge_test_blocked', 'Unexpected HTTP request.' );
	}
	$tagbridge_requests[] = array(
		'url'  => $url,
		'args' => $args,
	);
	return array(
		'headers'  => array(),
		'body'     => str_contains( $url, 'posthog.com' ) ? '{"status":1}' : '',
		'response' => array(
			'code'    => str_contains( $url, 'posthog.com' ) ? 200 : 204,
			'message' => 'Mocked response',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $tagbridge_mock, 10, 3 );
try {
	delete_option( Options::OPTION_KEY );
	Options::flush_cache();
	$tagbridge_registry = Plugin::instance()->registry();
	$tagbridge_wizard   = new Onboarding( $tagbridge_registry );
	ob_start();
	$tagbridge_wizard->render();
	$tagbridge_html = ob_get_clean();
	tagbridge_analytics_assert( str_contains( $tagbridge_html, 'Which tools do you use?' ) && str_contains( $tagbridge_html, 'tagbridge_tools[]' ), 'Fresh tool selection did not render.' );
	$tagbridge_settings            = Onboarding::apply_selection( array(), $tagbridge_registry->ids(), array( 'ga4', 'posthog' ), array( 'posthog' ) );
	$tagbridge_settings['ga4']     = array(
		'measurement_id' => 'G-SYNTHETIC',
		'api_secret'     => 'synthetic-ga4-secret',
	);
	$tagbridge_settings['posthog'] = array( 'project_api_key' => 'phc_synthetic_key' );
	$tagbridge_settings['global']  = array( 'consent_mode' => 'off' );
	update_option( Options::OPTION_KEY, $tagbridge_settings );
	Options::flush_cache();
	GlobalSettings::flush_cache();
	GA4Settings::flush_cache();
	PostHogSettings::flush_cache();
	ob_start();
	$tagbridge_wizard->render();
	$tagbridge_html = ob_get_clean();
	tagbridge_analytics_assert( str_contains( $tagbridge_html, 'Connect your tools' ), 'Configured checklist did not render.' );
	tagbridge_analytics_assert( str_contains( $tagbridge_html, 'page=tagbridge-integration-ga4' ) && str_contains( $tagbridge_html, 'page=tagbridge-integration-posthog' ) && ! str_contains( $tagbridge_html, 'module=ga4' ), 'Configured checklist did not use canonical integration URLs.' );
	tagbridge_analytics_assert( ! str_contains( $tagbridge_html, 'synthetic-ga4-secret' ) && ! str_contains( $tagbridge_html, 'phc_synthetic_key' ), 'Configured checklist exposed connection credentials.' );
	tagbridge_analytics_assert( Options::is_module_enabled( 'ga4' ) && Options::is_module_enabled( 'posthog' ) && ! Options::is_module_enabled( 'meta-capi' ), 'Tool selection enabled an unselected module.' );

	$tagbridge_event = new Event(
		Schema::ORDER_COMPLETED,
		array(
			'order_id' => 42,
			'value'    => 25,
			'currency' => 'USD',
		),
		array(
			'order_id'             => 42,
			'skip_session_consent' => true,
		)
	);
	$tagbridge_ga    = GA4::destination();
	$tagbridge_ph    = PostHog::destination();
	$tagbridge_ga->register();
	$tagbridge_ph->register();
	$tagbridge_ga_payload = GA4::payload( $tagbridge_event );
	$tagbridge_ph_payload = ( new Dispatcher() )->payload( $tagbridge_event, 'wc_order_42', false );
	tagbridge_analytics_assert( is_array( $tagbridge_ga_payload ) && $tagbridge_ga->enqueue( $tagbridge_event, $tagbridge_ga_payload ) && $tagbridge_ph->enqueue( $tagbridge_event, $tagbridge_ph_payload ) && empty( $tagbridge_requests ), 'Analytics did not enqueue asynchronously.' );
	$tagbridge_ga->run();
	$tagbridge_ph->run();
	tagbridge_analytics_assert( 2 === count( $tagbridge_requests ) && 'accepted' === Store::recent( 'ga4' )[0]['status'] && 'accepted' === Store::recent( 'posthog' )[0]['status'], 'Analytics HTTP receipt missing.' );
	$tagbridge_ph_sent = json_decode( $tagbridge_requests[1]['args']['body'], true );
	tagbridge_analytics_assert( $tagbridge_ph_sent['uuid'] === $tagbridge_ph_payload['uuid'] && $tagbridge_ph_sent['timestamp'] === $tagbridge_ph_payload['timestamp'], 'PostHog lost its stable occurrence identity.' );

	$tagbridge_lost = new Event( Schema::ORDER_COMPLETED, array( 'order_id' => 43 ) );
	$tagbridge_now  = time();
	Store::enqueue( 'ga4', $tagbridge_lost->id(), $tagbridge_lost->name(), '{}', $tagbridge_ga->fingerprint(), $tagbridge_now );
	Store::claim( 'ga4', $tagbridge_now, false );
	Store::prune( 'ga4', $tagbridge_now + Store::LEASE_SECONDS + 1, false );
	tagbridge_analytics_assert( 'failed' === Store::recent( 'ga4' )[0]['status'] && null === Store::claim( 'ga4', $tagbridge_now + Store::LEASE_SECONDS + 1, false ), 'GA4 ambiguous expired claim was retryable.' );

	Options::set_module_enabled( 'ga4', false );
	Options::set_module_enabled( 'posthog', false );
	tagbridge_analytics_assert( empty( Store::recent( 'ga4' ) ) && empty( Store::recent( 'posthog' ) ), 'Disabling analytics did not clear queues.' );
	\WP_CLI::success( 'Onboarding tool selection, secret-safe checklist, GA4 and PostHog queues and ambiguous lease handling passed.' );
} finally {
	remove_filter( 'pre_http_request', $tagbridge_mock, 10 );
	Destination::stop( 'ga4' );
	Destination::stop( 'posthog' );
	if ( null === $tagbridge_old ) {
		delete_option( Options::OPTION_KEY );
	} else {
		update_option( Options::OPTION_KEY, $tagbridge_old );
	}
}
