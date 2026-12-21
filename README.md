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
  <strong>Curated, tested PHP snippets for WooCommerce store maintenance, SEO hygiene, and operations.</strong><br/>
  Every snippet lives in its own documented folder, every maintenance tool starts with a read-only <strong>Dry-Run</strong>, fails closed on errors, and is covered by end-to-end tests against a real WordPress + WooCommerce stack. Built for a real store; review each snippet and try it on a staging copy before running it on a live shop.
</p>

---

## Snippet Catalog

| Snippet | Category | Summary | Docs |
| :--- | :--- | :--- | :--- |
| [`clean-draft-and-out-of-stock-products`](snippets/clean-draft-and-out-of-stock-products/) | Catalog Hygiene / Bulk Cleanup | Admin page (**WooCommerce → Terméktakarítás**) that moves **draft** and **published out-of-stock** products to the Trash, then empties the Trash. The Dry-Run stores an **approval snapshot**: only the approved product IDs are ever touched, each re-checked first. Server-side progress, a shared owner-token lock, time-boxed batches, and Trash emptying limited to what the tool trashed (or the whole Trash, on request), without per-product page-cache purges (WP Rocket, Cloudflare, LiteSpeed): trashed products are on no public page. **Private** and **backorder** products are always kept. | [README](snippets/clean-draft-and-out-of-stock-products/README.md) |
| [`clean-empty-product-categories`](snippets/clean-empty-product-categories/) | SEO / Taxonomy Hygiene | Admin page (**WooCommerce → Üres kategóriák**) that deletes **truly empty** `product_cat` terms, read straight from the database (avoiding WooCommerce's misleading `$term->count`), deepest-first, from an approval snapshot. Keeps categories with products in any status (including the Trash), categories **linked anywhere** (menus, page and product content, blocks, Elementor, widgets, shortcodes), hand-protected ones (checkbox on the category screen), protected parents and the default category. Fails closed on database errors. | [README](snippets/clean-empty-product-categories/README.md) |
| [`restore-trashed-out-of-stock-products`](snippets/restore-trashed-out-of-stock-products/) | Catalog Hygiene / Recovery | Admin page (**WooCommerce → Lomtár-visszaállítás**) that restores only the trashed products that were **published** before they were trashed (the Trash list cannot tell them apart from drafts): products that were **published** (e.g. out of stock) come back published with their original slug and variations; trashed **drafts stay** in the Trash. Approval snapshot, re-check before every product, time-boxed batches, shared lock; scope: what the cleanup snippet trashed, or every previously published product, optionally within a time window. | [README](snippets/restore-trashed-out-of-stock-products/README.md) |
| [`replace-text-in-yoast-seo-fields`](snippets/replace-text-in-yoast-seo-fields/) | SEO / Content Hygiene | Admin page (**Eszközök → Yoast szövegcsere**) that finds a text in the hand-written **Yoast SEO fields** – SEO title, meta description, Facebook / X title and description, breadcrumb title – of products, pages, posts (drafts too, never the Trash), categories and tags, and in Yoast's title templates, site and organization name, and replaces it after approval (e.g. unify how a brand name is written). Whole-word, case-sensitive matching by default; the Dry run lists every change with a CSV export; compare-and-swap writes skip fields edited since the Dry run; Yoast indexables are rebuilt so the front end changes at once. | [README](snippets/replace-text-in-yoast-seo-fields/README.md) |
| [`pixelyoursite-purchase-once`](snippets/pixelyoursite-purchase-once/) | Tracking / Analytics | For **PixelYourSite Free**: the WooCommerce purchase event (Meta Pixel + Conversions API, GA4) goes out **once per order** instead of on every reload of the thank-you page. Drops repeats in PixelYourSite's own event filter without ever changing its settings; covers orders placed before installation (PixelYourSite's own order flag) and simultaneous loads (atomic per-order claim). No admin page, keep it active. | [README](snippets/pixelyoursite-purchase-once/README.md) |
| [`redirect-deleted-products-to-category`](snippets/redirect-deleted-products-to-category/) | SEO / Redirects | Recovers visitors on product and category URLs that no longer exist, **including products deleted before installation**. Resolution order: administrator redirects → **registry** of URLs that really existed (302 while restorable, 301 after deletion, 410 when nothing related is left) → **deleted categories** (a `/product-category/…` URL that is now a 404 goes to its closest live parent, 301 by default; self-healing, so a re-created category is served again) → **historical heuristic** (longest valid category prefix, closest category with purchasable products, 302 by default) → 404; database errors never produce a guessed 301 / 410. Keeps Google / Meta attribution with a fixed parameter denylist, never caches visitor-specific redirects, never uses the home or Shop page, prevents redirect chains. Admin overview with most-requested old URLs, overrides, CSV export, and batched historical URL import (uncertain / confirmed sources). | [README](snippets/redirect-deleted-products-to-category/README.md) |

---

## Design & Safety Standards

Every snippet in this repository follows the same rules:

1. **Dry-Run first, approval snapshot, authenticated POST + nonce** — Destructive tools start with a read-only Dry-Run that stores exactly what was approved; later batches only touch those items, re-checked right before each change. Every action is an authenticated `POST` with a verified nonce and the matching capability, so links or browser prefetching can never trigger writes.
2. **Fail closed** — If a database query fails or safety cannot be proven, nothing is deleted, and the error message says honestly what already happened.
3. **No overlapping work** — Cleanup batches hold one shared, atomic, owner-token maintenance lock, are time-boxed to stay far below CDN timeouts, and keep their progress on the server.
4. **Database truth over cached counters** — Never trust WooCommerce's filtered `$term->count` or stale transients when deciding whether to delete data.
5. **Zero external dependencies** — Drop directly into **WPCode**, **Code Snippets**, or a `mu-plugin`.
6. **Tested on every push** — PHP 8.0–8.4 lint, ShellCheck, and an [end-to-end suite](tests/e2e/) that installs WordPress, WooCommerce and MariaDB in Docker and drives the real admin AJAX endpoints and redirects ([`.github/workflows/ci.yml`](.github/workflows/ci.yml)).

---

## How to Use a Snippet

1. Open the snippet folder under `snippets/<snippet-name>/` and read its `README.md`.
2. In WordPress Admin, open **Code Snippets → Add New** (or **WPCode → Add Snippet → Add Your Custom Code (PHP Snippet)**).
3. Paste the contents of `snippet.php`, activate it, and run the documented workflow. **Deactivate/remove** one-time maintenance snippets after completion; the redirect and PixelYourSite snippets are meant to stay active.

### Running the tests locally

```bash
bash tests/e2e/run.sh          # needs Docker (with compose), python3, node; KEEP=1 keeps the stack for debugging
```

---

## Related Open-Source WooCommerce Plugins

- [**XML Feeds for WooCommerce**](https://github.com/lugosidomotor/xml-feeds-woocommerce) — Zero-dependency static XML feed generator for Google Merchant Center, Meta/Facebook Catalog (with local WebP→JPEG cache), and Árukereső.
- [**Barion Full Pixel for WooCommerce**](https://github.com/lugosidomotor/barion-full-pixel-woocommerce) — Lightweight GDPR-gated Full Barion Pixel tracking for WooCommerce.

---

## License

Licensed under the **GNU General Public License v2.0 or later** — see [LICENSE](LICENSE) for details.
