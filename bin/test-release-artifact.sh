#!/usr/bin/env bash
# Test the actual production ZIP on a newly provisioned disposable WP environment.
set -euo pipefail
[[ "${CI:-}" == true ]] || { echo 'Only run this fault/upgrade fixture in disposable CI.' >&2; exit 1; }
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
fixture="$(mktemp -d "${RUNNER_TEMP:?}/tagbridge-release-qa.XXXXXX")"
wp_env="$root/node_modules/.bin/wp-env"
version="$(node -p 'require(process.argv[1]).version' "$root/package.json")"
export NODE_OPTIONS="${NODE_OPTIONS:+$NODE_OPTIONS }--no-network-family-autoselection"
cleanup() {
  local status=$?
  (cd "$fixture" && "$wp_env" stop) || status=1
  exit "$status"
}
trap cleanup EXIT
bash "$root/bin/build-zip.sh" "$fixture/tagbridge.zip"
cp -R "$root/tests/integration" "$fixture/integration"
curl --fail --silent --show-error --location --max-time 60 https://downloads.wordpress.org/plugin/tagbridge.0.5.0.zip -o "$fixture/tagbridge.0.5.0.zip"
curl --fail --silent --show-error --location --max-time 60 https://downloads.wordpress.org/plugin/plugin-check.2.2.0.zip -o "$fixture/plugin-check.2.2.0.zip"
(
  cd "$fixture"
  printf '%s\n' '7732695c7fb955b7440078e52424d4774921309237eeb43a32a67851f61e7aad  tagbridge.0.5.0.zip' 'c9d26a644c4be2f7eb6223e837b2b38a9780a7873e7db30f49507412d541243b  plugin-check.2.2.0.zip' | sha256sum --check
  # Install the verified published archive on a shared parent mount so
  # all CLI invocations and the test WordPress container see the same files.
  mkdir plugins
  unzip -q tagbridge.0.5.0.zip -d plugins
  test -f plugins/tagbridge/tagbridge.php
  cat > .wp-env.json <<'JSON'
{
  "core": "https://wordpress.org/wordpress-7.2.zip",
  "phpVersion": "8.2",
  "plugins": ["https://downloads.wordpress.org/plugin/woocommerce.11.4.2.zip"],
  "mappings": {"wp-content/qa-fixtures":".","wp-content/plugins":"./plugins"},
  "config": {"WP_MEMORY_LIMIT":"512M","WP_MAX_MEMORY_LIMIT":"512M","WP_DEBUG":true,"WP_DEBUG_LOG":true,"WP_DEBUG_DISPLAY":false,"WP_HTTP_BLOCK_EXTERNAL":true,"DISABLE_WP_CRON":true,"TAGBRIDGE_DELIVERY_SMOKE_TEST":true},
  "env": {"tests":{"config":{"TAGBRIDGE_DELIVERY_SMOKE_TEST":true,"DISABLE_WP_CRON":true,"WP_HTTP_BLOCK_EXTERNAL":true,"WP_MEMORY_LIMIT":"512M","WP_MAX_MEMORY_LIMIT":"512M"}}}
}
JSON
  "$wp_env" start
  wp() { "$wp_env" run tests-cli wp "$@"; }
  # The directory containing the verified 0.5.0 release is on the
  # shared parent mount, not a mount of the plugin directory itself.
  # WordPress can replace that directory in place during the upgrade.
  wp plugin list --fields=name,status,version
  wp plugin activate tagbridge
  wp plugin is-active tagbridge
  wp plugin get tagbridge --field=version
  wp eval 'WP_CLI::log("Upgrade fixture: test guard=" . (defined("TAGBRIDGE_DELIVERY_SMOKE_TEST") && TAGBRIDGE_DELIVERY_SMOKE_TEST ? "yes" : "no") . "; version=" . (defined("TAGBRIDGE_VERSION") ? TAGBRIDGE_VERSION : "not loaded") . "; external HTTP blocked=" . (defined("WP_HTTP_BLOCK_EXTERNAL") && WP_HTTP_BLOCK_EXTERNAL ? "yes" : "no"));'
  wp eval-file /var/www/html/wp-content/qa-fixtures/integration/upgrade-smoke.php seed
  wp plugin install /var/www/html/wp-content/qa-fixtures/tagbridge.zip --force
  wp plugin list --fields=name,status,version
  wp plugin is-active tagbridge
  wp plugin get tagbridge --field=version
  wp eval-file /var/www/html/wp-content/qa-fixtures/integration/upgrade-smoke.php verify "$version"
  wp wc hpos enable --with-sync
  wp eval 'if ("yes" !== get_option("woocommerce_custom_orders_table_enabled") || "yes" !== get_option("woocommerce_custom_orders_table_data_sync_enabled")) WP_CLI::error("HPOS sync not enabled"); else WP_CLI::success("HPOS+compatibility mode confirmed");'
  wp eval-file /var/www/html/wp-content/qa-fixtures/integration/woocommerce-smoke.php
  wp wc hpos compatibility-mode disable
  wp eval 'if ("yes" !== get_option("woocommerce_custom_orders_table_enabled") || "yes" === get_option("woocommerce_custom_orders_table_data_sync_enabled")) WP_CLI::error("HPOS-only not enabled"); else WP_CLI::success("HPOS-only mode confirmed");'
  wp eval-file /var/www/html/wp-content/qa-fixtures/integration/woocommerce-smoke.php
  wp wc hpos compatibility-mode enable
  wp wc hpos sync
  wp wc hpos disable --with-sync
  wp eval 'if ("yes" === get_option("woocommerce_custom_orders_table_enabled")) WP_CLI::error("Legacy datastore not enabled"); else WP_CLI::success("Legacy posts mode confirmed");'
  wp eval-file /var/www/html/wp-content/qa-fixtures/integration/woocommerce-smoke.php
  wp plugin install /var/www/html/wp-content/qa-fixtures/plugin-check.2.2.0.zip --activate
  # Plugin Check 2.2.0 returns success even when findings are printed.
  # Require its explicit clean-completion message, not a particular table layout.
  check_package() {
    if ! wp plugin check tagbridge --format=table --no-color "$@" 2>&1 | tee "$fixture/plugin-check.log"; then
      return 1
    fi
    if grep -Eq '^[[:space:]]*[0-9]+[[:space:]]+[0-9]+[[:space:]]+(ERROR|WARNING)[[:space:]]' "$fixture/plugin-check.log" ||
       ! grep -Eq '^[[:space:]]*Success: Checks complete\. No errors found\.[[:space:]]*$' "$fixture/plugin-check.log"; then
      echo 'Plugin Check did not complete with zero findings.' >&2
      return 1
    fi
  }
  check_package
  check_package --require=./wp-content/plugins/plugin-check/cli.php
)
