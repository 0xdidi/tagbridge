<?php
/**
 * Published-release upgrade regression, only in the disposable CI site.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Integration;

use Tagbridge\Platform\Settings\Options;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Core\Privacy\ConsentCategory;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}
if ( ! defined( 'TAGBRIDGE_DELIVERY_SMOKE_TEST' ) || ! TAGBRIDGE_DELIVERY_SMOKE_TEST ) {
	\WP_CLI::error( 'Missing disposable test-site guard constant.' );
}
if ( ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ) {
	\WP_CLI::error( 'External HTTP must be blocked for this fixture.' );
}
if ( ! defined( 'TAGBRIDGE_VERSION' ) ) {
	\WP_CLI::error( 'Tagbridge plugin was not loaded by WordPress.' );
}

$tagbridge_phase = $args[0] ?? '';
if ( 'seed' === $tagbridge_phase ) {
	if ( '0.5.0' !== TAGBRIDGE_VERSION ) {
		\WP_CLI::error( 'The published plugin must be active before upgrade.' );
	}
	\WP_CLI::log( 'Published version verified; seeding disabled destination settings.' );
	// All destinations disabled. The fixture is not a real credential.
	Options::set_module_enabled( 'posthog', false );
	Options::set_module_enabled( 'ga4', false );
	Options::set_module_enabled( 'clarity', false );
	Options::set_module_enabled( 'webhooks', false );
	Options::save_module_data(
		'ga4',
		array(
			'measurement_id' => 'G-SYNTHETIC',
			'api_secret'     => 'synthetic+secret/=?&',
		)
	);
	\WP_CLI::log( 'Destination settings saved; seeding legacy consent settings.' );
	GlobalSettings::save(
		array(
			'consent_mode'   => 'require',
			'respect_dnt'    => true,
			'excluded_roles' => array( 'administrator' ),
		)
	);
	if ( 'require' !== GlobalSettings::consent_mode() ) {
		\WP_CLI::error( 'Legacy consent setting was not saved.' );
	}
	update_option( 'tagbridge_qa_legacy_snapshot', Options::all(), false );
	\WP_CLI::success( 'Published 0.5.0 active; seeded legacy settings.' );
	return;
}

if ( 'verify' !== $tagbridge_phase || ( $args[1] ?? '' ) !== TAGBRIDGE_VERSION || '0.5.0' === TAGBRIDGE_VERSION ) {
	\WP_CLI::error( 'Expected candidate plugin version not active.' );
}
$tagbridge_snapshot = get_option( 'tagbridge_qa_legacy_snapshot', false );
$tagbridge_current  = Options::all();
if ( ! is_array( $tagbridge_snapshot ) ) {
	\WP_CLI::error( 'Legacy snapshot missing.' );
}
foreach ( $tagbridge_snapshot as $tagbridge_key => $tagbridge_value ) {
	if ( 'global' === $tagbridge_key ) {
		foreach ( $tagbridge_value as $tagbridge_setting => $tagbridge_expected ) {
			if ( ( $tagbridge_current['global'][ $tagbridge_setting ] ?? null ) !== $tagbridge_expected ) {
				\WP_CLI::error( 'Legacy global settings changed during upgrade.' );
			}
		}
	} elseif ( ( $tagbridge_current[ $tagbridge_key ] ?? null ) !== $tagbridge_value ) {
		\WP_CLI::error( 'Legacy module settings or credentials changed during upgrade.' );
	}
}
if ( 'external' !== GlobalSettings::all()['consent_provider'] || 'unavailable' !== PrivacyGate::consent_provider() || PrivacyGate::has_consent( ConsentCategory::STATISTICS ) ) {
	\WP_CLI::error( 'Existing site unexpectedly opted into native consent or granted analytics consent.' );
}
delete_option( 'tagbridge_qa_legacy_snapshot' );
\WP_CLI::success( 'Published 0.5.0 upgraded to ' . TAGBRIDGE_VERSION . '; retained settings, disabled destinations, secret punctuation and external consent policy.' );
