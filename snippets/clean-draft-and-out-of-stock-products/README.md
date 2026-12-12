# Clean Draft & Out-of-Stock WooCommerce Products

An admin page (**WooCommerce → Terméktakarítás**) that removes **draft** products and **published out-of-stock** products in three explicit steps: read-only **Dry run → move to Trash → empty the product Trash**. Private products and products on backorder are always kept.

> The admin UI labels are in Hungarian: *Dry run*, *Lomtárba helyezés* (move to Trash), *Lomtár ürítése* (empty Trash).

---

## What Gets Removed and What Is Kept

| Product | Action |
| :--- | :--- |
| `draft` | Moved to Trash |
| `publish` + stock status `outofstock` | Moved to Trash |
| `publish` + stock status `onbackorder` | **Kept** |
| `publish` + stock status `instock` | **Kept** |
| `private` (any stock status) | **Kept** |
| `pending` / `future` (scheduled) | **Kept** (never queried) |
| Already in Trash | Permanently deleted **only** by *Lomtár ürítése* |

> **Note:** *Lomtár ürítése* empties the **whole** product Trash, including products that were trashed earlier by other means. The confirmation dialog shows the exact count first.

---

## Safety Design

- **Dry run first.** The action buttons stay disabled until a read-only Dry run has shown the counts (drafts, out-of-stock, total to remove, remaining published, private, currently in Trash).
- **Trash before delete.** Moving to Trash is reversible (**Products → Trash → Restore**); permanent deletion is a separate, confirmed step.
- **Refuses to run without a Trash.** If `EMPTY_TRASH_DAYS` is `0` (WordPress Trash disabled), the move step stops instead of deleting anything directly.
- **Authenticated AJAX POST only.** `check_ajax_referer()` nonce, plus `manage_woocommerce`, `delete_products`, `delete_others_products`, `delete_published_products`, and a per-product `delete_post` check.
- **Re-checks every product right before acting.** Status and `_stock_status` are read again immediately before each product is touched, so anything restocked or published since the Dry run is skipped.
- **WooCommerce-native deletion.** Uses `WC_Product::delete()`, so variations, product lookup tables, and caches are handled by WooCommerce itself.
- **Small batches**: 50 drafts, but only 10 published or trashed products per request, because trashing a published product triggers cache purges (page cache, CDN, SEO plugins). This keeps every request well under CDN timeouts such as Cloudflare's 100 seconds. Term counts are recounted once per batch (`wp_defer_term_counting()`), and a batch finishes even if the browser stops waiting (`ignore_user_abort()`).
- **Survives timeouts**: if a request returns a non-JSON page (e.g. a Cloudflare 524) or the network drops, the page waits 10 seconds and retries, up to 3 times in a row. This is safe, because every product is re-checked on the server.
- **Stops on the first error** and reports the product ID; a batch that changes nothing is treated as an error, so the loop can never spin forever.

---

## Files in This Folder

| File | Purpose |
| :--- | :--- |
| [`snippet.php`](snippet.php) | Self-contained PHP snippet for **WPCode** / **Code Snippets** that adds the admin page and the AJAX handler. |

---

## Quick Start

1. **Back up your database** (e.g. Hostinger hPanel / UpdraftPlus / hosting snapshot).
2. Add a new PHP snippet in **WPCode** or **Code Snippets**, paste [`snippet.php`](snippet.php), set it to run in the **admin area**, and **Activate**.
3. Open **WooCommerce → Terméktakarítás** and click **Dry run**. Review the counts.
4. Click **Lomtárba helyezés** and confirm. Check the shop; anything trashed by mistake can still be restored from **Products → Trash**.
5. When you are sure, click **Lomtár ürítése** and confirm. This is **permanent**.
6. **Deactivate and delete the snippet** once the cleanup is finished.

---

## Before You Empty the Trash

Permanent deletion has side effects beyond the product itself:

- **Reviews are deleted** together with the product (WordPress deletes a post's comments with it).
- **Images stay** in the Media Library; they are not removed.
- **Existing orders keep their line items** (name, price, quantity), but links from the order to the product stop working.
- **Product URLs start returning 404.** Search results, ads, price-comparison feeds, social posts, and backlinks that point to these products will break.

---

## Post-Cleanup Checklist

1. **Regenerate your product feeds** (Google Merchant Center, Meta catalog, price-comparison sites) so removed products disappear from ads.
2. **Purge page cache and CDN** (e.g. WP Rocket + Cloudflare) and let the XML sitemap refresh.
3. **Redirect deleted products to their category** with [`redirect-deleted-products-to-category`](../redirect-deleted-products-to-category/), which sends every deleted product URL to the closest category that still has products (`301`), so nothing is left returning 404.
4. **Check Google Search Console after 7 days** under *Indexing → Pages → Not found (404)*.
