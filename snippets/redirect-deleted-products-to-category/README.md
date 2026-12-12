# Redirect Deleted WooCommerce Products to Their Category (URL Registry)

When a product is deleted, trashed, or unpublished, its URL starts returning **404**, and search results, ads, feeds, social posts, and backlinks pointing to it break. This snippet keeps a **registry of product URLs that really existed** and answers exactly those, instead of guessing from URL patterns:

```text
/shop/butor/fotelek/kira/kira-fotel-zold/   (recorded when the product was trashed)
  product in the Trash or unpublished       ->  302  /product-category/butor/fotelek/kira/
  product permanently deleted               ->  301  /product-category/butor/fotelek/kira/
  "kira" deleted or without products         ->  301  /product-category/butor/fotelek/
  no category of the chain left with products ->  410  Gone
any URL that was never a product            ->  404  (unchanged)
```

It pairs with [`clean-draft-and-out-of-stock-products`](../clean-draft-and-out-of-stock-products/) and [`clean-empty-product-categories`](../clean-empty-product-categories/). Because the registry remembers each product's **whole category chain**, old URLs keep working even after empty subcategories were deleted.

---

## How It Works

1. **Recording.**
   - When a **published** product is trashed, unpublished (draft / pending / private / scheduled), or permanently deleted, its URL path and category chain (e.g. Bútorok › Fotelek › Kira, as term IDs) are stored in the table `{prefix}wc_deleted_product_urls`. The path is built exactly like WooCommerce's own permalink filter (`wc_product_post_type_link`).
   - Draft products that were never public are not recorded.
2. **Back-fill.** Products that were already in the Trash when the snippet was activated are recorded automatically on the next admin page loads (500 at a time), from WordPress' saved original slug (`_wp_desired_post_slug`).
3. **Lifecycle.**
   - Republishing a product (or restoring and publishing it) removes its entry, so the real page answers again.
   - Permanent deletion switches the entry to *deleted*.
4. **Answering.**
   - On a front-end `GET` / `HEAD` request that WordPress resolved as **404** (after its own canonical redirect), the path is looked up by exact match (decoded, case-insensitive, slash-insensitive).
   - For a recorded URL, the target is the **deepest category of the recorded chain that still exists and still shows catalog-visible products**. *Hide out of stock items* is respected.
   - The status depends on the product's state:
     - in the Trash or unpublished (it can still come back): **302**, `Cache-Control: no-store`;
     - permanently deleted: **301**, `Cache-Control: private, max-age=3600`, so shared caches (CDN) do not store it;
     - permanently deleted, with no category left that shows products: **410 Gone** (the theme's 404 page is shown with status 410).
5. **Everything else stays 404.** Typos, never-existing products, pagination, and bot probes are not redirected.
6. **Marketing parameters only.** `utm_*`, `gclid`, `gbraid`, `wbraid`, `gad_source`, `gad_campaignid`, `fbclid`, `msclkid`, `ttclid`, and `_gl` are carried over, so ad tracking survives and actions like `add-to-cart` are never replayed.
7. **Overview.** **WooCommerce → Törölt termék-URL-ek** lists the counts per state and the latest 200 entries with their current answer (target, `404`, or `410`).

---

## Tested Scenarios

Covered by the [end-to-end suite](../../tests/e2e/) (WordPress + WooCommerce + MariaDB in Docker), among others:

| Situation | Result |
| :--- | :--- |
| Product trashed, its category still has products | `302` → its category |
| Product trashed, its category became empty | `302` → parent category |
| Only hidden out-of-stock products left in the category | `302` → parent category |
| Product trashed before the snippet was activated (back-fill) | `302` → its category |
| Special-character category slug (`jazz-¢`) | `302` → that category |
| Product unpublished, then republished | `302`, then `200` and the entry is gone |
| Product trashed, then restored and published | `302`, then `200` |
| Product permanently deleted | `301` → category, cache `private, max-age=3600` |
| Its category deleted afterwards by the category cleanup | `301` → closest surviving parent |
| Deleted product, whole category chain gone | `410` |
| Never-existing product URL under a valid category | `404` (opt-in heuristic: `301`) |
| `?utm_source=…&gclid=…&add-to-cart=…&foo=…` | Only `utm_source` and `gclid` kept |
| `POST`, live product, WordPress canonical redirect, other 404s | Untouched |

---

## Files in This Folder

| File | Purpose |
| :--- | :--- |
| [`snippet.php`](snippet.php) | Self-contained PHP snippet for **WPCode** / **Code Snippets** (or a `mu-plugin`): registry table, recording hooks, back-fill, redirect handler, overview page. |

---

## Quick Start

1. In **WPCode** or **Code Snippets**, add a new PHP snippet, paste [`snippet.php`](snippet.php), set it to **Run Everywhere**, and **Activate**, **before** removing products.
2. Open any admin page once; the table is created, and products already in the Trash are back-filled.
3. Check **WooCommerce → Törölt termék-URL-ek**.
4. **Keep the snippet active permanently.** It only does work on 404 requests and on product status changes.

```bash
curl -sI https://yourstore.com/shop/some-category/a-trashed-product/ | grep -iE '^(HTTP|location|x-redirect-by)'
```

---

## Customizing

```php
// Change the target, or return '' to keep the 404 / 410 for a URL.
add_filter( 'wc_deleted_product_redirect_target', function ( string $url, object $row ): string {
	return $url;
}, 10, 2 );

// Opt-in: also redirect UNRECORDED product URLs whose whole category path exists
// (e.g. products deleted before the registry existed). Off by default.
add_filter( 'wc_deleted_product_redirect_heuristic', '__return_true' );
```

---

## Notes

- **Products deleted before the snippet was active** are unknown to the registry. They keep their `404` unless you enable the opt-in heuristic, or add explicit redirects (e.g. Cloudflare Redirect Rules).
- **Category-based permalinks give the best result.** With a `/product/%postname%/` base there is no category chain to redirect to: recorded URLs keep their `404` while the product is trashed or unpublished, and answer `410` after permanent deletion.
- **Renamed categories** are handled by WordPress / explicit redirects; the registry stores term IDs, so a renamed (but not deleted) category is still found.
- **When a redirect is right.** Google recommends redirecting only to a relevant replacement; the product's own category is relevant in most shops. If a product has a direct successor, redirect to that product explicitly.
