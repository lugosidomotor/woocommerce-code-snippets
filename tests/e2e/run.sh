#!/usr/bin/env bash
# End-to-end tests: disposable WordPress + WooCommerce + MariaDB stack, real admin AJAX and HTTP.
#
# Usage:  bash tests/e2e/run.sh          (KEEP=1 keeps the stack running afterwards for debugging)
# Needs:  docker (with compose), python3, node, curl
set -euo pipefail

cd "$(dirname "$0")"
REPO="$(cd ../.. && pwd)"
URL="http://127.0.0.1:8089"

dc() {
  docker compose -f docker-compose.yml "$@"
}

wpc() {
  dc exec -T -u www-data -e WP_CLI_CACHE_DIR=/tmp/wpcli wp wp "$@"
}

install_file() { # source, name inside wp-content/mu-plugins
  dc cp "$1" "wp:/var/www/html/wp-content/mu-plugins/$2"
  dc exec -T wp chown www-data:www-data "/var/www/html/wp-content/mu-plugins/$2"
}

# shellcheck disable=SC2329  # invoked by the EXIT trap below
cleanup() {
  if [[ "${KEEP:-0}" != "1" ]]; then
    dc down -v >/dev/null 2>&1 || true
  fi
}
trap cleanup EXIT

dc down -v >/dev/null 2>&1 || true
dc up -d

echo "Waiting for WordPress..."
for _ in $(seq 1 90); do
  if curl -fs -o /dev/null -H 'Host: localhost:8089' "${URL}/wp-admin/install.php"; then
    break
  fi
  sleep 2
done

dc exec -T wp bash -c 'curl -fsSL -o /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar && chmod +x /usr/local/bin/wp'

wpc core install --url=http://localhost:8089 --title=E2E --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
wpc rewrite structure '/%postname%/'
wpc plugin install woocommerce --activate
wpc eval 'WC_Install::create_pages(); update_option("woocommerce_permalinks", ["product_base" => "/shop/%product_cat%/", "category_base" => "product-category", "tag_base" => "product-tag", "attribute_base" => "", "use_verbose_page_rules" => false]); update_option("woocommerce_coming_soon", "no");'
wpc rewrite flush

dc exec -T wp mkdir -p /var/www/html/wp-content/mu-plugins
install_file "${REPO}/snippets/clean-draft-and-out-of-stock-products/snippet.php" clean-draft-and-out-of-stock-products.php
install_file "${REPO}/snippets/clean-empty-product-categories/snippet.php" clean-empty-product-categories.php
install_file "${REPO}/snippets/restore-trashed-out-of-stock-products/snippet.php" restore-trashed-out-of-stock-products.php
install_file test-hooks.php zz-e2e-test-hooks.php
install_file test-fake-purgers.php zz-e2e-fake-purgers.php

# Fixtures run BEFORE the redirect snippet exists, so its back-fill can be tested.
dc cp fixtures.php wp:/tmp/fixtures.php
wpc eval-file /tmp/fixtures.php
install_file "${REPO}/snippets/redirect-deleted-products-to-category/snippet.php" redirect-deleted-products-to-category.php

# Warm up (WooCommerce finishes its first-run tasks on the first requests).
for _ in 1 2 3; do curl -s -o /dev/null -H 'Host: localhost:8089' "${URL}/" || true; done

OUT_DIR="$(mktemp -d)"
status=0
E2E_OUT="${OUT_DIR}" python3 test_suite.py || status=1
E2E_OUT="${OUT_DIR}" python3 test_redirect.py || status=1
E2E_OUT="${OUT_DIR}" python3 test_restore.py || status=1
E2E_OUT="${OUT_DIR}" python3 test_purges.py || status=1

# Yoast SEO only for the last test, so it cannot affect the others.
wpc plugin install wordpress-seo --activate >/dev/null
install_file "${REPO}/snippets/replace-text-in-yoast-seo-fields/snippet.php" replace-text-in-yoast-seo-fields.php
E2E_OUT="${OUT_DIR}" python3 test_yoast_replace.py || status=1

# PixelYourSite Free, pinned to the version the purchase-once snippet was tested with; the test installs the snippet.
wpc plugin install pixelyoursite --version=11.4.9.1 --activate >/dev/null
install_file test-pys-hooks.php zz-e2e-pys-hooks.php
E2E_OUT="${OUT_DIR}" python3 test_pys_purchase_once.py || status=1
exit "${status}"
