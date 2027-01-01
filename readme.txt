=== Tagbridge – Analytics, Tracking & Webhooks ===
Contributors: mcgreat
Tags: analytics, posthog, google-analytics, clarity, webhooks
Requires at least: 5.8
Tested up to: 7.0
Requires PHP: 8.2
Stable tag: 0.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Modular analytics, tracking, and webhooks for WordPress. Connect PostHog, Google Analytics 4, Microsoft Clarity, and Webhooks with one privacy layer.

== Description ==

Tagbridge is a modular analytics, tracking, and automation platform for WordPress. Connect **PostHog**, **Google Analytics 4**, **Microsoft Clarity**, and **Webhooks** from a single Integrations Hub, configure consent and privacy rules once across your whole site, and send clean browser and server-side events from WordPress, forms, and WooCommerce without touching code.

Every integration is self-contained and lazy-loaded. Disabled integrations load zero runtime code, enqueue zero scripts, and make zero external requests.

Tagbridge is an independent, open-source project. It is not affiliated with, endorsed by, or sponsored by PostHog, Google, Microsoft, or any other listed service. Third-party product names and logos belong to their respective owners and are used solely to identify the services Tagbridge integrates with.

= Live integrations =

* **PostHog:** Connect to PostHog Cloud (US or EU) or a self-hosted / reverse-proxy host with live key validation. Control pageviews, autocapture, heatmaps, session recording (with input and WooCommerce customer detail masking), optional JavaScript error capture, person profiles, cookieless mode, identity stitching, server-side events, live `tagbridge_test_event` diagnostics, and server-evaluated Feature Flags via the Gutenberg block or `[tagbridge_flag]` shortcode.
* **Google Analytics 4 (GA4):** Load `gtag.js` with cache-safe Google Consent Mode v2 synchronized to the WordPress Consent API, optional hashed User-ID, automatic `_ga` client-ID stitching into WooCommerce HPOS order meta, and server-side Measurement Protocol delivery (`purchase`, `refund`, `begin_checkout`, `view_item`, `add_to_cart`, `view_cart`, `login`, `sign_up`, `generate_lead`) with a built-in `/debug/mp/collect` validation check.
* **Microsoft Clarity:** Load Clarity heatmaps and session recordings with cache-safe WordPress Consent API gating (`clarity("consent", ...)`), optional hashed `clarity("identify")`, custom WordPress/WooCommerce session tags (`user_role`, `post_type`, `cart_items`), and `_clck`/`_clsk` cookie registration.
* **Webhooks:** Send normalized JSON event payloads with optional HMAC-SHA256 signing (`X-Tagbridge-Signature`) to Zapier, Make, n8n, or your own HTTPS endpoint, with per-event switches, delivery status, and a live test delivery button.

= Shared event sources =

Tagbridge captures WordPress, form, and ecommerce activity once through a shared `EventBus` and fans each normalized event out to every enabled integration:

* **WordPress Core:** User login and user registration.
* **Forms:** Contact Form 7, WPForms, and Gravity Forms submissions (`form_submitted`, with form provider, ID, and name only, never raw field PII).
* **WooCommerce (optional):** HPOS-safe and Block Checkout-compatible tracking for `product_viewed`, `product_added_to_cart`, `cart_viewed`, `checkout_started`, `order_completed`, `order_refunded`, `order_cancelled`, and `payment_failed` with idempotent order/refund capture and customer-safe privacy snapshots.

= Built-in privacy and consent =

Configure global rules once under **Privacy & Settings** and apply them consistently across every browser script and server-side event:

* **WordPress Consent API:** Choose `Off`, `Require consent` (blocks scripts and server events until consent is granted and reacts to live consent updates), or `Cookieless until consent` (runs anonymously in memory without person identification until consent is granted).
* **Do Not Track:** Optionally suppress browser and server-side tracking when a visitor sends a `DNT: 1` header.
* **Exclude user roles:** Skip tracking for selected WordPress roles (such as administrators or editors).
* **Page-cache safe:** Consent checks run in the browser against live WP Consent API state rather than baking visitor consent into cached HTML.

= Coming soon =

Browse upcoming modules inside the Integrations Hub and optionally enable local in-WordPress launch alerts (**Notify me**, stored locally with zero external requests):

* Meta Pixel & Conversions API
* Klaviyo
* Plausible Analytics
* Intercom
* Slack & Discord Alerts

== Installation ==

1. Install and activate **Tagbridge** from Plugins -> Add New (or upload `tagbridge.zip`).
2. In the WordPress admin, open **Tagbridge** to view the **Integrations Hub**.
3. **Webhooks** is enabled by default (and sends nothing until you save an endpoint URL). Toggle on any analytics integrations you want to use (**PostHog**, **Google Analytics 4**, or **Microsoft Clarity**) and click **Configure**.
4. Enter each integration's credentials and save. Built-in connection checks confirm your setup before or right after saving.
5. Open **Privacy & Settings** to configure WordPress Consent API mode, Do Not Track, and excluded user roles across all enabled integrations.

== Frequently Asked Questions ==

= Is Tagbridge affiliated with PostHog, Google, or Microsoft? =

No. Tagbridge is an independent, open-source project and is not affiliated with, endorsed by, or sponsored by PostHog, Google, Microsoft, or any other third-party service.

= Do disabled integrations slow down my site? =

No. Each integration is lazy-loaded. Disabled integrations never instantiate their classes, never enqueue scripts, and make zero network requests.

= How does consent and cookie handling work? =

Under **Privacy & Settings**, you can integrate with the WordPress Consent API (`Off`, `Require consent`, or `Cookieless until consent`), respect `DNT: 1` headers, and exclude specific user roles. Consent enforcement is page-cache safe across PostHog, Google Analytics 4 (Google Consent Mode v2), and Microsoft Clarity (`clarity("consent", ...)`).

= Which form plugins and ecommerce setups are supported? =

Tagbridge automatically listens to **Contact Form 7**, **WPForms**, **Gravity Forms**, and **WooCommerce** (including HPOS and Block Checkout) when active, with zero extra add-ons required.

= Does PostHog work with self-hosted instances or a reverse proxy? =

Yes. Choose **Self-hosted or reverse proxy** in PostHog settings and enter your host URL. Both `posthog-js` and server-side events route through that host.

= Can I send WordPress and WooCommerce events to Zapier, Make, n8n, or my own API? =

Yes. **Webhooks** is enabled by default and sends nothing until an endpoint is saved. Open **Webhooks**, enter your HTTPS endpoint URL (and an optional HMAC-SHA256 signing secret), pick the events you want to forward, and click **Send test webhook** to verify delivery.

== Screenshots ==

1. Integrations Hub: enable or disable PostHog, Webhooks, Google Analytics 4, and Microsoft Clarity in one click, and browse upcoming modules with local launch alerts.
2. Connect your PostHog project: paste the project API key, pick your region or custom host, and access Tracking, Identity, Server events, and Diagnostics tabs.
3. Google Analytics 4: configure gtag.js with automatic Google Consent Mode v2 and optional server-side Measurement Protocol validation.
4. Webhooks: send normalized, HMAC-SHA256 signed JSON event payloads to Zapier, Make, n8n, or your own HTTPS endpoint with a live test delivery button.
5. Privacy & Settings: configure the WordPress Consent API, Do Not Track, and role exclusions once across every integration.

== External services ==

Tagbridge only connects to the third-party services you explicitly enable and configure. Disabled integrations make zero external requests.

When the **PostHog** module is enabled and configured:

* Saving PostHog settings makes one read-only request to the PostHog feature-flags endpoint (for example `https://us.i.posthog.com/flags`) with your project API key to confirm the key and host are valid.
* On the front end, when permitted by your privacy and consent settings, the plugin loads `posthog-js` from your configured host (`https://us.i.posthog.com`, `https://eu.i.posthog.com`, or your self-hosted / reverse-proxy URL) and sends the analytics you enable.
* When server-side events or feature flags are enabled, your WordPress server sends events or flag evaluation requests to your configured PostHog host.
* PostHog terms of service: https://posthog.com/terms
* PostHog privacy policy: https://posthog.com/privacy

When the **Google Analytics 4** module is enabled and configured:

* On the front end, the plugin loads Google's `gtag.js` script from `https://www.googletagmanager.com/gtag/js` and sends visitor analytics and Google Consent Mode v2 signals to Google Analytics.
* When a Measurement Protocol API secret is configured, your WordPress server sends mapped server-side events to `https://www.google-analytics.com/mp/collect` (or `https://www.google-analytics.com/debug/mp/collect` when running the admin validation check).
* Google Analytics terms of service: https://marketingplatform.google.com/about/analytics/terms/us/
* Google privacy policy: https://policies.google.com/privacy

When the **Microsoft Clarity** module is enabled and configured:

* On the front end, the plugin loads Clarity from `https://www.clarity.ms/tag/` and sends heatmap, session recording, consent state, and optional hashed user ID / WordPress tags to Microsoft Clarity.
* Microsoft Clarity terms of use: https://clarity.microsoft.com/terms
* Microsoft privacy statement: https://privacy.microsoft.com/privacystatement

When the **Webhooks** module is enabled and configured:

* Your WordPress server sends normalized JSON event payloads via HTTPS POST to the endpoint URL you enter.

== Privacy ==

No data is sent to any external service until you enable an integration and save its credentials. Every integration registers its cookies with the WordPress Consent API when available (`wp_add_cookie_info()`), and global controls under **Privacy & Settings** apply across all integrations:

* **WordPress Consent API:** `Off`, `Require consent`, or `Cookieless until consent`.
* **Do Not Track:** Optionally suppress browser and server-side tracking when a visitor sends a `DNT: 1` header.
* **Exclude user roles:** Skip tracking across browser and server events for selected WordPress roles.
* **Local launch alerts:** Selecting **Notify me** on a Coming soon integration stores only the integration slug locally in your WordPress `tagbridge` option; zero external calls are made.

== Changelog ==

= Unreleased =
* Changed default module states on fresh installs: Webhooks is now enabled by default (dormant until an endpoint URL is saved) and PostHog is disabled until toggled on; existing configured installations preserve their prior state automatically.

= 0.5.0 =
* Google Analytics 4 integration: loads `gtag.js` with cache-safe Google Consent Mode v2 synchronized to the WordPress Consent API, optional hashed User-ID, `_ga` client-ID stitching into HPOS order meta, server-side Measurement Protocol delivery (`purchase`, `refund`, `begin_checkout`, `view_item`, `add_to_cart`, `view_cart`, `login`, `sign_up`, `generate_lead`), and a `/debug/mp/collect` validation check.
* Microsoft Clarity integration: loads Clarity with cache-safe WordPress Consent API gating (`clarity("consent", ...)`), optional hashed `clarity("identify")`, custom WordPress/WooCommerce session tags (`user_role`, `post_type`, `cart_items`), and `_clck`/`_clsk` cookie registration.
* Forms Event Source: captures Contact Form 7, WPForms, and Gravity Forms submissions as canonical `form_submitted` events (without raw field PII) across PostHog, GA4, and Webhooks.
* Expanded WooCommerce Event Source: added `cart_viewed`, idempotent `order_refunded`, idempotent `order_cancelled`, and `payment_failed` lifecycle events using customer-safe privacy snapshots.

= 0.4.2 =
* Fixed WordPress admin sidebar SVG icon tinting by switching to a pure filled path with transparent interior.
* Fixed admin notice placement on Tagbridge screens (`wp-header-end` anchor) and hid single-module launch notices while viewing that module's settings page.

= 0.4.1 =
* Fixed "Send test webhook" and "Send test event" buttons so they submit standalone forms to their diagnostic handlers instead of triggering settings save.
* Made PostHog browser consent bootstrapping unconditionally cache-safe in both "Require consent" and "Cookieless until consent" modes.
* Fixed Webhooks endpoint URL validation so invalid URL schemes (such as `ftp://`) return an error instead of silently clearing the field.
* Preserved case sensitivity in PostHog feature flag keys (`Evaluator::sanitize_flag_key()`), added script translations for the Feature Flag block, updated per-module save button copy, and refreshed `languages/tagbridge.pot`.

= 0.4.0 =
* Webhooks integration: send normalized JSON payloads with optional HMAC-SHA256 signing (`X-Tagbridge-Signature`), per-event toggles, delivery status, and a Send test webhook button.
* PostHog Diagnostics & Feature Flags: added Diagnostics tab with live `tagbridge_test_event` check and CSP/duplicate-snippet guidance, plus server-evaluated `tagbridge/feature-flag` Gutenberg block and `[tagbridge_flag]` shortcode.
* PostHog conformance & privacy: honor `person_profiles: identified_only` on server events (`$process_person_profile => false`), link server events to Session Replay via `$session_id`, reset browser identity on logout, stop generating random UUIDs for cookieless server events, add cache-safe browser consent checks, and register the PostHog cookie via `wp_add_cookie_info()`.
* PostHog tracking & WooCommerce enrichment: added `capture_heatmaps`, optional `capture_exceptions`, session-replay PII masking, proxy-safe `$ip` and `$raw_user_agent` context, paid-status `order_completed` trigger, and enriched ecommerce properties (`revenue`, `shipping`, `tax`, `discount`, `coupon`, `category`, `sku`, `products[]`).
* Replaced the generic WordPress admin sidebar icon with the Tagbridge mark.

= 0.3.0 =
* Integrations Hub: dedicated catalog screen with instant per-integration enable/disable (zero validation overhead on toggle), isolated per-module detail views, and a Coming soon catalog with local in-WordPress launch notifications ("Notify me").
* Global Privacy & Settings: WordPress Consent API integration (`Off`, `Require consent`, `Cookieless until consent`), Do Not Track (DNT) support, and role exclusions across browser and server-side tracking.
* Shared EventBus & Event Sources: decoupled WordPress Core and WooCommerce listeners into shared platform sources with deterministic `event_id` (`$insert_id`), WooCommerce Block Checkout support, idempotent `order_completed` capture, and customer-safe exclusion/consent snapshots on checkout.
* Improved WordPress 6.7+ compatibility by deferring manifest string translation until admin screens render.

= 0.2.2 =
* Added the Tagbridge brand mark to the settings screen header. No functional changes.

= 0.2.1 =
* Redesigned the settings screen: a clearer page header, each section's status or master switch in its header, a two-column layout for tracking and identity, and refined controls. No functional changes.

= 0.2.0 =
* Identity: tie logged-in users to one PostHog person with a stable, hashed identifier. Configurable, with per-property control over email, name, and role.
* Server-side events: send events from your WordPress server (user logged in, user registered), each with an on/off toggle and a master switch. A failed or slow PostHog request never affects your pages.
* WooCommerce events (when active): product viewed, added to cart, checkout started, and order completed with order value and currency, stitched to the same person from session through to the completed order.

= 0.1.0 =
* First release: connect to PostHog (US, EU, or self-hosted / reverse proxy), validate the key before saving, and load PostHog on the front end with tracking toggles (pageviews, autocapture, session recording, person profiles, cookieless mode).

== Upgrade Notice ==

= 0.5.0 =
Adds Google Analytics 4 (gtag.js + Consent Mode v2 + Measurement Protocol), Microsoft Clarity, Contact Form 7 / WPForms / Gravity Forms event tracking, and WooCommerce cart, refund, cancellation, and failed-payment events.

= 0.4.2 =
Fixes WordPress admin sidebar icon tinting and admin notice placement on Tagbridge screens.

= 0.4.1 =
Fixes test webhook/event form submission, makes browser consent gating unconditionally cache-safe, fixes invalid webhook URL validation, preserves feature flag key case, and refreshes translation strings.

= 0.4.0 =
Adds the Webhooks integration, PostHog Diagnostics and server-evaluated Feature Flag block/shortcode, cache-safe consent checks, server-side person profile and session replay conformance, and enriched WooCommerce order tracking.

= 0.3.0 =
Adds the modular Integrations Hub, Coming soon launch alerts, global WordPress Consent API & role exclusions, WooCommerce Block Checkout support, and idempotent order completion tracking.

= 0.2.2 =
Adds the Tagbridge brand mark to the settings header. No functional changes.

= 0.2.1 =
A redesigned settings screen. No functional changes.

= 0.2.0 =
Adds identity stitching and server-side event capture (including WooCommerce), all configurable.

= 0.1.0 =
First release.
