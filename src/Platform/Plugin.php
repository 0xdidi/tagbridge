<?php
/**
 * Main plugin controller.
 *
 * @package Tagbridge
 */

namespace Tagbridge\Platform;

use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Modules\Clarity\Module as ClarityModule;
use Tagbridge\Modules\Alerts\Module as AlertsModule;
use Tagbridge\Platform\Delivery\Destination;
use Tagbridge\Modules\GA4\Module as GA4Module;
use Tagbridge\Modules\Intercom\Module as IntercomModule;
use Tagbridge\Modules\Klaviyo\Module as KlaviyoModule;
use Tagbridge\Modules\Meta\Module as MetaModule;
use Tagbridge\Modules\Meta\Queue as MetaQueue;
use Tagbridge\Modules\PostHog\Module as PostHogModule;
use Tagbridge\Modules\Plausible\Module as PlausibleModule;
use Tagbridge\Modules\Webhooks\Module as WebhooksModule;
use Tagbridge\Modules\Webhooks\Queue as WebhookQueue;
use Tagbridge\Platform\Admin\Notices;
use Tagbridge\Platform\Admin\SettingsPage;
use Tagbridge\Platform\Events\EventBus;
use Tagbridge\Platform\Events\Sources\FormsSource;
use Tagbridge\Platform\Events\Sources\WooCommerceSource;
use Tagbridge\Platform\Events\Sources\WordPressSource;
use Tagbridge\Platform\Modules\Registry;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\Options;

/**
 * Wires the plugin together on init.
 *
 * Intentionally thin: it builds the module registry, registers the admin shell
 * and notices, and boots only the integration modules the site owner enabled.
 * A disabled module's runtime classes are never loaded.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether init() has already run, to guard against double-boot.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * The module registry.
	 *
	 * @var Registry|null
	 */
	private $registry = null;

	/**
	 * Shared platform event bus.
	 *
	 * @var EventBus|null
	 */
	private $event_bus = null;

	/**
	 * Get the shared instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor for the singleton.
	 */
	private function __construct() {}

	/**
	 * The integration module manifest: id => metadata + class.
	 *
	 * Uses literal string keys and ::class references (which PHP resolves at
	 * compile time without triggering the autoloader), so a disabled module's
	 * files are never loaded on normal requests.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function manifest() {
		$manifest = array(
			'posthog'   => array(
				'class'            => PostHogModule::class,
				'default'          => false,
				'label'            => static function () {
					return __( 'PostHog', 'tagbridge' );
				},
				'description'      => static function () {
					return __( 'Send pageviews, autocapture, identity, and server-side events to PostHog.', 'tagbridge' );
				},
				'category'         => 'analytics',
				'consent_category' => ConsentCategory::STATISTICS,
				'icon'             => 'assets/icons/posthog.svg',
			),
			'webhooks'  => array(
				'class'            => WebhooksModule::class,
				'default'          => true,
				'label'            => static function () {
					return __( 'Webhooks', 'tagbridge' );
				},
				'description'      => static function () {
					return __( 'Send signed JSON event payloads to Zapier, Make, n8n, or your own endpoint.', 'tagbridge' );
				},
				'category'         => 'automation',
				'consent_category' => ConsentCategory::FUNCTIONAL,
				'icon'             => 'assets/icons/webhooks.svg',
			),
			'ga4'       => array(
				'class'            => GA4Module::class,
				'default'          => false,
				'label'            => static function () {
					return __( 'Google Analytics 4', 'tagbridge' );
				},
				'description'      => static function () {
					return __( 'Client gtag.js, server-side Measurement Protocol for WooCommerce, and Consent Mode v2.', 'tagbridge' );
				},
				'category'         => 'analytics',
				'consent_category' => ConsentCategory::STATISTICS,
				'icon'             => 'assets/icons/ga4.svg',
			),
			'meta-capi' => array(
				'class'            => MetaModule::class,
				'default'          => false,
				'label'            => static function () {
					return __( 'Meta Pixel & Conversions API', 'tagbridge' );
				},
				'description'      => static function () {
					return __( 'Meta Pixel pageviews and queued server-side WooCommerce conversions with marketing consent.', 'tagbridge' );
				},
				'category'         => 'ads',
				'consent_category' => ConsentCategory::MARKETING,
				'icon'             => 'assets/icons/meta-capi.svg',
			),
			'slack'     => array(
				'class'            => AlertsModule::class,
				'default'          => false,
				'label'            => static function () {
					return __( 'Slack & Discord Alerts', 'tagbridge' );
				},
				'description'      => static function () {
					return __( 'Send privacy-minimized order, payment and registration alerts to Slack and Discord.', 'tagbridge' );
				},
				'category'         => 'automation',
				'consent_category' => ConsentCategory::FUNCTIONAL,
				'icon'             => 'assets/icons/slack.svg',
			),
			'klaviyo'   => array(
				'class'            => KlaviyoModule::class,
				'default'          => false,
				'label'            => static function () {
					return __( 'Klaviyo', 'tagbridge' );
				},
				'description'      => static function () {
					return __( 'Sync consented WooCommerce checkout, paid order and product events to Klaviyo profiles.', 'tagbridge' );
				},
				'category'         => 'crm',
				'consent_category' => ConsentCategory::MARKETING,
				'icon'             => 'assets/icons/klaviyo.svg',
			),
			'plausible' => array(
				'class'            => PlausibleModule::class,
				'default'          => false,
				'label'            => static function () {
					return __( 'Plausible Analytics', 'tagbridge' );
				},
				'description'      => static function () {
					return __( 'Lightweight browser analytics with consent-aware public pageviews, product goals and an optional same-origin proxy.', 'tagbridge' );
				},
				'category'         => 'analytics',
				'consent_category' => ConsentCategory::STATISTICS,
				'icon'             => 'assets/icons/plausible.svg',
			),
			'intercom'  => array(
				'class'            => IntercomModule::class,
				'default'          => false,
				'label'            => static function () {
					return __( 'Intercom', 'tagbridge' );
				},
				'description'      => static function () {
					return __( 'Support Messenger with consent-aware guest sessions and signed logged-in identity.', 'tagbridge' );
				},
				'category'         => 'support',
				'consent_category' => ConsentCategory::FUNCTIONAL,
				'icon'             => 'assets/icons/intercom.svg',
			),
			'clarity'   => array(
				'class'            => ClarityModule::class,
				'default'          => false,
				'label'            => static function () {
					return __( 'Microsoft Clarity', 'tagbridge' );
				},
				'description'      => static function () {
					return __( 'Heatmaps and session recordings with user identity, WordPress tags, and consent gating.', 'tagbridge' );
				},
				'category'         => 'analytics',
				'consent_category' => ConsentCategory::STATISTICS,
				'icon'             => 'assets/icons/clarity.svg',
			),
		);

		/**
		 * Filter the integration module manifest.
		 *
		 * @param array<string,array<string,mixed>> $manifest Module manifest.
		 */
		return (array) apply_filters( 'tagbridge_module_manifest', $manifest );
	}

	/**
	 * The module registry, built once per request.
	 *
	 * @return Registry
	 */
	public function registry() {
		if ( null === $this->registry ) {
			$this->registry = new Registry( $this->manifest() );
		}
		return $this->registry;
	}

	/**
	 * The shared event bus, built once per request.
	 *
	 * @return EventBus
	 */
	public function event_bus() {
		if ( null === $this->event_bus ) {
			$this->event_bus = new EventBus();
		}
		return $this->event_bus;
	}

	/**
	 * Initialise the plugin. Runs on plugins_loaded.
	 *
	 * @return void
	 */
	public function init() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		PrivacyGate::register();
		Options::maybe_migrate_autoload();
		Options::maybe_migrate_module_defaults();
		add_action( 'switch_blog', array( self::class, 'flush_site_caches' ) );
		add_action( 'template_redirect', array( self::class, 'protect_personalized_page' ), 0 );

		$registry = $this->registry();

		( new SettingsPage( $registry ) )->register();
		( new Notices( $registry ) )->register();

		$bus = $this->event_bus();
		$registry->boot_enabled( $bus );

		if ( $bus->has_subscribers() ) {
			( new WordPressSource( $bus ) )->register();
			( new WooCommerceSource( $bus ) )->register();
			( new FormsSource( $bus ) )->register();
		}
	}

	/**
	 * Static request caches must not leak settings across multisite blog switches.
	 * Only flush modules already loaded for this request.
	 *
	 * @return void
	 */
	public static function flush_site_caches() {
		\Tagbridge\Platform\Settings\Options::flush_cache();
		\Tagbridge\Platform\Settings\GlobalSettings::flush_cache();
		foreach ( array( \Tagbridge\Modules\PostHog\Settings::class, \Tagbridge\Modules\GA4\Settings::class, \Tagbridge\Modules\Clarity\Settings::class, \Tagbridge\Modules\Webhooks\Settings::class, \Tagbridge\Modules\PostHog\Flags\Evaluator::class ) as $class ) {
			if ( class_exists( $class, false ) ) {
				$class::flush_cache();
			}
		}
	}

	/**
	 * Avoid caching personalized identity and WooCommerce session markup.
	 *
	 * @return void
	 */
	public static function protect_personalized_page() {
		$personalized = is_user_logged_in();
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( is_string( $name ) && 0 === strpos( $name, 'wp_woocommerce_session_' ) ) {
				$personalized = true;
				break;
			}
		}
		if ( ! $personalized ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Cache plugin convention.
		}
		nocache_headers();
	}

	/**
	 * Activation callback. Kept side-effect-free and safe to re-run.
	 *
	 * @return void
	 */
	public static function activate() {}

	/**
	 * Deactivation callback.
	 *
	 * @param bool $network_deactivating Whether the network is deactivating the plugin.
	 * @return void
	 */
	public static function deactivate( $network_deactivating = false ) {
		if ( $network_deactivating && is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				WebhookQueue::stop();
				MetaQueue::stop();
				Destination::stop( 'slack-alerts' );
				Destination::stop( 'discord-alerts' );
				Destination::stop( 'klaviyo' );
				Destination::stop( 'ga4' );
				Destination::stop( 'posthog' );
				restore_current_blog();
			}
		} else {
			WebhookQueue::stop();
			MetaQueue::stop();
				Destination::stop( 'slack-alerts' );
				Destination::stop( 'discord-alerts' );
				Destination::stop( 'klaviyo' );
				Destination::stop( 'ga4' );
				Destination::stop( 'posthog' );
		}
	}
}
