# Restore Trashed Out-of-Stock WooCommerce Products

An admin page (**WooCommerce → Lomtár-visszaállítás**) that brings back the products that were **published**
when they were moved to the Trash, typically the *published, out-of-stock* products removed together with
drafts by [`clean-draft-and-out-of-stock-products`](../clean-draft-and-out-of-stock-products/), and leaves
trashed **drafts** in the Trash.

> The admin UI labels are in Hungarian: *Dry run*, *Visszaállítás* (restore).

## Why a Tool Instead of "Restore"

The Trash list does not show which product was **published** and which was a **draft** before it was trashed.
With thousands of products, picking the published ones by hand is not practical, and a bulk **Restore** of the
whole Trash would bring the drafts back as well.

WordPress keeps the status a post had before it was trashed (`_wp_trash_meta_status`). This tool selects by it
and restores only products whose previous status was `publish`, to that status. (For products WooCommerce
already restores the previous status instead of WordPress' default *draft* – `WC_Post_Data` hooks
`wp_untrash_post_status`; the tool enforces the same explicitly, so it does not depend on it.)

## What Comes Back

| Product in the Trash | Result |
| --- | --- |
| Published when trashed (e.g. out of stock) | **Restored as published**, original URL slug, variations restored to their own previous status (enabled / disabled) |
| Draft when trashed | Stays in the Trash |
| Private / pending / unknown when trashed | Stays in the Trash |

Stock status, prices and SKUs are not changed: out-of-stock products come back **out of stock**.

## Scope

- **Takarító eszköz** (default): only products the cleanup snippet moved to the Trash (its `wcpc_trashed_ids`
  list) that were published at that moment.
- **Minden korábban közzétett**: every trashed product that was published before it was trashed.
- Optional time window: only products trashed in the last 24 hours, 3 days or 7 days.

## Safety

- **Approval snapshot.** The Dry run stores the exact product IDs for the current user (valid for 24 hours) and
  shows the first 50. *Visszaállítás* only processes that list.
- **Re-checked right before every product.** A product that is no longer in the Trash, or whose previous status
  is not `publish`, is skipped. A product restored by hand in the meantime (as a draft) is never republished.
- **Time-boxed batches.** At most 25 products per request and no new product after ~20 seconds (filters:
  `wcrt_batch_size`, `wcrt_batch_seconds`). Each restore triggers cache purges (WP Rocket, Cloudflare), so small
  batches keep the origin responsive.
- **Shared owner-token lock** (`wc_maintenance_lock`, the same as the other maintenance snippets), server-side
  progress, safe to click again after an interruption.
- Restored products are removed from the cleanup snippet's Trash list, so its *Lomtár ürítése* (tool scope)
  can never delete them.

## Usage

1. Do it at a quiet time and **turn off WP Rocket preloading** (WP Rocket → Preload) for the duration.
2. Paste `snippet.php` into **Code Snippets** / **WPCode** (PHP, Run Everywhere) and activate it.
3. Open **WooCommerce → Lomtár-visszaállítás**. Check the counts: *közzétett volt* (will come back) and
   *vázlat volt* (stays).
4. Pick the scope, click **Dry run**, and check the sample list.
5. Click **Visszaállítás** and leave the page open until it says *KÉSZ*. If it stops, click again: it continues.
6. Check a few products on the shop, turn WP Rocket preloading back on, and **deactivate the snippet**.

If [`redirect-deleted-products-to-category`](../redirect-deleted-products-to-category/) is active, it removes the
temporary (302) redirects of the restored products by itself. The product feeds pick the products up again on
their next regeneration.

## Tests

`tests/e2e/test_restore.py` runs against a real WordPress + WooCommerce stack: it reproduces the mistake with
the cleanup snippet (drafts and published out-of-stock products, including a variable product with an enabled
and a disabled variation, trashed together), then checks the restore: published status, original slug, stock
status, variation statuses, drafts and hand-trashed products left alone, the busy lock, a repeated run, the
"all" scope with a time window, and a product restored by hand in between.
