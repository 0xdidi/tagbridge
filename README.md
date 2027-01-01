# Tagbridge

Tagbridge is a modular WordPress and WooCommerce integration platform for analytics, conversion tracking, session replay, server-side events, and webhook automation. Connect **PostHog**, **Google Analytics 4 (GA4)**, **Microsoft Clarity**, **Meta Pixel & Conversions API**, **Klaviyo**, **Plausible Analytics**, **Intercom**, **Slack & Discord Alerts**, and **Webhooks** from one Integrations Hub, configure site-wide consent and privacy rules, and route normalized WordPress, form, and ecommerce events without adding tracking code.

Tagbridge is an independent, open-source project and is not affiliated with, endorsed by, or sponsored by PostHog, Google, Microsoft, or any other listed service.

- **WordPress.org:** https://wordpress.org/plugins/tagbridge/
- **End-user documentation:** [`readme.txt`](readme.txt)

## Integrations

| Module | Capabilities |
| --- | --- |
| **PostHog** (`src/Modules/PostHog/`) | `posthog-js` (US, EU, self-hosted / reverse proxy), live key validation, heatmaps, session replay PII masking, optional JS error capture, cookieless mode, identity stitching, queued server-side events, Activity and Diagnostics tabs, and server-evaluated Feature Flags (`tagbridge/feature-flag` block + `[tagbridge_flag]` shortcode). |
| **Google Analytics 4** (`src/Modules/GA4/`) | `gtag.js` with cache-safe Google Consent Mode v2 synchronized to built-in consent or the WordPress Consent API, optional hashed User-ID, `_ga` client-ID stitching on WooCommerce HPOS orders, queued server-side Measurement Protocol delivery, Activity tab, and `/debug/mp/collect` event-structure validation (not API-secret or delivery verification). |
| **Microsoft Clarity** (`src/Modules/Clarity/`) | Clarity script with cache-safe consent gating (`clarity("consent", ...)`), optional hashed `clarity("identify")`, custom WordPress/WooCommerce session tags, and `_clck`/`_clsk` cookie registration. |
| **Meta Pixel & Conversions API** (`src/Modules/Meta/`) | Strict marketing consent, optional public guest pageviews, queued server-side WooCommerce conversion events, optional hashed email matching, Test Events code, and delivery activity. Optional browser/server ViewContent pairing with the same event ID; other conversions are server-only. |
| **Klaviyo** | Consented queued checkout, order, product and account lifecycle events; no subscription changes. |
| **Plausible Analytics** | Guest browser analytics, custom script/proxy, optional Product Viewed goal and opt-in Plausible Cloud Purchase revenue for verified paid guest receipts. |
| **Intercom** | Guest and signed logged-in Messenger sessions; optional signed WooCommerce order count/latest status; no customer identity in cached HTML. |
| **Slack & Discord Alerts** | Independently routed, queued operational notifications without customer contact details. |
| **Webhooks** (`src/Modules/Webhooks/`) | Normalized JSON payloads with optional HMAC-SHA256 signing (`X-Tagbridge-Signature`), per-event toggles, durable background delivery with bounded retries, an Activity tab, and a live test delivery button. |

On fresh installs, **Webhooks** is enabled by default (dormant until an endpoint URL is saved); **PostHog** and all other integrations start disabled until enabled in setup or the Integrations Hub.

## First-run setup

New installations open a two-step setup wizard in Tagbridge: select the integrations you use, then configure the enabled tools and review privacy. Once setup is finished or skipped, its navigation link disappears. You can run setup again from Privacy & Settings; it only adds integrations and preserves credentials and existing settings. Enabled integrations appear as native WordPress admin submenus and disappear when disabled. Hub cards and submenus link to the same settings page.

## Visitor consent

The built-in consent banner works without an additional plugin. On first-run tool selection, Tagbridge enables Require consent with automatic provider selection. Existing sites retain their saved privacy settings. In Privacy & Settings, choose **Automatic** (use the WordPress Consent API if available, otherwise the built-in banner), **Tagbridge built-in consent banner**, or **External WordPress Consent API provider**. Visitors can accept, reject, customize categories, or reopen their privacy preferences. Choices are stored in a first-party cookie for 180 days. No optional consent is assumed when the cookie is absent or invalid.

The built-in banner covers Tagbridge integrations only, not scripts installed by other plugins or themes. Consent withdrawal stops future eligible tracking; already accepted order snapshots, queued background deliveries and in-flight requests cannot necessarily be recalled. Configure your own privacy policy and review site-wide requirements.

## Architecture

Three layers with strict boundaries:

- **`src/Core/`**: platform-agnostic PHP with **zero WordPress function calls** (enforced by `CorePurityTest`). Plain data in, plain data out: normalized `Event` value objects (UUIDv4 for transient events; site-scoped UUIDv5 for unique order lifecycle events), `Schema`, `Host` resolution, `GA4\Mapper`, `Identity\Resolver` (`ph_*` cookie parsing, `$sesid` freshness bounds, HMAC `wp_` user IDs), `ServerClient` (`posthog-php` wrapper with feature flags), and `Privacy` policy/consent rules.
- **`src/Platform/`**: WordPress platform shell: `Plugin`, lazy `Registry`, `Catalog` (upcoming integrations + local watchlist), `Options` & `GlobalSettings`, `PrivacyGate` (built-in consent and WP Consent API, DNT/GPC, role exclusions), `Http\RequestContext` (proxy-safe IP and user agent), shared `EventBus`, shared Event Sources (`WordPressSource`, `WooCommerceSource`, `FormsSource`), and the Integrations Hub + Privacy admin shell (`SettingsPage`, `Notices`).
- **`src/Modules/`**: self-contained integration modules . Disabled modules never instantiate or load their runtime classes.

## Requirements

- **Runtime:** PHP 8.2+, WordPress 5.8+. WooCommerce and form plugins (CF7, WPForms, Gravity Forms) are optional.
- **Dev:** PHP 8.2+ and Composer, Node 18+, and Docker / OrbStack (for `wp-env`).

## Local development

```bash
composer install   # PHP dev tools + posthog-php
npm install        # wp-env + build tooling
npm run env:start  # WordPress at http://localhost:8888 (admin / password)
```

`wp-env` bind-mounts this repository directory directly into `wp-content/plugins/tagbridge`. Edits take effect immediately without uploading `dist/tagbridge.zip`. The local WordPress environments use a 512 MB PHP memory ceiling to accommodate WooCommerce’s REST API initialization under WP-CLI. This does not change production plugin requirements.

### Try Tagbridge without Docker

For a quick browser-based preview of the published plugin, use the Preview button on the [WordPress.org listing](https://wordpress.org/plugins/tagbridge/) once it has been enabled. It installs the currently published version, activates the plugin, and opens Tagbridge in a disposable WordPress site. The WordPress.org maintainer must first test the blueprint and set previews to public in the plugin's Advanced view.

Pull requests build the same installable production ZIP as releases. Download the preview artifact from the PR’s **PR Preview - Build** Actions run, extract its outer artifact ZIP, and upload `tagbridge.zip` to a test WordPress installation. Once the preview-publish workflow is on the default branch, same-repository PRs also receive a browser preview button backed by a public `ci-artifacts` prerelease (not a stable plugin release). No production credentials or real customer data should be entered in these disposable previews. Use a full MySQL-backed `wp-env` site for delivery queue and WooCommerce compatibility testing.

### Quality checks

```bash
composer lint       # PHPCS (WordPress Coding Standards)
composer lint:fix   # auto-fix formatting
composer test:unit  # PHPUnit unit tests (Core, Platform, Modules)
npm run test:browser   # isolated browser consent and integration behavior tests
npm run test:wordpress # real WordPress + WooCommerce smoke tests (requires running wp-env)
npm run test:wordpress:isolated # start wp-env, run smoke suite, and stop containers on exit
```

Coding conventions enforced by CI (`.github/workflows/ci.yml`):

- WordPress Coding Standards (tabs, `array()` syntax, Yoda conditions, `'tagbridge'` text domain).
- Zero WordPress function calls inside `src/Core/` (`CorePurityTest`).
- Unit tests run on PHP 8.2, 8.3, and 8.4 via Brain\Monkey.

### Build the distributable ZIP

```bash
bin/build-zip.sh    # produces dist/tagbridge.zip (production files only)
```

### Release

Pushing a version tag (`git tag vX.Y.Z && git push origin vX.Y.Z`) automatically runs the WordPress smoke test, lint and unit tests, verifies version headers in `tagbridge.php` and `readme.txt`, builds `dist/tagbridge.zip`, and publishes the GitHub Release via `.github/workflows/release.yml`.

Run the compatibility checks before publishing a release. To publish or update a GitHub Release locally, or stage a WordPress.org SVN release:

```bash
bin/release-github.sh   # build dist/tagbridge.zip and publish GitHub Release for current tag
bin/deploy-svn.sh       # stage trunk, tag, and .wordpress-org assets in ~/Projects/tagbridge-svn
```

## Extending Tagbridge

### Adding a module

1. Create `src/Modules/<Name>/Module.php` implementing `ModuleInterface` (plus `ConfigurableModule` for settings/UI and `EventSubscriberInterface` to receive `EventBus` events).
2. Register the module in `Platform\Plugin::manifest()` with `'class'`, `'default'`, `'category'`, `'consent_category'`, `'icon'` (official SVG in `assets/icons/`), and `'label'` / `'description'` wrapped in `static function ()` closures so translations load after `init` (WordPress 6.7+).
3. Add a matching entry in `Catalog::all()` only if it is still **Coming soon**; modules present in `Plugin::manifest()` automatically graduate out of `Catalog::upcoming()`.

### Canonical events (`Core\Events\Schema`)

| Event | Source | Key properties |
| --- | --- | --- |
| `user_logged_in` | WordPress | User context via `wp_user` |
| `user_registered` | WordPress | User context via `wp_user` |
| `form_submitted` | Forms (CF7, WPForms, Gravity Forms) | `form_provider`, `form_id`, `form_name` |
| `product_viewed` | WooCommerce | `product_id`, `name`, `price`, `currency`, `sku`, `category` |
| `product_added_to_cart` | WooCommerce | `product_id`, `variation_id`, `name`, `quantity`, `price`, `currency`, `sku`, `category` |
| `cart_viewed` | WooCommerce | `value`, `currency`, `item_count` |
| `checkout_started` | WooCommerce | `order_id`, `value`, `revenue`, `currency`, `item_count`, `shipping`, `tax`, `discount`, `coupon`, `products[]` |
| `order_completed` | WooCommerce | Same order payload; idempotent per order across paid statuses (`processing`, `completed`) |
| `order_refunded` | WooCommerce | Order payload + `refund_id`, `refund_amount` (idempotent per refund) |
| `order_cancelled` | WooCommerce | Order payload (idempotent per order) |
| `payment_failed` | WooCommerce | Order payload |

### Hooks and filters

- **Modules & Catalog:** `tagbridge_module_manifest`, `tagbridge_upcoming_integrations`
- **EventBus:** `tagbridge_before_dispatch_event`, `tagbridge_event`
- **Privacy & Consent:** `tagbridge_is_user_excluded`, `tagbridge_privacy_decision`, `tagbridge_consent_api_active`, `tagbridge_consent_banner_strings`
- **WooCommerce:** `tagbridge_purchase_order_statuses`, `tagbridge_order_checkout_meta`
- **Request Context:** `tagbridge_server_event_ip` (explicit validated IP override), `tagbridge_trusted_proxy_header` (trusted forwarding header selection; see Security)
- **PostHog:** `tagbridge_posthog_js_config`, `tagbridge_posthog_mask_text_selector`
- **GA4:** `tagbridge_ga4_gtag_config`
- **Clarity:** `tagbridge_clarity_tags`
- **Admin UI:** `tagbridge_module_save_copy`, `tagbridge_after_module_form`

## Consent banner customization

Open **Tagbridge → Privacy & Settings → Customize banner** to configure the native cookie consent banner. The desktop and mobile preview uses the same renderer as the visitor-facing banner but never sets consent cookies or sends tracking events.

Choose a floating card, full-width bar, or centered dialog; set placement, theme, colors, text, font size, corner radius, and the preferences button position. The privacy policy URL defaults to the WordPress privacy page. Advanced CSS accepts only bounded panel declarations for letter spacing, line height, font weight, text alignment, padding, and border width. Blank wording fields use translated defaults; multilingual sites can filter the message array through `tagbridge_consent_banner_strings` for the current locale. Appearance changes do not change existing consent decisions or invalidate delivery queues.

Automatic consent provider selection uses a configured WP Consent API opt-in or opt-out policy, not merely the presence of the API plugin. If an external provider is selected but unavailable, Tagbridge cannot establish consent. Automatic mode uses its own banner when no external provider is configured. If an external policy is registered but not available, it avoids showing a competing banner. The built-in banner controls Tagbridge integrations, not unrelated scripts or cookies. Purge cached pages after changing consent providers or banner settings.


## Repository layout

```
tagbridge.php            Main plugin file: header, guards, bootstrap
uninstall.php            Uninstall cleanup
readme.txt               WordPress.org readme
.github/workflows/       CI (PHPCS + PHPUnit) and tag-triggered GitHub Release workflows
bin/                     build-zip.sh, release-github.sh, deploy-svn.sh, render-assets.mjs
src/Core/                Platform-agnostic logic (no WP calls)
src/Platform/            WordPress shell (EventBus, Sources, Http, PrivacyGate, Registry, Admin Hub)
src/Modules/             Self-contained integration modules (PostHog/, GA4/, Clarity/, Webhooks/)
assets/                  Admin CSS/JS, feature-flag block script, SVG icons, bundled Sora font
languages/               Translation template (.pot)
tests/                   PHPUnit unit tests
```

## Webhook delivery

The shared outbox in `Platform/Delivery/Store.php` stores destination-ready payloads in a per-site table. The Webhooks module is the first consumer. Its WP-Cron worker claims a bounded batch with leased jobs, retries temporary failures (including HTTP 429 and 5xx), and records metadata-only receipts. HTTP 2xx means the endpoint accepted the request, not that an automation completed.

The worker runs every minute when Webhooks is configured; low-traffic sites may need an external scheduler to trigger WP-Cron. Jobs expire after 24 hours, are capped at five attempts, and finished payloads are erased. The receipt retention target is seven days while the worker runs, with a bounded per-destination queue. Disabling Webhooks clears pending jobs and receipts. Changing webhook or global privacy settings invalidates pending jobs. The worker rechecks configuration, but cannot observe later individual consent withdrawal without a session, and cannot recall in-flight requests.

Only canonical allowlisted event properties are queued. Arbitrary custom event properties and user context are not forwarded. Existing integrations that depend on those fields or a private URL should review their settings before upgrading.

## Security

### Visitor privacy and reverse proxies

When the privacy toggle is enabled, Tagbridge respects Do Not Track and Global Privacy Control signals in supported browser integrations and server-side requests. Page-cache configurations must honor logged-in and sensitive-page exclusions and WordPress cache-prevention signals; verify this on your own site.

Forwarded IP headers are ignored by default. Tagbridge uses a public `REMOTE_ADDR` unless a site administrator explicitly configures a trusted proxy. If your immediate proxy has a known address and replaces the selected header with the actual client IP, configure a filter in a site-specific plugin, for example:

```php
add_filter( 'tagbridge_trusted_proxy_header', static function ( $header, $remote ) {
    // Replace with the actual trusted proxy address.
    return '192.0.2.10' === $remote ? 'HTTP_X_REAL_IP' : '';
}, 10, 2 );
```

Only `HTTP_CF_CONNECTING_IP`, `HTTP_X_REAL_IP`, and `HTTP_X_FORWARDED_FOR` are accepted. For X-Forwarded-For, only the rightmost entry is considered; the verified proxy must append the actual preceding peer. For more complex trusted proxy chains, implement your own address verification with `tagbridge_server_event_ip`. Do not trust arbitrary client headers. Invalid or unavailable forwarded addresses fall back to a public immediate peer address or an empty IP.

### Custom hosts and webhook endpoints

Webhooks use WordPress's safe HTTP request API by default and do not follow redirects. Administrators may explicitly opt in to a trusted private endpoint for internal automation; this bypasses WordPress's public URL safety checks and is not suitable for untrusted endpoint configuration.

PostHog's self-hosted / reverse-proxy feature retains its existing custom-host behavior. It is intended for trusted administrators; arbitrary custom hosts can access internal network resources. Restrict network access appropriately, especially on multisite or shared hosting.

## History

This project started under the name **HogPress** as a standalone PostHog plugin and was renamed to **Tagbridge** as it evolved into a modular multi-integration platform for WordPress.

## License

GPL-2.0-or-later.

### Reverse proxy and consent notes

Forwarded IP headers are ignored by default. To attribute visitors behind a trusted proxy, use the `tagbridge_trusted_proxy_header` filter to select exactly one header after verifying the immediate peer. For X-Forwarded-For, only the rightmost supplied address is considered; the proxy must append the actual preceding peer. Complex trusted chains may instead supply a verified address through `tagbridge_server_event_ip`.

In Require and Cookieless modes, server events are not sent without consent. Orders without a checkout consent snapshot (including manually-created, imported and renewal orders) do not establish consent. A transport accepting a nonblocking request does not confirm provider delivery.
