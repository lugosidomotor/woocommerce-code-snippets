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
3. **Not used in a navigation menu** (menu items pointing to the category are detected automatically).
4. **Not marked protected**: term meta `_wc_cleanup_protected` = `yes`, or listed by the `wcec_protected_term_ids` filter (see [Protecting Categories](#protecting-categories)).
5. **Not the WooCommerce `default_product_cat`** (e.g. *Uncategorized*).
6. **No protected descendant**: every child and grandchild is deletable too.

The Dry run shows exactly why each protected category is kept:

| Row in the table | Meaning |
| :--- | :--- |
| *Törölhető (teljesen üres)* | Deletable: passes every check above |
| *Védett: közzétett termék van benne* | Has published products |
| *Védett: csak vázlat / privát termék van benne* | Only draft, private, pending, or scheduled products |
| *Védett: csak lomtárban lévő termék van benne* | Only trashed products; deletable after the product Trash is emptied |
| *Védett: menüben szerepel vagy kézzel védett* | Used in a navigation menu, or protected by term meta / filter |
| *Védett: védett alkategóriája van* | Has a protected subcategory |
| *Védett: elavult WooCommerce-számláló* | No products in the database, but WooCommerce's term meta still says otherwise; click *Számlálók újraszámolása*, then check again |
| *Alapértelmezett kategória* | The default product category, never deleted |

---

## Safety Design

- **Fails closed.** If any database query fails (the scan, the menu lookup, or the per-term re-check), the run stops and nothing is deleted in that step.
- **Never overlaps.** Each deletion batch (and the recount) holds an atomic, self-expiring server-side lock shared by the admin page and WP-CLI; a second request gets "busy" and waits.
- **Dry run first.** The delete button stays disabled until a read-only Dry run has listed every deletable category with its full path, slug, and ID.
- **Deepest first.** Subcategories are deleted before their parents, and a term that still has any child is skipped, so nothing is ever re-parented.
- **Re-checked right before deletion.** Each term's products, term meta, children, menu usage, manual protection, and default-category status are read again immediately before `wp_delete_term()`.
- **WordPress-native deletion.** Uses `wp_delete_term()` (never raw SQL), so `wp_term_taxonomy`, `wp_termmeta`, and object caches stay clean; WooCommerce term counts are recounted (`wc_recount_all_terms()`) when the run finishes.
- **Authenticated AJAX POST only.** `check_ajax_referer()` nonce plus the `manage_product_terms` and `delete_product_terms` capabilities.
- **Batches of 25, sensible retries.** Server and CDN errors (5xx, e.g. a Cloudflare 524) and network drops are retried up to 3 times with growing waits (10, 20, 40 s); an expired session or missing permission stops immediately. A batch finishes on the server even if the browser stops waiting.
- **Stops on the first error**; a batch that changes nothing is treated as an error, so the loop can never spin forever.

---

## Files in This Folder

| File | Purpose |
| :--- | :--- |
| [`snippet.php`](snippet.php) | Self-contained PHP snippet for **WPCode** / **Code Snippets** that adds the admin page and the AJAX handler. |
| [`wp-cli.sh`](wp-cli.sh) | Companion **WP-CLI** script. It calls the snippet's own PHP functions, so the rules are identical; `--dry-run` by default, `--delete` makes a private database backup outside the web root first. |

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

The script reuses the snippet's functions, so the snippet must be active in WP-CLI context too (WPCode / Code Snippets set to *Run Everywhere*, or a `mu-plugin`).

```bash
# 1. Safe dry-run preview (default, makes zero changes)
bash wp-cli.sh /path/to/wordpress

# 2. Private DB backup (outside the web root) + delete + recount + cache flush
BACKUP_DIR="$HOME/wp-backups" bash wp-cli.sh /path/to/wordpress --delete
```

- `BACKUP_DIR` defaults to `$HOME/wp-backups`. The script refuses to write the dump inside the WordPress directory, where it could be downloaded, and saves it with `0600` permissions.
- Exit codes: `0` success, `1` deletion stopped on an error, `2` setup problem (snippet not active, unsafe backup location, failed backup, bad arguments).

---

## Protecting Categories

Keep a category even when it is empty (seasonal landing pages, categories used in ads or page-builder blocks, categories a supplier import refills):

```bash
# Per category, with WP-CLI:
wp term meta update 123 _wc_cleanup_protected yes
```

```php
// Or in code:
add_filter( 'wcec_protected_term_ids', fn ( array $ids ): array => array_merge( $ids, [ 123, 456 ] ) );
```

Categories used in navigation menus are protected automatically. If a product import or sync can run, pause it during the cleanup.

---

## Post-Cleanup SEO Checklist

1. **Check navigation menus and homepage widgets** (**Appearance → Menus** and page-builder blocks) so no menu item links to a deleted category (e.g. old seasonal promo categories).
2. **Purge page cache and CDN cache** (e.g. WP Rocket + Cloudflare) so your XML sitemap (`product_cat-sitemap.xml`) reflects the cleaned taxonomy.
3. **Check Google Search Console after 7 days** under *Indexing → Pages → Not found (404)*; if a deleted category had external backlinks, add a `301` redirect to its parent category.
