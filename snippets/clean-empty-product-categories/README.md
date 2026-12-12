# Clean Empty WooCommerce Product Categories (DB-Verified)

An admin page (**WooCommerce → Üres kategóriák**) that safely finds and deletes **truly empty** WooCommerce `product_cat` terms, with a read-only **Dry run** (approval) first. It never deletes categories that hold products in any status, categories that something on the site links to, or categories you protected by hand.

> The admin UI labels are in Hungarian: *Dry run*, *Számlálók újraszámolása* (recount term counts), *Üres kategóriák törlése* (delete empty categories).

---

## Why Naive `get_terms()` Scripts Are Dangerous in WooCommerce

Most quick snippets delete categories where `(int) $term->count === 0`. **On WooCommerce stores this can cause data loss:**

1. **WooCommerce overrides `$term->count` via `wc_change_term_counts()`.** With *Hide out of stock items* enabled, or when counts drift, `$term->count` can be `0` for categories that still have live products.
2. **`wp_term_taxonomy.count` ignores `draft`, `private`, and `pending` products.** Deleting by it strips categories from unpublished products.
3. **Parent categories with zero direct products** often hold active subcategories.
4. **An empty category can still matter**: it may be in the menu, linked from a landing page, used by a shortcode or block, or be a seasonal SEO page.

## When Is a Category Deletable?

**Only if ALL of these hold:**

1. **No product in any status** except `auto-draft` (published, draft, private, pending, scheduled, **and trashed** products all protect it), read directly from `wp_term_relationships` + `wp_posts`, and WooCommerce's `product_count_product_cat` meta is `0`.
2. **Nothing links to it.** The snippet scans:
   - navigation menus (category items and custom links);
   - the content of all post types (pages, posts, products, reusable and navigation blocks, templates, Flatsome blocks);
   - Elementor data, widgets, theme mods (e.g. Flatsome header/footer HTML), and term descriptions;
   - category URLs, `?product_cat=` links, WooCommerce / Flatsome category shortcodes (`[product_category]`, `[products category]`, `[ux_product_categories ids]` …), and block attributes such as `"categories":[12]`.
3. **Not protected by hand**: the *Védelem az automatikus kategóriatörléstől* checkbox on the category edit screen (term meta `_wc_cleanup_protected` = `yes`), or the `wcec_protected_term_ids` filter.
4. **Not the WooCommerce default category** (e.g. *Uncategorized*).
5. **No protected descendant.**

The Dry run shows why each protected category is kept:

| Row in the table | Meaning |
| :--- | :--- |
| *Törölhető (teljesen üres)* | Deletable: passes every check above |
| *Védett: közzétett termék van benne* | Has published products |
| *Védett: csak vázlat / privát termék van benne* | Only draft, private, pending, or scheduled products |
| *Védett: csak lomtárban lévő termék van benne* | Only trashed products; deletable after the product Trash is emptied |
| *Védett: hivatkozás mutat rá* | Linked from a menu, content, block, widget, or Elementor |
| *Védett: kézzel védett* | Checkbox / term meta / filter |
| *Védett: védett alkategóriája van* | Has a protected subcategory |
| *Védett: elavult WooCommerce-számláló* | No products in the database, but WooCommerce's meta still says otherwise; click *Számlálók újraszámolása*, then run a new Dry run |
| *Alapértelmezett kategória* | Never deleted |

---

## Safety Design

- **Approval snapshot.** The Dry run stores the exact list of deletable categories (deepest first) for the current user, valid for 24 hours. Deletion only ever touches categories from that list; a category that becomes empty later is not included until a new Dry run.
- **Re-checked right before deletion.** Each category's products, WooCommerce meta, children, references, manual protection, and default status are read again immediately before `wp_delete_term()`.
- **Fail closed.** Every safety-relevant read (category scan, product usage, references, protection meta, counts, children) is a direct database query whose error stops the run. Nothing is deleted unless emptiness is proven. If a run stops mid-batch, the message states how many categories were already deleted in that step.
- **Deepest first, never re-parents.** Subcategories go before parents, and a category that still has any child is skipped.
- **Shared owner-token lock and server-side progress.** One atomic maintenance lock (also used by the product cleanup) prevents overlapping batches; only its owner can release it. Batches are capped at 25 categories and ~20 seconds (filter: `wcec_batch_seconds`). The position is stored on the server.
- **Sensible retries.** 5xx / 408 / 429 (with `Retry-After`) and network drops are retried up to 3 times with growing, jittered waits; an expired session or missing permission stops immediately.
- **WordPress-native deletion.** `wp_delete_term()` (never raw SQL), then a locked `wc_recount_all_terms()`.
- **Authenticated AJAX POST only.** Nonce plus the `manage_product_terms` and `delete_product_terms` capabilities.

---

## Files in This Folder

| File | Purpose |
| :--- | :--- |
| [`snippet.php`](snippet.php) | Self-contained PHP snippet for **WPCode** / **Code Snippets**: admin page, AJAX handler, and the protection checkbox on the category screens. |

---

## Quick Start

1. **Back up your database**, and pause any product import that could assign categories.
2. If you are also removing products, **empty the product Trash first** (categories that only hold trashed products stay protected until then).
3. Add a new PHP snippet in **WPCode** or **Code Snippets**, paste [`snippet.php`](snippet.php), run it in the **admin area**, and **Activate**.
4. Protect any empty category you want to keep: **Products → Categories → edit → Védelem az automatikus kategóriatörléstől**.
5. Open **WooCommerce → Üres kategóriák** and click **Dry run**. Review the table and the approved list.
6. If *elavult WooCommerce-számláló* is not zero, click **Számlálók újraszámolása**, then run a new **Dry run**.
7. Click **Üres kategóriák törlése** and confirm.
8. **Deactivate the snippet** when you are done. The stored protections stay; only the checkbox disappears.

### Protecting categories in code

```php
add_filter( 'wcec_protected_term_ids', fn ( array $ids ): array => array_merge( $ids, [ 123, 456 ] ) );
```

---

## Post-Cleanup SEO Checklist

1. **Purge page cache and CDN cache** (e.g. WP Rocket + Cloudflare) so the XML sitemap (`product_cat-sitemap.xml`) reflects the cleaned taxonomy.
2. **Old product URLs keep working** if [`redirect-deleted-products-to-category`](../redirect-deleted-products-to-category/) is active: it remembers each product's category chain and walks up to the closest surviving category.
3. **Check Google Search Console after 7 days** under *Indexing → Pages → Not found (404)*; add a `301` for any deleted category that still has external backlinks.
