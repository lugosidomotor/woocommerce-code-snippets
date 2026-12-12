<p align="center">
  <img src="docs/assets/hero-banner.svg" alt="WooCommerce Code Snippets" width="100%" />
</p>

<p align="center">
  <a href="https://github.com/lugosidomotor/woocommerce-code-snippets/actions/workflows/ci.yml">
    <img src="https://img.shields.io/github/actions/workflow/status/lugosidomotor/woocommerce-code-snippets/ci.yml?style=flat-square&label=CI" alt="CI Status" />
  </a>
  <img src="https://img.shields.io/badge/PHP-8.0%E2%80%938.4-777BB4?style=flat-square" alt="PHP 8.0-8.4" />
  <img src="https://img.shields.io/badge/WooCommerce-7.0%2B-96588A?style=flat-square" alt="WooCommerce 7.0+" />
  <a href="LICENSE">
    <img src="https://img.shields.io/badge/License-GPL--2.0--or--later-10B981?style=flat-square" alt="License GPL-2.0-or-later" />
  </a>
</p>

<p align="center">
  <strong>Curated, tested PHP &amp; WP-CLI snippets for WooCommerce store maintenance, SEO hygiene, and operations.</strong><br/>
  Every snippet lives in its own documented folder, starts with a read-only <strong>Dry-Run</strong>, fails closed on errors, and avoids common WordPress/WooCommerce pitfalls. Built and tested for a real store; review each snippet and try it on a staging copy before running it on a live shop.
</p>

---

## Snippet Catalog

| Snippet | Category | Summary | Docs |
| :--- | :--- | :--- | :--- |
| [`clean-empty-product-categories`](snippets/clean-empty-product-categories/) | SEO / Taxonomy Hygiene | Admin page (**WooCommerce → Üres kategóriák**) that finds **truly empty** `product_cat` terms by querying `wp_term_relationships` + `wp_posts` directly (avoiding WooCommerce's misleading `$term->count` trap) and deletes them deepest-first after a read-only **Dry-Run**. Categories with published, draft, private, or trashed products, menu items, manually protected terms, protected subcategories, and `default_product_cat` are always kept; fails closed on database errors. The WP-CLI script reuses the same PHP functions. | [README](snippets/clean-empty-product-categories/README.md) |
| [`clean-draft-and-out-of-stock-products`](snippets/clean-draft-and-out-of-stock-products/) | Catalog Hygiene / Bulk Cleanup | Admin page (**WooCommerce → Terméktakarítás**) that moves **draft** and **published out-of-stock** products to the Trash in small, CDN-timeout-safe batches after a read-only **Dry-Run**, then optionally empties the product Trash. **Private** and **backorder** products are always kept, and every product is re-checked right before it is touched. | [README](snippets/clean-draft-and-out-of-stock-products/README.md) |
| [`redirect-deleted-products-to-category`](snippets/redirect-deleted-products-to-category/) | SEO / Redirects | When a product URL with a category path (`/shop/%product_cat%/…`) would return **404** (deleted, trashed, or draft product), sends a **301** to its category, or the closest parent category that still shows products. Conservative: the whole category path must exist, and anything else (typos, junk segments, pagination, bot probes) keeps its 404 — no fallback to the Shop page. Runs only on front-end 404s, after WordPress' canonical redirect, and keeps only marketing parameters (`utm_*`, `gclid`, `fbclid`…). | [README](snippets/redirect-deleted-products-to-category/README.md) |

---

## Design & Safety Standards

Every snippet added to this repository follows strict production-safety rules:

1. **Dry-Run first, authenticated POST + Nonce to mutate** — Every maintenance tool starts with a read-only Dry-Run; destructive actions require an authenticated `POST` with a verified nonce and the matching capability (e.g. `manage_woocommerce`, `manage_product_terms`), so browser prefetching or links can never trigger unintended writes. Admin tools run in small batches that stay under CDN timeouts, hold a server-side lock so batches never overlap, and stop on the first error.
2. **Fail closed** — If a database query fails or safety cannot be proven, nothing is deleted.
3. **Database truth over cached counters** — Never trust WooCommerce's filtered `$term->count` or stale transients when deciding whether to delete data.
4. **Zero external dependencies** — Drop directly into **WPCode**, **Code Snippets**, a temporary `mu-plugin`, or run via **WP-CLI**.
5. **CI-verified across PHP 8.0–8.4** — Every push and pull request lints all `.php` and `.sh` files via [`.github/workflows/ci.yml`](.github/workflows/ci.yml).

---

## How to Use a Snippet

### Option A: WPCode / Code Snippets Plugin (No SSH required)
1. Open the snippet folder under `snippets/<snippet-name>/` and read its `README.md`.
2. In WordPress Admin, open **Code Snippets → Add New** (or **WPCode → Add Snippet → Add Your Custom Code (PHP Snippet)**).
3. Paste the contents of `snippet.php`, activate it, run the documented workflow, and **deactivate/remove** one-time maintenance snippets immediately after completion.

### Option B: WP-CLI (SSH / VPS / Hostinger)
Many snippets include a `wp-cli.sh` companion script with built-in dry-run preview and `wp db export` backup instructions.

---

## Related Open-Source WooCommerce Plugins

- [**XML Feeds for WooCommerce**](https://github.com/lugosidomotor/xml-feeds-woocommerce) — Zero-dependency static XML feed generator for Google Merchant Center, Meta/Facebook Catalog (with local WebP→JPEG cache), and Árukereső.
- [**Barion Full Pixel for WooCommerce**](https://github.com/lugosidomotor/barion-full-pixel-woocommerce) — Lightweight GDPR-gated Full Barion Pixel tracking for WooCommerce.

---

## License

Licensed under the **GNU General Public License v2.0 or later** — see [LICENSE](LICENSE) for details.
