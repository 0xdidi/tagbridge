=== Tagbridge – Analytics, Tracking & Webhooks ===
Contributors: mcgreat
Tags: analytics, woocommerce, posthog, google analytics, webhooks
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WordPress & WooCommerce analytics, conversion tracking, session replay and webhooks. PostHog, GA4, Meta Pixel, Clarity, Klaviyo and more.

== Description ==

Tagbridge is an open-source integration platform for WordPress and WooCommerce. Set up website analytics, ecommerce conversion tracking, heatmaps, session replay, feature flags, server-side event tracking, cookie consent banners, and webhook automation from one WordPress dashboard.

Connect **PostHog**, **Google Analytics 4 (GA4)**, **Microsoft Clarity**, **Meta Pixel & Conversions API (Facebook Pixel)**, **Klaviyo**, **Plausible Analytics**, **Intercom**, **Slack**, **Discord**, and **Webhooks** without editing your theme or installing a separate tracking plugin for every service. Start with a guided setup: choose the tools you already use, enable them together, and follow a connection checklist. Configure privacy and consent once, select the events you need, and connect your WordPress site to analytics tools and automation platforms such as Zapier, Make, and n8n.

= What you can do with Tagbridge =

* Choose integrations in a first-run setup wizard, enable them together, and finish configuration at your own pace.
* Track WordPress website activity, pageviews, user registrations, logins, and lead form submissions.
* Track WooCommerce ecommerce conversions, product views, add to cart, checkout, paid orders, and refunds with order totals and product data.
* Connect browser analytics to server-side events using visitor and customer identifiers where permitted.
* Use PostHog session replay, heatmaps, feature flags, and product analytics or Microsoft Clarity heatmaps and recordings.
* Track consented Meta advertising conversions from WooCommerce through the server-side Conversions API, with optional browser pageviews.
* Send consented WooCommerce lifecycle events to Klaviyo for email marketing and ecommerce automation without automatically subscribing customers.
* Add Plausible website analytics, Intercom live chat, and Slack or Discord order and lead notifications.
* Send signed JSON webhooks from WordPress and WooCommerce to automation tools, custom applications, or APIs, with background delivery, retries, and delivery history.
* Manage WordPress Consent API settings, Google Consent Mode v2, excluded user roles, Do Not Track (DNT), and Global Privacy Control (GPC) from a central privacy screen.

Every integration is self-contained and lazy-loaded. Disabled integrations load zero runtime code, enqueue zero scripts, and make zero external requests.

Tagbridge is an independent, open-source project. It is not affiliated with, endorsed by, or sponsored by PostHog, Google, Microsoft, or any other listed service. Third-party product names and logos belong to their respective owners and are used solely to identify the services Tagbridge integrates with.

= Live integrations =

* **PostHog:** Connect to PostHog Cloud (US or EU) or a self-hosted / reverse-proxy host with live key validation. Control pageviews, autocapture, heatmaps, session recording (with input and WooCommerce customer detail masking), optional JavaScript error capture, person profiles, cookieless mode, identity stitching, queued server-side events with delivery activity, live `tagbridge_test_event` diagnostics, and server-evaluated Feature Flags via the Gutenberg block or `[tagbridge_flag]` shortcode.
* **Google Analytics 4 (GA4):** Load `gtag.js` with cache-safe Google Consent Mode v2 synchronized to built-in consent or the WordPress Consent API, optional hashed User-ID, automatic `_ga` client-ID stitching into WooCommerce HPOS order meta, and queued server-side Measurement Protocol delivery (`purchase`, `refund`, `begin_checkout`, `view_item`, `add_to_cart`, `view_cart`, `login`, `sign_up`, `generate_lead`) with delivery activity and a built-in `/debug/mp/collect` event-structure validation check. Validation does not verify the API secret or confirm delivery. HTTP receipt does not guarantee GA4 processing.
* **Microsoft Clarity:** Load Clarity heatmaps and session recordings with cache-safe consent gating (`clarity("consent", ...)`), optional hashed `clarity("identify")`, custom WordPress/WooCommerce session tags (`user_role`, `post_type`, `cart_items`), and `_clck`/`_clsk` cookie registration.
* **Meta Pixel & Conversions API:** Optional guest pageview tracking, queued server-side ViewContent, AddToCart, InitiateCheckout, Purchase, Lead, and CompleteRegistration events, configurable event selection and catalog IDs (variation, parent product or SKU), optional hashed email matching, Test Events code, and delivery activity. Marketing consent is required. Optional deduplicated public guest product views share a browser/server event ID. Purchases, checkout, add-to-cart and other conversions remain server-side.
* **Klaviyo:** Queue Started Checkout, Placed Order, Ordered Product, and optional Account Registered events with stable IDs and explicit marketing consent. Associate events with the customer's email; no automatic email or SMS subscription.
* **Plausible Analytics:** Consent-aware browser pageviews and optional Product Viewed goal, with personalized tracking script or configured same-origin proxy. No customer identifiers or query strings. Optional Plausible Cloud Purchase revenue goal tracks verified, fresh paid guest receipts from the original consented browser; no delayed payment callback tracking or retries.
* **Intercom:** Optional guest Messenger and signed logged-in identity with short-lived JWTs from a first-party, uncached endpoint. Configurable region and WooCommerce account visibility; optional signed WooCommerce order count and latest order status for logged-in customers. No customer email, order IDs, or line items are sent by Tagbridge.
* **Slack & Discord Alerts:** Separate incoming webhook credentials and per-event routing for paid orders, refunds, failed payments, cancellations, registrations, and forms. Background retries and delivery activity; no customer contact details or raw form content.
* **Webhooks:** Send normalized JSON event payloads with optional HMAC-SHA256 signing (`X-Tagbridge-Signature`) to Zapier, Make, n8n, or your own HTTPS endpoint, with per-event switches, a persistent background delivery queue, automatic retries for temporary failures, an Activity tab, and a live test delivery button.

= Shared event sources =

Tagbridge captures WordPress, form, and ecommerce activity once through a shared `EventBus` and fans each normalized event out to every enabled integration:

* **WordPress Core:** User login and user registration.
* **Forms:** Contact Form 7, WPForms, and Gravity Forms submissions (`form_submitted`, with form provider, ID, and name only, never raw field PII).
* **WooCommerce (optional):** HPOS-safe and Block Checkout-compatible tracking for `product_viewed`, `product_added_to_cart`, `cart_viewed`, `checkout_started`, `order_completed`, `order_refunded`, `order_cancelled`, and `payment_failed` with idempotent order/refund capture and customer-safe privacy snapshots.

= Built-in privacy and consent =

Configure global rules once under **Privacy & Settings** and apply them consistently across every browser script and server-side event:

* **Consent behavior:** Choose `Off`, `Require consent` (blocks scripts and server events until consent is granted and reacts to live consent updates), or `Cookieless until consent` (compatible browser integrations can run without cookies; server-side events still wait for consent).
* **Do Not Track and Global Privacy Control:** Optionally suppress browser and server-side tracking when a visitor signals DNT or GPC, including the `DNT: 1` and `Sec-GPC: 1` request headers.
* **Exclude user roles:** Skip tracking for selected WordPress roles (such as administrators or editors).
* **Built-in consent banner:** No separate plugin required. Visitors can accept, reject, customize optional service categories, and reopen Privacy preferences at any time. Automatic mode uses a configured opt-in or opt-out WordPress Consent API provider when available, otherwise Tagbridge’s own banner. Installing the API alone does not grant consent. You can explicitly select either provider. First-run tool selection defaults to Require consent; existing site settings are preserved.
* **Cookie consent banner customization:** Preview desktop and mobile layouts in Privacy & Settings → Customize banner. Choose floating card, full-width bar or centered dialog, placement, colors, font, sizing, button shape, custom text, privacy policy link and restricted CSS declarations. The built-in banner controls Tagbridge integrations only.
* **Page-cache safe:** Consent checks read the visitor’s current choice in the browser rather than baking it into cached HTML.

== Installation ==

1. Install and activate **Tagbridge** from Plugins -> Add New (or upload `tagbridge.zip`).
2. In the WordPress admin, open **Tagbridge**. On a new installation, the setup wizard lets you select the tools you use. After finishing or skipping setup, the wizard link disappears. You can run setup again from **Privacy & Settings** without losing existing settings. Enabled integrations appear in the WordPress admin submenu and are removed when disabled.
3. Continue to the configuration checklist, or manage tools directly from the **Integrations Hub**. On fresh installs, **Webhooks** is enabled by default (and sends nothing until you save an endpoint URL), while **PostHog** and all other integrations start disabled until enabled.
4. Enter each integration's credentials and save. Where supported, run the built-in connection check or verify event acceptance in the destination.
5. Open **Privacy & Settings** to configure WordPress Consent API mode, Do Not Track, and excluded user roles across all enabled integrations.

== Frequently Asked Questions ==

= Is Tagbridge affiliated with PostHog, Google, or Microsoft? =

No. Tagbridge is an independent, open-source project and is not affiliated with, endorsed by, or sponsored by PostHog, Google, Microsoft, or any other third-party service.

= Do disabled integrations slow down my site? =

No. Each integration is lazy-loaded. Disabled integrations never instantiate their classes, never enqueue scripts, and make zero network requests.

= How does consent and cookie handling work? =

Under **Privacy & Settings**, you can integrate with the WordPress Consent API (`Off`, `Require consent`, or `Cookieless until consent`), respect DNT and GPC signals, and exclude specific user roles. These browser integrations check live consent; configure your page cache to exclude logged-in visitors and sensitive pages and honor WordPress cache-prevention signals.

= Which form plugins and ecommerce setups are supported? =

Tagbridge automatically listens to **Contact Form 7**, **WPForms**, **Gravity Forms**, and **WooCommerce** (including HPOS and Block Checkout) when active, with zero extra add-ons required.

= Does PostHog work with self-hosted instances or a reverse proxy? =

Yes. Choose **Self-hosted or reverse proxy** in PostHog settings and enter your host URL. Both `posthog-js` and server-side events route through that host.

= Can I send WordPress and WooCommerce events to Zapier, Make, n8n, or my own API? =

Yes. **Webhooks** is enabled by default and sends nothing until an endpoint URL is saved. Open **Webhooks**, enter your HTTPS endpoint URL (and an optional HMAC-SHA256 signing secret), pick the events you want to forward, and click **Send test webhook** to verify delivery. Normal events are queued locally and delivered through WP-Cron, with automatic retries for temporary failures. The Activity tab shows recent accepted, pending, failed, and skipped deliveries. HTTP acceptance does not guarantee that your downstream automation succeeded. On low-traffic sites, use a reliable system cron to trigger WP-Cron.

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
* When server-side events or feature flags are enabled, your WordPress server sends events or flag evaluation requests to your configured PostHog host. The site-local queue retains selected event properties, distinct IDs, and permitted browser IP/user agent/session identifiers until terminal delivery or expiration. Optional person identification and aliasing continue through the existing SDK.
* PostHog terms of service: https://posthog.com/terms
* PostHog privacy policy: https://posthog.com/privacy

When the **Google Analytics 4** module is enabled and configured:

* On the front end, the plugin loads Google's `gtag.js` script from `https://www.googletagmanager.com/gtag/js` and sends visitor analytics and Google Consent Mode v2 signals to Google Analytics.
* When a Measurement Protocol API secret is configured, your WordPress server sends mapped server-side events to `https://www.google-analytics.com/mp/collect` (or `https://www.google-analytics.com/debug/mp/collect` when running the admin validation check). The site-local queue retains the GA client ID, optional hashed user ID, event time, and mapped commerce properties until terminal delivery or expiration. API secrets are not included in queued payloads. Explicit rate limits may be retried; ambiguous failures are not resent.
* Google Analytics terms of service: https://marketingplatform.google.com/about/analytics/terms/us/
* Google privacy policy: https://policies.google.com/privacy

When the **Microsoft Clarity** module is enabled and configured:

* On the front end, the plugin loads Clarity from `https://www.clarity.ms/tag/` and sends heatmap, session recording, consent state, and optional hashed user ID / WordPress tags to Microsoft Clarity.
* Microsoft Clarity terms of use: https://clarity.microsoft.com/terms
* Microsoft privacy statement: https://privacy.microsoft.com/privacystatement

When the **Meta Pixel & Conversions API** module is enabled and configured:

* Optional browser pageviews load Meta's Pixel JavaScript from https://connect.facebook.net/ after live marketing consent and send browser information and pageviews to Meta. Pixel is limited to public guest pages and excludes WooCommerce cart, checkout, and account pages. When paired ViewContent is enabled, a same-origin request records the server event and returns its event ID and public commerce data to the browser. No access token or server-side browser/customer identifiers are returned.
* Your WordPress server sends consented conversion data to https://graph.facebook.com/ using the configured dataset ID and access token. Data can include event name and ID, product IDs, quantity, price, order ID and value, checkout or product source URL (query strings removed), browser user agent, client IP, available _fbp/_fbc attribution identifiers, and optional SHA-256 email hashes. No raw email or access token is stored in delivery payloads. Meta consent is mandatory even in consent-Off mode.
* Delayed purchases require a prior consented checkout marker and use WooCommerce's stored customer IP/user agent rather than the current request. The queue retains selected event data locally until terminal delivery or expiration; delivery activity contains status metadata only. Individual later consent withdrawal cannot be detected without the visitor session.
* Meta terms: https://www.facebook.com/legal/technology_terms
* Meta privacy policy: https://www.facebook.com/privacy/policy/

When the **Klaviyo** module is enabled and configured:

* Your server sends selected lifecycle events to https://a.klaviyo.com/api/events/ using your private API key. The payload includes a normalized customer email, event ID, order value, currency, and selected product IDs, SKUs, quantities and prices. Explicit marketing consent is mandatory. An email is retained in the local delivery queue until delivery or expiration; the credentials are not included in the payload. Tagbridge does not change email or SMS subscription status.
* Klaviyo privacy policy: https://www.klaviyo.com/legal/privacy

When **Plausible Analytics** is enabled and configured:

* The public guest frontend loads your personalized Plausible script from https://plausible.io/ or your configured same-origin proxy. It sends pageviews and optional Product Viewed goals, with page URL query strings and referrer removed from the tracking payload.
* The optional Cloud Purchase goal sends the paid order total and currency, configured domain, query-free site URL, and live guest browser IP/user agent to https://plausible.io/api/event after a verified receipt request. An order stores a keyed checkout fingerprint and an attempt marker, not a raw IP or agent. No order identifier, contact details, payment data, or referrer is sent. Attempts are not retried and delivery depends on an eligible guest receipt. Revenue attribution depends on Plausible matching the visitor’s recent visit.
* Plausible privacy policy: https://plausible.io/privacy

When **Intercom** is enabled and configured:

* Eligible visitors request a session from the site's own uncached endpoint before the browser loads https://widget.intercom.io/. Intercom receives Messenger activity and browser/session information. Identified sessions use a site-scoped pseudonymous user ID and a short-lived signed JWT. The signing secret stays on the server. Tagbridge stores a local browser marker for identity transitions; Messenger may set its own cookies. Tagbridge does not send names, emails, or individual order details to Intercom. When enabled, signed JWT claims include only the authenticated customer’s WooCommerce order count and latest order status.
* Intercom privacy policy: https://www.intercom.com/legal/privacy

When **Slack & Discord Alerts** is enabled and configured:

* Your server sends event labels, order IDs and optional order totals to your configured official Slack (https://hooks.slack.com/) or Discord (https://discord.com/) incoming webhook. Customer contact details and raw form data are not included. Webhook URLs contain credentials and should be treated as secrets.
* Slack privacy policy: https://slack.com/trust/privacy/privacy-policy
* Discord privacy policy: https://discord.com/privacy

When the **Webhooks** module is enabled and configured:

* Your WordPress server sends normalized JSON event payloads via HTTP(S) POST to the endpoint URL you enter. HTTPS is recommended. Private or internal endpoints require an explicit trusted-endpoint setting; HTTP redirects are not followed.

== Privacy ==

No data is sent to any external service until you enable an integration and save its credentials. Integrations with registered tracking cookies use the WordPress Consent API when available (`wp_add_cookie_info()`), and global controls under **Privacy & Settings** apply across all integrations:

* **Consent behavior:** `Off`, `Require consent`, or `Cookieless until consent`. Both consent-enabled modes require consent for server events; cookieless tracking is limited to compatible browser integrations. In these modes, delayed order events need a stored checkout consent snapshot.
* **Do Not Track and Global Privacy Control:** Optionally suppress browser and server-side tracking when a visitor signals DNT or GPC, including the `DNT: 1` and `Sec-GPC: 1` request headers.
* **Exclude user roles:** Skip tracking across browser and server events for selected WordPress roles.
* **Native consent storage:** A first-party, site-scoped cookie stores optional category choices for 180 days. No visitor identifier or consent history is stored in the cookie. Visitors can reject or change their choices. The banner controls Tagbridge integrations only; other plugins and themes need their own appropriate consent controls. Withdrawal cannot recall earlier deliveries or reliably cancel already queued work.
* **Webhook delivery storage:** A site-local database table temporarily stores selected event properties (including order and product IDs, totals, product details, and coupon codes) for delivery. Raw form submissions, user context, cookies, email addresses, and credentials are not included. Pending jobs expire after 24 hours; up to five attempts are made. Completed or failed jobs retain metadata-only receipts for up to seven days when the worker runs, within bounded storage. Changing delivery or global privacy settings invalidates pending work, and disabling Webhooks clears the queue and history. Consent is checked at capture; later individual consent withdrawal cannot be detected by a background worker without a session. Requests already in flight may complete.
* **Local launch alerts:** Selecting **Notify me** on a Coming soon integration stores only the integration slug locally in your WordPress `tagbridge` option; zero external calls are made.

== Changelog ==

= 2.0.0 =
* Changed default module states on fresh installs: Webhooks is now enabled by default (dormant until an endpoint URL is saved) and PostHog is disabled until toggled on; existing configured installations preserve their prior state automatically.
* Added a customizable built-in visitor consent banner with category preferences, desktop/mobile live preview, layout, color and wording controls, and optional WordPress Consent API integration.
* Unified integration settings URLs and preserved redirects from earlier links.
* Added a resumable first-run setup wizard with integration selection, batch enablement, configuration and privacy checklist. Once completed or skipped, setup disappears from primary navigation and can be rerun from Privacy & Settings.
* Enabled integrations receive native WordPress admin submenu links, removed when disabled.
* Added Global Privacy Control support alongside Do Not Track and hardened forwarding-header trust for server-side IP attribution.
* Hardened consent enforcement and delayed WooCommerce event attribution.
* Added stable event IDs for order lifecycles and variation IDs for ecommerce integration mapping.
* Added Meta Pixel guest pageviews and server-side Conversions API for WooCommerce, with mandatory marketing consent, optional hashed email matching and delivery activity.
* Added Klaviyo lifecycle events, Plausible browser analytics, signed Intercom Messenger sessions, and Slack/Discord operational alerts.
* Added optional deduplicated Meta product views, verified Plausible Cloud guest purchase revenue, and signed Intercom order summaries.
* Added background delivery and Activity views for GA4 and PostHog server events.
* Durable Webhooks delivery queue with background retries, duplicate protection, and a delivery Activity tab.
* Safer webhook endpoints: public URLs by default, explicit private-endpoint opt-in, no redirects, and allowlisted payloads.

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

= 2.0.0 =
* Changed default module states on fresh installs: Webhooks is now enabled by default (dormant until an endpoint URL is saved) and PostHog is disabled until toggled on; existing configured installations preserve their prior state automatically.
Improves consent and WooCommerce event reliability and adds queued webhook delivery. Delayed order events require recorded checkout consent in consent-enabled modes. Custom webhook fields are no longer forwarded by default; trusted private endpoints require an explicit opt-in.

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
