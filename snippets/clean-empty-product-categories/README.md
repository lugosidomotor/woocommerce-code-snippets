# Clean Empty WooCommerce Product Categories (DB-Verified)

Safely identifies and deletes **truly empty** WooCommerce `product_cat` terms without accidentally wiping categories that hold out-of-stock, draft, private, catalog-hidden, or subcategory products.

---

## Why Naive `get_terms()` Scripts Are Dangerous in WooCommerce

Most quick WordPress snippets delete categories where `(int) $term->count === 0`. **On WooCommerce stores, this can cause catastrophic data loss:**

1. **WooCommerce overrides `$term->count` via `wc_change_term_counts()`** — when *"Hide out of stock items from the catalog"* is enabled or when term meta counts drift out of sync, `$term->count` can return **`0` for active bestseller categories** that still have live products assigned.
2. **`wp_term_taxonomy.count` ignores `draft`, `private`, and `pending` products** — deleting a category with `count === 0` silently strips taxonomy assignments from unpublished/seasonal products.
3. **Parent categories with zero direct products** often hold active subcategories underneath them; deleting the parent breaks category hierarchy and breadcrumbs.

### How This Snippet Prevents All Three Traps

A category is marked deletable **only if ALL four conditions hold**:
1. **`0` non-trashed products** directly linked in `wp_term_relationships` + `wp_posts` (`post_type = 'product'` AND `post_status NOT IN ('trash', 'auto-draft')` — meaning `publish`, `draft`, `private`, `pending`, and `future` products are all protected).
2. **`0` in WooCommerce `product_count_product_cat` term meta**.
3. **`0` active descendants** recursively across all child/grandchild subcategories.
4. **Not the WooCommerce `default_product_cat`** (e.g., *Uncategorized*).

Additionally:
- `GET` requests are **always read-only Dry-Run** and emit `nocache_headers()` + `Cache-Control: no-store` so CDNs (Cloudflare) or page caches (WP Rocket) never serve stale results.
- Actual deletion requires an authenticated **`POST`** request with **`current_user_can( 'manage_woocommerce' )`** and a verified **`wp_verify_nonce()`** CSRF token.
- Deletion uses WordPress's native **`wp_delete_term()`** (never raw `DELETE FROM wp_terms` SQL), ensuring `wp_term_taxonomy`, `wp_termmeta`, and object caches stay clean, followed by `wc_recount_all_terms()`.

---

## Files in This Folder

| File | Purpose |
| :--- | :--- |
| [`snippet.php`](snippet.php) | Self-contained PHP snippet for **WPCode** / **Code Snippets** with an interactive HTML Dry-Run table and CSRF-protected Delete button. |
| [`wp-cli.sh`](wp-cli.sh) | Companion **WP-CLI** shell script (`--dry-run` default; `--delete` automatically creates a `wp db export` backup first). |

---

## Quick Start

### Method 1: WPCode / Code Snippets Plugin (No SSH Required)
1. **Back up your database** (e.g., Hostinger hPanel / UpdraftPlus / hosting snapshot).
2. In WordPress Admin, add a new PHP snippet via **WPCode** or **Code Snippets**, paste [`snippet.php`](snippet.php), set location to **Run Everywhere**, and **Activate**.
3. Open the read-only Dry-Run preview in your browser (while logged in as Admin / Shop Manager):
   ```text
   https://yourstore.com/wp-admin/?wc_clean_empty_cats=1
   ```
4. Inspect the stats and the table of deletable categories:
   - **100% Empty (Deletable)** — genuinely zero products in the database.
   - **Protected: Active Subcategories** — automatically skipped parent terms.
   - **Protected: Draft / Private Products Only** — automatically skipped so unpublished products keep their categories.
5. Click **Delete N Empty Categories** and confirm the prompt.
6. **Deactivate and delete the snippet immediately** once cleanup finishes.

### Method 2: WP-CLI (SSH)
```bash
# 1. Safe dry-run preview (default — makes zero changes)
bash wp-cli.sh /path/to/wordpress

# 2. Automatic DB backup + live delete + cache flush
bash wp-cli.sh /path/to/wordpress --delete
```

---

## Post-Cleanup SEO Checklist

1. **Check navigation menus & homepage widgets** (**Appearance → Menus** and page builder blocks) to ensure no menu item links to a deleted empty category (e.g. old seasonal promo categories).
2. **Purge page cache & CDN cache** (e.g. WP Rocket + Cloudflare) so your XML sitemap (`product_cat-sitemap.xml`) reflects the cleaned taxonomy.
3. **Check Google Search Console after 7 days** under *Indexing → Pages → Not found (404)*; if any deleted category had external backlinks, add a `301` redirect to its parent category.
