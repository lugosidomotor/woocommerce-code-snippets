# Redirect Deleted WooCommerce Products to Their Category (301)

When a product is deleted, trashed, or unpublished, its URL starts returning **404**, and search results, ads, feeds, social posts, and backlinks pointing to it break. If your product permalinks contain the category path (e.g. `/shop/%product_cat%/`), the URL itself tells you where the product lived. This snippet uses that to **301-redirect the visitor to that product's category**, or to the closest parent category that still shows products.

```text
/shop/butor/fotelek/kira/kira-fotel-zold/      ->  /product-category/butor/fotelek/kira/
  ...if "kira" has no visible products         ->  /product-category/butor/fotelek/
  ...if no category on the path has products   ->  404 (unchanged)
```

It is **conservative by design**. It never guesses for URLs it cannot tie to a real category, because search engines treat redirects to unrelated pages (such as the Shop or home page) as soft 404s. A deleted product without a related category keeps an honest `404`.

It pairs well with [`clean-draft-and-out-of-stock-products`](../clean-draft-and-out-of-stock-products/).

---

## How It Works

1. Runs on `template_redirect` at priority `20`, **only** for front-end `GET` / `HEAD` requests that WordPress has already resolved as **404**. Live products, categories, pages, and the cart/checkout are never touched.
2. Runs **after** WordPress' own `redirect_canonical()` (priority `10`), so WordPress still handles live products reached through a wrong category path (it 301s them to their canonical URL itself).
3. Reads the product base from WooCommerce (`wc_get_permalink_structure()`); if it does not contain `%product_cat%`, the snippet does nothing.
4. **The whole category path must exist.** Walking the URL segments after the product base, each segment must be an existing child of the previous one (percent-encoded slugs such as `jazz-%C2%A2` work). Only the **last** segment, the product slug, may be unknown. Typos in the category path, junk segments, pagination (`/shop/page/99/`), and bot probes keep their 404.
5. From the product's category upwards, picks the first category that still has at least one **published, catalog-visible** product, including subcategories. Products hidden from the catalog are ignored, and out-of-stock products too when *Hide out of stock items* is enabled. If none qualifies, the 404 stays.
6. Carries over **marketing parameters only** (`utm_*`, `gclid`, `gbraid`, `wbraid`, `gad_source`, `gad_campaignid`, `fbclid`, `msclkid`, `ttclid`, `_gl`), so ad tracking survives and actions like `add-to-cart` are never replayed.
7. Sends `301` with `X-Redirect-By: WC Deleted Product Redirect`, checks that `wp_safe_redirect()` actually redirected, and adds `Cache-Control: private, max-age=3600`: shared caches (CDN) do not store it, and browsers re-check after an hour, so a restored product becomes reachable again quickly.

---

## Tested Scenarios

Verified on WordPress + WooCommerce 11.3 (PHP 8.3) with the product base `/shop/%product_cat%/`:

| Request | Result |
| :--- | :--- |
| Deleted product, its category still has products | `301` → its category |
| Deleted product, its category became empty | `301` → parent category |
| Deleted product, category holds only out-of-stock products (*Hide out of stock* on) | `301` → parent category |
| Trashed product in a category with a special-character slug (`jazz-¢`) | `301` → that category |
| Draft product (anonymous visitor) | `301` → its category |
| Exact category path under the product base (`/shop/butor/fotelek/`) | `301` → that category |
| `?utm_source=…&gclid=…&add-to-cart=…&foo=…` | `301` keeps only `utm_source` and `gclid` |
| `HEAD` | `301` |
| Non-existent subcategory in the path | `404` (unchanged) |
| No category from the URL exists | `404` (unchanged) |
| Extra segment after the slug (e.g. `/1600`) | `404` (unchanged) |
| `/shop/page/99/` (paginated past the end) | `404` (unchanged) |
| Bot probe such as `/shop/wp-admin/test/` | `404` (unchanged) |
| `POST` | `404` (untouched) |
| Live product | `200` (untouched) |
| Live product via a wrong category path | WordPress' own `301` to the canonical URL |
| Any other 404 outside the product base | `404` (untouched) |

---

## Files in This Folder

| File | Purpose |
| :--- | :--- |
| [`snippet.php`](snippet.php) | Self-contained PHP snippet for **WPCode** / **Code Snippets** (or a `mu-plugin`). |

---

## Quick Start

1. In **WPCode** or **Code Snippets**, add a new PHP snippet, paste [`snippet.php`](snippet.php), set it to run on the **front end** (or everywhere), and **Activate**.
2. Open the URL of a product you have deleted. You should land on its category with a `301`.
3. **Keep the snippet active permanently.** It only runs when a request is already a 404.

Check it from the command line:

```bash
curl -sI https://yourstore.com/shop/some-category/a-deleted-product/ | grep -iE '^(HTTP|location|x-redirect-by)'
```

---

## Customizing

Change the target, or keep the 404 for specific URLs, with the `wc_deleted_product_redirect_target` filter:

```php
add_filter( 'wc_deleted_product_redirect_target', function ( string $url, array $segments, array $chain ): string {
	// Keep the 404 for anything under /shop/archive/.
	if ( isset( $segments[0] ) && 'archive' === $segments[0] ) {
		return '';
	}
	return $url;
}, 10, 3 );
```

---

## Notes

- **When a 404 is the right answer.** Google recommends a redirect only when there is a relevant replacement; otherwise a `404` or `410` is correct. A product's own category is a relevant replacement in most shops; if a product has a direct successor, redirect to that product explicitly instead.
- **Requires category-based product URLs.** With the default `/product/%postname%/` base there is no category in the URL, and the snippet stays inactive.
- **Known renames are better as explicit redirects.** For a renamed category (old slug → new slug), add a dedicated `301` (e.g. a Cloudflare Redirect Rule). This snippet deliberately ignores URLs whose category path no longer exists.
- **Restoring a product** with the same slug makes it reachable again immediately for new visitors; browsers that already followed the redirect may keep it for up to an hour.
