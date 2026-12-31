<?php
/**
 * WordPress privacy gate for consent, role exclusions, and Do Not Track.
 *
 * @package Tagbridge\Platform
 */

namespace Tagbridge\Platform\Privacy;

use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Settings\GlobalSettings;

/**
 * Central privacy evaluator for all integration modules.
 */
final class PrivacyGate {

	/**
	 * Register plugin integration with the WordPress Consent API.
	 *
	 * @return void
	 */
	public static function register() {
		if ( defined( 'TAGBRIDGE_FILE' ) ) {
			add_filter( 'wp_consent_api_registered_' . plugin_basename( TAGBRIDGE_FILE ), '__return_true' );
		}
		NativeConsent::register();
	}

	/**
	 * Whether the WordPress Consent API plugin/function is available.
	 *
	 * @return bool
	 */
	public static function is_consent_api_active() {
		$active = function_exists( 'wp_has_consent' );

		/**
		 * Filter whether the WordPress Consent API is considered active.
		 *
		 * @param bool $active Whether wp_has_consent() is available.
		 */
		return (bool) apply_filters( 'tagbridge_consent_api_active', $active );
	}

	/**
	 * Select the site-wide consent source. Never combine different providers.
	 *
	 * @return string native, external, or unavailable.
	 */
	public static function consent_provider() {
		$choice = GlobalSettings::all()['consent_provider'];
		if ( 'native' === $choice ) {
			return 'native';
		}
		if ( self::is_consent_api_active() && function_exists( 'wp_has_consent' ) ) {
			// The API alone returns true for all categories without a consent type.
			// Require an actual opt-in/opt-out policy from the external provider.
			$type = function_exists( 'wp_get_consent_type' ) ? wp_get_consent_type() : false;
			if ( in_array( $type, array( 'optin', 'optout' ), true ) ) {
				return 'external';
			}
			// A provider may be installed but not configured for this request.
			// Avoid competing banners if it registered a consent-type callback.
			if ( 'external' === $choice || has_filter( 'wp_get_consent_type' ) ) {
				return 'unavailable';
			}
		}
		return 'external' === $choice ? 'unavailable' : 'native';
	}

	/**
	 * Whether consent can be recorded without silently granting it.
	 *
	 * @return bool
	 */
	public static function has_consent_provider() {
		return 'unavailable' !== self::consent_provider();
	}

	/**
	 * Whether the current visitor has granted consent for a category.
	 *
	 * Missing consent providers cannot establish consent.
	 *
	 * @param string $category Consent category slug.
	 * @return bool
	 */
	public static function has_consent( $category ) {
		$provider = self::consent_provider();
		if ( 'native' === $provider ) {
			return NativeConsent::has_consent( $category );
		}
		return 'external' === $provider && true === wp_has_consent( (string) $category );
	}

	/**
	 * Whether a user (or the current logged-in visitor) has an excluded role.
	 *
	 * @param object|null $user Optional WP_User object. Defaults to current user.
	 * @return bool
	 */
	public static function is_user_excluded( $user = null ) {
		if ( null === $user && function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) {
			$user = wp_get_current_user();
		}

		$roles    = ( is_object( $user ) && isset( $user->roles ) && is_array( $user->roles ) ) ? $user->roles : array();
		$excluded = Policy::is_role_excluded( $roles, GlobalSettings::excluded_roles() );

		/**
		 * Filter whether the given user is excluded from Tagbridge tracking.
		 *
		 * @param bool        $excluded Whether the user is excluded.
		 * @param object|null $user     The WordPress user object, or null for guests.
		 */
		return (bool) apply_filters( 'tagbridge_is_user_excluded', $excluded, $user );
	}

	/**
	 * Whether Do Not Track is enabled in settings and signaled by the request.
	 *
	 * @return bool
	 */
	public static function is_dnt_blocked() {
		if ( ! GlobalSettings::respect_dnt() ) {
			return false;
		}

		foreach ( array( 'HTTP_DNT', 'HTTP_SEC_GPC' ) as $header ) {
			if ( isset( $_SERVER[ $header ] ) && is_string( $_SERVER[ $header ] ) && Policy::is_dnt_enabled( sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * List consent categories that are currently denied for this request.
	 *
	 * Used to snapshot consent state on WooCommerce checkout orders when order
	 * completion later fires asynchronously from an admin or webhook context.
	 *
	 * @return string[]
	 */
	public static function denied_consent_categories() {
		if ( Policy::CONSENT_OFF === GlobalSettings::consent_mode() ) {
			return array();
		}

		$denied = array();
		foreach ( ConsentCategory::all() as $category ) {
			if ( ! self::has_consent( $category ) ) {
				$denied[] = $category;
			}
		}

		return $denied;
	}

	/**
	 * Evaluate the effective tracking decision for a module's consent category.
	 *
	 * @param string      $category Consent category slug.
	 * @param object|null $user     Optional WP_User to evaluate instead of current user.
	 * @return array{allowed:bool,cookieless:bool,reason:string}
	 */
	public static function decision( $category = ConsentCategory::STATISTICS, $user = null ) {
		if ( self::is_user_excluded( $user ) ) {
			$decision = array(
				'allowed'    => false,
				'cookieless' => false,
				'reason'     => 'role_excluded',
			);
		} elseif ( self::is_dnt_blocked() ) {
			$decision = array(
				'allowed'    => false,
				'cookieless' => false,
				'reason'     => 'dnt',
			);
		} else {
			$api_active  = self::has_consent_provider();
			$has_consent = self::has_consent( $category );
			$eval        = Policy::evaluate_consent(
				GlobalSettings::consent_mode(),
				$api_active,
				$has_consent
			);

			if ( empty( $eval['allowed'] ) ) {
				$reason = 'consent_denied';
			} elseif ( ! empty( $eval['cookieless'] ) ) {
				$reason = 'cookieless_consent';
			} else {
				$reason = 'ok';
			}

			$decision = array(
				'allowed'    => ! empty( $eval['allowed'] ),
				'cookieless' => ! empty( $eval['cookieless'] ),
				'reason'     => $reason,
			);
		}

		/**
		 * Filter the privacy decision for a consent category.
		 *
		 * @param array{allowed:bool,cookieless:bool,reason:string} $decision Privacy evaluation result.
		 * @param string                                          $category Consent category slug.
		 * @param object|null                                     $user     Evaluated WP_User or null.
		 */
		return (array) apply_filters( 'tagbridge_privacy_decision', $decision, $category, $user );
	}
}
