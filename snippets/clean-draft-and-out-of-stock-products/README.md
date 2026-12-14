# Clean Draft & Out-of-Stock WooCommerce Products

An admin page (**WooCommerce → Terméktakarítás**) that removes **draft** products and **published out-of-stock** products in explicit steps: read-only **Dry run (approval) → move to Trash → empty the Trash**. Private products and products on backorder are always kept.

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
| `pending` / `future` (scheduled) | **Kept** (never selected) |
| In the Trash | Permanently deleted **only** by *Lomtár ürítése*, from the approved snapshot |

---

## Safety Design

- **Approval snapshot.** The Dry run stores, for the current user, the exact product IDs it showed (valid for 24 hours). *Move to Trash* and *Empty Trash* only ever process IDs from that snapshot. A product that becomes eligible later (e.g. an import marks it out of stock) is **not** included until you run a new Dry run.
- **Re-checked right before every change.** Status and `_stock_status` are read again immediately before a product is trashed, and Trash status before it is deleted; anything restocked, published, or restored since the Dry run is skipped.
- **Two Trash scopes.** *Empty Trash* defaults to **only the products this tool moved to the Trash**. The alternative scope deletes the **whole product Trash** as captured by the Dry run. To empty what you just trashed, run a new Dry run first; that is your explicit approval of the permanent delete.
- **Server-side progress.** The position within the snapshot is stored on the server after every batch, so the counter stays accurate even if a response is lost, and a stopped run continues where it ended.
- **Shared owner-token lock.** Every batch holds one atomic maintenance lock (`wc_maintenance_lock`, also used by the category cleanup). It is self-expiring, and only its owner can release it. A retry that arrives while a batch is still running gets "busy" and waits.
- **Time-boxed batches.** At most 50 products per request, and no new product is started after ~20 seconds (filter: `wcpc_batch_seconds`). This keeps requests far below CDN timeouts (Cloudflare's default is 125 seconds), even when trashing a product triggers slow cache purges. Term and review counts are recounted once per batch.
- **No cache purges while emptying the Trash.** A trashed product is on no public page, so deleting it permanently changes no cached page. During *Lomtár ürítése* the page-cache purge callbacks of **WP Rocket** (`rocket_clean_post`), the **Cloudflare plugin** (APO) and **LiteSpeed Cache** are detached for that request and attached again afterwards. On a real store a permanent delete took about 2 seconds per product with these plugins active, and WordPress' own *Empty Trash* button, which deletes everything in one request, ran into Cloudflare's timeout; the purges (Cloudflare API calls, cache files, the preload they trigger) are the part a trashed product never needs. *Lomtárba helyezés* keeps the purges, because those pages do change. The progress line shows the measured seconds per product. To keep the purges anyway: `add_filter( 'wcpc_skip_cache_purge_on_empty', '__return_false' );`
- **Sensible retries.** Server and CDN errors (5xx such as a Cloudflare 524, 408, and 429 with `Retry-After`) and network drops are retried up to 3 times with growing, jittered waits. An expired session, a missing permission, or any unexpected response stops immediately.
- **Refuses to run without a Trash.** If `EMPTY_TRASH_DAYS` is `0`, the move step stops instead of deleting anything directly.
- **Authenticated AJAX POST only.** Nonce, plus `manage_woocommerce`, `delete_products`, `delete_others_products`, `delete_published_products`, and a per-product `delete_post` check. Deletion uses WooCommerce's own `WC_Product::delete()`.

---

## Files in This Folder

| File | Purpose |
| :--- | :--- |
| [`snippet.php`](snippet.php) | Self-contained PHP snippet for **WPCode** / **Code Snippets** that adds the admin page and the AJAX handler. |

---

## Quick Start

1. **Back up your database**, and pause any product import or stock sync for the duration.
2. Activate [`redirect-deleted-products-to-category`](../redirect-deleted-products-to-category/) **first**, so every trashed product URL is recorded.
3. Add a new PHP snippet in **WPCode** or **Code Snippets**, paste [`snippet.php`](snippet.php), run it in the **admin area**, and **Activate**.
4. Open **WooCommerce → Terméktakarítás** and click **Dry run**. The counts shown are what you approve.
5. Click **Lomtárba helyezés** and confirm. You can close the page and come back; the progress is kept.
6. Check the shop. Anything trashed by mistake can be restored from **Products → Trash**.
7. When you are sure: run **Dry run** again, choose the scope, then click **Lomtár ürítése**. This is **permanent**. Only empty the Trash? Run the Dry run and click **Lomtár ürítése** only: the Dry run itself moves nothing, and **Lomtárba helyezés** is a separate button with its own confirmation. Prefer this over WordPress' *Empty Trash* button, which deletes the whole Trash in one request and times out on large stores.
8. **Deactivate and delete the snippet** once the cleanup is finished.

> WordPress empties the Trash automatically after `EMPTY_TRASH_DAYS` (30 days by default). If you need longer to decide, raise it in `wp-config.php`, e.g. `define( 'EMPTY_TRASH_DAYS', 60 );`.

---

## Before You Empty the Trash

- **Reviews are deleted** together with the product (WordPress deletes a post's comments with it).
- **Images stay** in the Media Library.
- **Existing orders keep their line items** (name, price, quantity), but links from the order to the product stop working.
- **Product URLs stop existing.** With the redirect snippet active they lead to the closest surviving category (or `410 Gone`); without it they return `404`.

---

## Post-Cleanup Checklist

1. **Regenerate your product feeds** (Google Merchant Center, Meta catalog, price-comparison sites) so removed products disappear from ads.
2. **Purge page cache and CDN** (e.g. WP Rocket + Cloudflare) and let the XML sitemap refresh.
3. **Then clean up empty categories** with [`clean-empty-product-categories`](../clean-empty-product-categories/) (after the Trash is emptied).
4. **Check Google Search Console after 7 days** under *Indexing → Pages*.
