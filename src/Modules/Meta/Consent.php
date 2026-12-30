<?php
/**
 * Strict marketing consent for Meta.
 *
 * @package Tagbridge\Modules\Meta
 */

namespace Tagbridge\Modules\Meta;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;

/** Meta never inherits permissive tracking or cookieless mode. */
final class Consent {

	/**
	 * Whether a consent provider and explicit consent mode are configured.
	 *
	 * @return bool
	 */
	public static function available() {
		return Policy::CONSENT_OFF !== GlobalSettings::consent_mode() && PrivacyGate::is_consent_api_active();
	}

	/**
	 * Require marketing consent at capture.
	 *
	 * @param Event|null $event Optional normalized event.
	 * @return bool
	 */
	public static function allowed( ?Event $event = null ) {
		if ( ! self::available() ) {
			return false;
		}
		if ( $event && ( $event->context( 'excluded', false ) || $event->context( 'cookieless', false ) ) ) {
			return false;
		}
		if ( $event && $event->context( 'skip_session_consent', false ) ) {
			$denied = $event->context( 'denied_consent_categories' );
			return is_array( $denied ) && ! in_array( ConsentCategory::MARKETING, $denied, true );
		}
		$result = PrivacyGate::decision( ConsentCategory::MARKETING, $event ? $event->context( 'wp_user' ) : null );
		return ! empty( $result['allowed'] ) && empty( $result['cookieless'] ) && PrivacyGate::has_consent( ConsentCategory::MARKETING );
	}
}
