<?php
/**
 * Request HTTP context helpers (visitor IP and user agent).
 *
 * @package Tagbridge\Platform
 */

namespace Tagbridge\Platform\Http;

/**
 * Resolves proxy-safe client IP addresses and sanitized user-agent strings.
 */
final class RequestContext {

	/**
	 * Check a first-party POST with a custom non-simple request header.
	 *
	 * @param array  $server Request headers.
	 * @param string $home Site URL.
	 * @param string $header Required custom header key.
	 * @return bool
	 */
	public static function same_origin_post( array $server, $home, $header ) {
		if ( 'POST' !== ( $server['REQUEST_METHOD'] ?? '' ) || '1' !== ( $server[ $header ] ?? '' ) ) {
			return false;
		}
		$parts = wp_parse_url( $home );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) ) {
			return false;
		}
		$origin   = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$provided = $server['HTTP_ORIGIN'] ?? '';
		if ( '' !== $provided && ( ! is_string( $provided ) || $origin !== $provided ) ) {
			return false;
		}
		return in_array( $server['HTTP_SEC_FETCH_SITE'] ?? 'same-origin', array( 'same-origin', 'none' ), true );
	}

	/**
	 * Resolve the visitor IP across CDNs and reverse proxies.
	 *
	 * @param array<string,mixed>|null $server Optional server array (defaults to $_SERVER).
	 * @return string Validated IP address, or '' if unavailable.
	 */
	public static function client_ip( $server = null ) {
		$server = is_array( $server ) ? $server : $_SERVER;

		/**
		 * Filter the resolved visitor IP for server-side events.
		 *
		 * @param string              $ip     Resolved IP ('' if undetermined).
		 * @param array<string,mixed> $server Server request headers.
		 */
		$override = apply_filters( 'tagbridge_server_event_ip', '', $server );
		if ( is_string( $override ) && '' !== $override ) {
			$override = trim( $override );
			if ( false !== filter_var( $override, FILTER_VALIDATE_IP ) ) {
				return $override;
			}
		}

		$remote = isset( $server['REMOTE_ADDR'] ) && is_string( $server['REMOTE_ADDR'] ) ? trim( $server['REMOTE_ADDR'] ) : '';

		/**
		 * Select one forwarding header from a verified, trusted reverse proxy.
		 *
		 * The default trusts no incoming forwarding headers. Only return a
		 * header when the immediate peer is trusted and overwrites or appends it.
		 *
		 * @param string $header Empty string or an allowed server header key.
		 * @param string $remote Immediate peer address.
		 * @param array  $server Request headers.
		 */
		$header = apply_filters( 'tagbridge_trusted_proxy_header', '', $remote, $server );
		if ( in_array( $header, array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ), true ) && isset( $server[ $header ] ) && is_string( $server[ $header ] ) ) {
			$parts = 'HTTP_X_FORWARDED_FOR' === $header ? explode( ',', $server[ $header ] ) : array( $server[ $header ] );
			// The trusted proxy must append the actual preceding peer as the
			// rightmost entry; never trust a client-supplied earlier hop.
			$candidate = trim( end( $parts ) );
			if ( false !== filter_var( $candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return $candidate;
			}
		}

		if ( false !== filter_var( $remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return $remote;
		}

		return '';
	}

	/**
	 * Sanitized browser User-Agent header, or '' if absent.
	 *
	 * @param array<string,mixed>|null $server Optional server array (defaults to $_SERVER).
	 * @return string
	 */
	public static function user_agent( $server = null ) {
		$server = is_array( $server ) ? $server : $_SERVER;
		if ( empty( $server['HTTP_USER_AGENT'] ) || ! is_string( $server['HTTP_USER_AGENT'] ) ) {
			return '';
		}

		return sanitize_text_field( wp_unslash( $server['HTTP_USER_AGENT'] ) );
	}
}
