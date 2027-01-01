# Tagbridge

Modular analytics, tracking, and webhooks platform for WordPress. Connect **PostHog**, **Google Analytics 4**, **Microsoft Clarity**, and **Webhooks** from one Integrations Hub, configure global consent and privacy rules once, and route normalized WordPress, form, and WooCommerce events to every enabled destination with zero code.

Tagbridge is an independent, open-source project and is not affiliated with, endorsed by, or sponsored by PostHog, Google, Microsoft, or any other listed service.

- **WordPress.org:** https://wordpress.org/plugins/tagbridge/
- **End-user documentation:** [`readme.txt`](readme.txt)

## Integrations

| Module | Capabilities |
| --- | --- |
| **PostHog** (`src/Modules/PostHog/`) | `posthog-js` (US, EU, self-hosted / reverse proxy), live key validation, heatmaps, session replay PII masking, optional JS error capture, cookieless mode, identity stitching, server-side events, Diagnostics tab, and server-evaluated Feature Flags (`tagbridge/feature-flag` block + `[tagbridge_flag]` shortcode). |
| **Google Analytics 4** (`src/Modules/GA4/`) | `gtag.js` with cache-safe Google Consent Mode v2 synchronized to the WordPress Consent API, optional hashed User-ID, `_ga` client-ID stitching on WooCommerce HPOS orders, server-side Measurement Protocol delivery, and `/debug/mp/collect` validation. |
| **Microsoft Clarity** (`src/Modules/Clarity/`) | Clarity script with cache-safe WordPress Consent API gating (`clarity("consent", ...)`), optional hashed `clarity("identify")`, custom WordPress/WooCommerce session tags, and `_clck`/`_clsk` cookie registration. |
| **Webhooks** (`src/Modules/Webhooks/`) | Normalized JSON payloads with optional HMAC-SHA256 signing (`X-Tagbridge-Signature`), per-event toggles, delivery status, and a live test delivery button. |

On fresh installs, **Webhooks** is enabled by default (dormant until an endpoint URL is saved); **PostHog**, **Google Analytics 4**, and **Microsoft Clarity** start disabled until toggled on.

## Architecture

Three layers with strict boundaries:

- **`src/Core/`**: platform-agnostic PHP with **zero WordPress function calls** (enforced by `CorePurityTest`). Plain data in, plain data out: normalized `Event` value objects (RFC 4122 UUIDv4 `event_id`), `Schema`, `Host` resolution, `GA4\Mapper`, `Identity\Resolver` (`ph_*` cookie parsing, `$sesid` freshness bounds, HMAC `wp_` user IDs), `ServerClient` (`posthog-php` wrapper with feature flags), and `Privacy` policy/consent rules.
- **`src/Platform/`**: WordPress platform shell: `Plugin`, lazy `Registry`, `Catalog` (upcoming integrations + local watchlist), `Options` & `GlobalSettings`, `PrivacyGate` (WP Consent API, DNT, role exclusions), `Http\RequestContext` (proxy-safe IP and user agent), shared `EventBus`, shared Event Sources (`WordPressSource`, `WooCommerceSource`, `FormsSource`), and the Integrations Hub + Privacy admin shell (`SettingsPage`, `Notices`).
- **`src/Modules/`**: self-contained integration modules (`PostHog/`, `GA4/`, `Clarity/`, `Webhooks/`). Disabled modules never instantiate or load their runtime classes.

## Requirements

- **Runtime:** PHP 8.2+, WordPress 5.8+. WooCommerce and form plugins (CF7, WPForms, Gravity Forms) are optional.
- **Dev:** PHP 8.2+ and Composer, Node 18+, and Docker / OrbStack (for `wp-env`).

## Local development

```bash
composer install   # PHP dev tools + posthog-php
npm install        # wp-env + build tooling
npm run env:start  # WordPress at http://localhost:8888 (admin / password)
```

`wp-env` bind-mounts this repository directory directly into `wp-content/plugins/tagbridge`. Edits take effect immediately without uploading `dist/tagbridge.zip`.

### Quality checks

```bash
composer lint       # PHPCS (WordPress Coding Standards)
composer lint:fix   # auto-fix formatting
composer test:unit  # PHPUnit unit tests (Core, Platform, Modules)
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

Pushing a version tag (`git tag vX.Y.Z && git push origin vX.Y.Z`) automatically runs lint and unit tests, verifies version headers in `tagbridge.php` and `readme.txt`, builds `dist/tagbridge.zip`, and publishes the GitHub Release via `.github/workflows/release.yml`.

To publish or update a GitHub Release locally, or stage a WordPress.org SVN release:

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
- **Privacy & Consent:** `tagbridge_is_user_excluded`, `tagbridge_privacy_decision`, `tagbridge_consent_api_active`
- **WooCommerce:** `tagbridge_purchase_order_statuses`, `tagbridge_order_checkout_meta`
- **Request Context:** `tagbridge_server_event_ip` (resolution order: filter -> `CF-Connecting-IP` -> `X-Real-IP` -> `X-Forwarded-For` -> public `REMOTE_ADDR`)
- **PostHog:** `tagbridge_posthog_js_config`, `tagbridge_posthog_mask_text_selector`
- **GA4:** `tagbridge_ga4_gtag_config`
- **Clarity:** `tagbridge_clarity_tags`
- **Admin UI:** `tagbridge_module_save_copy`, `tagbridge_after_module_form`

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

## Security

### Custom host, webhook endpoints, and SSRF (known, accepted tradeoff)

When PostHog uses a self-hosted / reverse-proxy URL or Webhooks sends events to an admin-configured `endpoint_url`, the WordPress server makes HTTP requests to that URL (`Modules\PostHog\Connection\Validator`, `posthog-php`, and `Modules\Webhooks\Dispatcher`). A server fetching an admin-supplied URL is the classic shape of a Server-Side Request Forgery (SSRF) vector: a crafted internal URL (such as `http://169.254.169.254/...`) could be reached from inside the host's network.

This is **accepted as-is** for now, because:

- Only users with `manage_options` can save these URLs. Such a user can already install plugins and execute PHP on a single-site install.
- Self-hosted reverse proxies and local/staging webhook receivers are documented use cases. Filtering private/internal IPs via `wp_safe_remote_*` / `wp_http_validate_url()` would break legitimate internal deployments.

If a stricter threat model is needed later (for example multisite with semi-trusted site admins), reject the cloud-metadata link-local range (`169.254.169.254`) before saving so internal reverse proxies keep working.

## History

This project started under the name **HogPress** as a standalone PostHog plugin and was renamed to **Tagbridge** as it evolved into a modular multi-integration platform for WordPress.

## License

GPL-2.0-or-later.

### Reverse proxy and consent notes

Forwarded IP headers are ignored by default. To attribute visitors behind a trusted proxy, use the `tagbridge_trusted_proxy_header` filter to select exactly one header after verifying the immediate peer. For X-Forwarded-For, only the rightmost supplied address is considered; the proxy must append the actual preceding peer. Complex trusted chains may instead supply a verified address through `tagbridge_server_event_ip`.

In Require and Cookieless modes, server events are not sent without consent. Orders without a checkout consent snapshot (including manually-created, imported and renewal orders) do not establish consent. A transport accepting a nonblocking request does not confirm provider delivery.
