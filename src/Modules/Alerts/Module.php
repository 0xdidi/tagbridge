<?php
/**
 * Slack and Discord operational alerts module.
 *
 * @package Tagbridge\Modules\Alerts
 */

namespace Tagbridge\Modules\Alerts;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Platform\Delivery\Destination;
use Tagbridge\Platform\Modules\ConfigurableModule;
use Tagbridge\Platform\Modules\EventSubscriberInterface;

/** Independent destinations using the shared background queue. */
final class Module implements ConfigurableModule, EventSubscriberInterface {

	const ID = 'slack';

	/**
	 * Stable module identifier.
	 *
	 * @return string
	 */
	public function id() {
		return self::ID;
	}

	/**
	 * Module label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Slack & Discord Alerts', 'tagbridge' );
	}

	/**
	 * Module description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Send privacy-minimized order, payment and registration alerts to Slack and Discord.', 'tagbridge' );
	}

	/**
	 * Icon path.
	 *
	 * @return string
	 */
	public function icon() {
		return 'assets/icons/slack.svg';
	}

	/**
	 * Category.
	 *
	 * @return string
	 */
	public function category() {
		return 'automation';
	}

	/**
	 * Consent category.
	 *
	 * @return string
	 */
	public function consent_category() {
		return ConsentCategory::FUNCTIONAL;
	}

	/**
	 * Create the queue for one provider.
	 *
	 * @param string $provider Provider.
	 * @return Destination
	 */
	public static function destination( $provider ) {
		return new Destination(
			$provider . '-alerts',
			self::ID,
			ConsentCategory::FUNCTIONAL,
			false,
			static function () use ( $provider ) {
				return Settings::valid_url( $provider, Settings::all()[ $provider ]['url'] ?? '' );
			},
			static function ( $event ) use ( $provider ) {
				return ! empty( Settings::all()[ $provider ]['events'][ $event ] );
			},
			static function ( $row ) use ( $provider ) {
				return Transport::deliver( $provider, $row['payload'] );
			},
			settings_scope: static function ( array $stored ) use ( $provider ) {
				return Settings::normalize( $stored )[ $provider ];
			}
		);
	}

	/**
	 * Register each queue.
	 *
	 * @return void
	 */
	public function boot() {
		foreach ( Settings::providers() as $provider ) {
			self::destination( $provider )->register();
		}
	}

	/**
	 * Dispatch independently to each configured destination.
	 *
	 * @param Event $event Event.
	 * @return bool
	 */
	public function handle_event( Event $event ) {
		$accepted = false;
		foreach ( Settings::providers() as $provider ) {
			$payload = Message::payload( $provider, $event );
			if ( null !== $payload ) {
				$accepted = self::destination( $provider )->enqueue( $event, $payload ) || $accepted;
			}
		}
		return $accepted;
	}

	/**
	 * Default configuration.
	 *
	 * @return array
	 */
	public function default_settings() {
		return Settings::defaults();
	}

	/**
	 * Sanitize submitted settings.
	 *
	 * @param array $raw Raw input.
	 * @return array
	 */
	public function sanitize( array $raw ) {
		return Settings::sanitize( $raw );
	}

	/**
	 * Validate provider URLs before saving.
	 *
	 * @param array $sanitized Validated configuration candidate.
	 * @return array
	 */
	public function before_save( array $sanitized ) {
		foreach ( Settings::providers() as $provider ) {
			$url = $sanitized[ $provider ]['url'] ?? '';
			if ( '' !== $url && ! Settings::valid_url( $provider, $url ) ) {
				return array(
					'ok'      => false,
					'message' => __( 'Use the HTTPS incoming webhook URL from Slack or Discord. Other hosts, redirects, custom paths and query parameters are not supported.', 'tagbridge' ),
				);
			}
		}
		return array(
			'ok'      => true,
			'message' => __( 'Alert settings saved.', 'tagbridge' ),
		);
	}

	/**
	 * Whether at least one provider is configured.
	 *
	 * @return bool
	 */
	public function is_configured() {
		foreach ( Settings::providers() as $provider ) {
			if ( Settings::valid_url( $provider, Settings::all()[ $provider ]['url'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Render settings.
	 *
	 * @return void
	 */
	public function render_settings() {
		SettingsPanel::render();
	}
}
