# Clean Empty WooCommerce Product Categories (DB-Verified)

An admin page (**WooCommerce → Üres kategóriák**) that safely finds and deletes **truly empty** WooCommerce `product_cat` terms, with a read-only **Dry run** first. It never wipes categories that hold out-of-stock, draft, private, trashed, catalog-hidden, or subcategory products.

> The admin UI labels are in Hungarian: *Dry run*, *Számlálók újraszámolása* (recount term counts), *Üres kategóriák törlése* (delete empty categories).

---

## Why Naive `get_terms()` Scripts Are Dangerous in WooCommerce

Most quick WordPress snippets delete categories where `(int) $term->count === 0`. **On WooCommerce stores, this can cause catastrophic data loss:**

1. **WooCommerce overrides `$term->count` via `wc_change_term_counts()`.** When *Hide out of stock items from the catalog* is enabled, or when term meta counts drift out of sync, `$term->count` can return **`0` for active bestseller categories** that still have live products assigned.
2. **`wp_term_taxonomy.count` ignores `draft`, `private`, and `pending` products.** Deleting a category with `count === 0` silently strips taxonomy assignments from unpublished or seasonal products.
3. **Parent categories with zero direct products** often hold active subcategories; deleting the parent breaks the category hierarchy and breadcrumbs.

### How This Snippet Avoids All Three Traps

A category is deletable **only if ALL of these hold**:

1. **No product in any status** except `auto-draft` is linked to it in `wp_term_relationships` + `wp_posts`. Published, draft, private, pending, scheduled, **and trashed** products all protect it, so a product restored from the Trash never comes back without its category.
2. **`0` in WooCommerce's `product_count_product_cat` term meta.**
3. **No protected descendant**: every child and grandchild is deletable too.
4. **Not the WooCommerce `default_product_cat`** (e.g. *Uncategorized*).

The Dry run shows exactly why each protected category is kept:

| Row in the table | Meaning |
| :--- | :--- |
| *Törölhető (teljesen üres)* | Deletable: passes every check above |
| *Védett: közzétett termék van benne* | Has published products |
| *Védett: csak vázlat / privát termék van benne* | Only draft, private, pending, or scheduled products |
| *Védett: csak lomtárban lévő termék van benne* | Only trashed products; deletable after the product Trash is emptied |
| *Védett: elavult WooCommerce-számláló* | No products in the database, but WooCommerce's term meta still says otherwise; click *Számlálók újraszámolása*, then check again |
| *Védett: nem üres alkategóriája van* | Has a protected subcategory |
| *Alapértelmezett kategória* | The default product category, never deleted |

---

## Safety Design

- **Dry run first.** The delete button stays disabled until a read-only Dry run has listed every deletable category with its full path, slug, and ID.
- **Deepest first.** Subcategories are deleted before their parents, and a term that still has any child is skipped, so nothing is ever re-parented.
- **Re-checked right before deletion.** Each term's products, term meta, children, and default-category status are read again immediately before `wp_delete_term()`.
- **WordPress-native deletion.** Uses `wp_delete_term()` (never raw SQL), so `wp_term_taxonomy`, `wp_termmeta`, and object caches stay clean; WooCommerce term counts are recounted (`wc_recount_all_terms()`) when the run finishes.
- **Authenticated AJAX POST only.** `check_ajax_referer()` nonce plus the `manage_product_terms` and `delete_product_terms` capabilities.
- **Batches of 25, survives timeouts.** If a request returns a non-JSON page (e.g. a Cloudflare 524) or the network drops, the page waits 10 seconds and retries, up to 3 times in a row; the batch finishes on the server even if the browser stops waiting.
- **Stops on the first error**; a batch that changes nothing is treated as an error, so the loop can never spin forever.

---

## Files in This Folder

| File | Purpose |
| :--- | :--- |
| [`snippet.php`](snippet.php) | Self-contained PHP snippet for **WPCode** / **Code Snippets** that adds the admin page and the AJAX handler. |
| [`wp-cli.sh`](wp-cli.sh) | Companion **WP-CLI** shell script (`--dry-run` by default; `--delete` creates a `wp db export` backup first). Same emptiness rules. |

---

## Quick Start

### Method 1: Admin Page (No SSH Required)

1. **Back up your database** (e.g. Hostinger hPanel / UpdraftPlus / hosting snapshot).
2. Add a new PHP snippet in **WPCode** or **Code Snippets**, paste [`snippet.php`](snippet.php), set it to run in the **admin area**, and **Activate**.
3. Open **WooCommerce → Üres kategóriák** and click **Dry run**. Review the table and the list of deletable categories.
4. If *elavult WooCommerce-számláló* is not zero, click **Számlálók újraszámolása** first.
5. Click **Üres kategóriák törlése** and confirm.
6. **Deactivate and delete the snippet** once the cleanup is finished.

> Running a product cleanup too (e.g. [`clean-draft-and-out-of-stock-products`](../clean-draft-and-out-of-stock-products/))? Empty the product Trash **first**. Categories that only hold trashed products stay protected until then.

### Method 2: WP-CLI (SSH)

```bash
# 1. Safe dry-run preview (default, makes zero changes)
bash wp-cli.sh /path/to/wordpress

# 2. Automatic DB backup + live delete + cache flush
bash wp-cli.sh /path/to/wordpress --delete
```

---

## Post-Cleanup SEO Checklist

1. **Check navigation menus and homepage widgets** (**Appearance → Menus** and page-builder blocks) so no menu item links to a deleted category (e.g. old seasonal promo categories).
2. **Purge page cache and CDN cache** (e.g. WP Rocket + Cloudflare) so your XML sitemap (`product_cat-sitemap.xml`) reflects the cleaned taxonomy.
3. **Check Google Search Console after 7 days** under *Indexing → Pages → Not found (404)*; if a deleted category had external backlinks, add a `301` redirect to its parent category.
