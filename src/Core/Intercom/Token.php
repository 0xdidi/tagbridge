<?php
/**
 * Intercom Messenger security JWT signing.
 *
 * @package Tagbridge\Core
 */

namespace Tagbridge\Core\Intercom;

/** Minimal HS256 token scoped to a verified user. */
final class Token {

	/**
	 * Sign a short-lived token, never accepting an arbitrary claim from a client.
	 *
	 * @param string $user_id Site-scoped user ID.
	 * @param string $secret Messenger security secret.
	 * @param int    $now Current time.
	 * @param array  $context Optional allowlisted commerce context.
	 * @return string
	 */
	public static function sign( $user_id, $secret, $now, array $context = array() ) {
		if ( '' === $user_id || '' === $secret ) {
			return '';
		}
		$head       = self::base64url(
			(string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Core is WordPress-independent.
				array(
					'alg' => 'HS256',
					'typ' => 'JWT',
				)
			)
		);
		$attributes = array();
		if ( isset( $context['tagbridge_order_count'] ) && is_int( $context['tagbridge_order_count'] ) && $context['tagbridge_order_count'] >= 0 ) {
			$attributes['tagbridge_order_count'] = $context['tagbridge_order_count'];
		}
		if ( in_array( $context['tagbridge_last_order_status'] ?? '', array( 'none', 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' ), true ) ) {
			$attributes['tagbridge_last_order_status'] = $context['tagbridge_last_order_status'];
		}
		$claims        = self::base64url(
			(string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Core is WordPress-independent.
				array(
					'user_id' => $user_id,
					'iat'     => $now,
					'exp'     => $now + 900,
				) + $attributes
			)
		);
		$signing_input = $head . '.' . $claims;
		return $signing_input . '.' . self::base64url( hash_hmac( 'sha256', $signing_input, $secret, true ) );
	}

	/**
	 * Base64url-encode binary data without padding.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function base64url( $value ) {
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT requires base64url encoding.
	}
}
