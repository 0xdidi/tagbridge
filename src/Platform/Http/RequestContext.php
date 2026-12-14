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
	 * Whether forwarding headers may be trusted for this request.
	 *
	 * CF-Connecting-IP / X-Real-IP / X-Forwarded-For are plain request
	 * headers: any direct visitor can spoof them. They are only honoured
	 * when REMOTE_ADDR is a private/reserved address (the request reached
	 * PHP through a local reverse proxy or CDN tunnel) or when the site
	 * owner explicitly opts in via the tagbridge_trust_proxy_headers
	 * filter (e.g. a public-IP load balancer that strips inbound copies
	 * of these headers).
	 *
	 * @param array<string,mixed> $server Server request headers.
	 * @return bool
	 */
	public static function trusts_proxy_headers( array $server ) {
		$remote  = isset( $server['REMOTE_ADDR'] ) && is_string( $server['REMOTE_ADDR'] ) ? trim( $server['REMOTE_ADDR'] ) : '';
		$trusted = '' !== $remote
			&& false !== filter_var( $remote, FILTER_VALIDATE_IP )
			&& false === filter_var( $remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );

		/**
		 * Filter whether proxy forwarding headers are trusted.
		 *
		 * @param bool                $trusted Whether REMOTE_ADDR looks like a local proxy.
		 * @param array<string,mixed> $server  Server request headers.
		 */
		return (bool) apply_filters( 'tagbridge_trust_proxy_headers', $trusted, $server );
	}

	/**
	 * Whether a candidate IP is a usable public visitor address.
	 *
	 * @param string $candidate Candidate IP address.
	 * @return bool
	 */
	private static function is_public_ip( $candidate ) {
		return false !== filter_var( $candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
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

		if ( self::trusts_proxy_headers( $server ) ) {
			foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP' ) as $header ) {
				if ( empty( $server[ $header ] ) || ! is_string( $server[ $header ] ) ) {
					continue;
				}
				$candidate = trim( sanitize_text_field( wp_unslash( $server[ $header ] ) ) );
				if ( self::is_public_ip( $candidate ) ) {
					return $candidate;
				}
			}

			if ( ! empty( $server['HTTP_X_FORWARDED_FOR'] ) && is_string( $server['HTTP_X_FORWARDED_FOR'] ) ) {
				$parts     = array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $server['HTTP_X_FORWARDED_FOR'] ) ) ) );
				$count     = count( $parts );
				$candidate = $count >= 2 ? $parts[ $count - 2 ] : $parts[0];
				if ( self::is_public_ip( $candidate ) ) {
					return $candidate;
				}
			}
		}

		if ( ! empty( $server['REMOTE_ADDR'] ) && is_string( $server['REMOTE_ADDR'] ) ) {
			$remote = trim( sanitize_text_field( wp_unslash( $server['REMOTE_ADDR'] ) ) );
			if ( self::is_public_ip( $remote ) ) {
				return $remote;
			}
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
