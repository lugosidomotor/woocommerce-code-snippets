# Redirect Deleted WooCommerce Products to Their Category (Registry + Historical URLs)

Visitors keep arriving at product URLs that no longer exist: from Google, Facebook and Instagram posts, backlinks, old product feeds, ads, and bookmarks. Instead of a dead end, this snippet sends them to the **most relevant category that still has products they can buy**. This works also for products that were **deleted long before the snippet was installed**.

```text
/shop/butor/fotelek/kira/kira-zold-fotel/
  "kira" exists and has purchasable products   ->  /product-category/butor/fotelek/kira/
  "kira" deleted or empty                       ->  /product-category/butor/fotelek/
  nothing specific enough left                  ->  404 (or 410 for a confirmed deletion)
```

It pairs with [`clean-draft-and-out-of-stock-products`](../clean-draft-and-out-of-stock-products/) and [`clean-empty-product-categories`](../clean-empty-product-categories/).

---

## Resolution Order

For a front-end `GET` / `HEAD` request that WordPress has already resolved as **404** (after its own canonical redirect):

| # | Source | Answer |
| :--- | :--- | :--- |
| 1 | **Administrator redirect** (manual entry: URL, category, or 410) | Its status (default `301`) |
| 2 | **Registry**: URLs recorded when a published product was trashed, unpublished, or deleted; back-filled trashed products; imported historical URLs | `302` while the product can come back (trashed / unpublished), `301` after deletion or for imported URLs, `410` when no related category with products is left |
| 3 | **Historical heuristic** (on by default), for unrecorded URLs under the product permalink base | Configurable, **`302` by default** |
| 4 | Nothing meaningful | The original `404` stays |

A disabled entry always answers `404`; it never falls back to the heuristic. If the registry cannot be read (database error, failed installation), the snippet does nothing, so a guess can never override an administrator decision. The storefront keeps working either way.

### Historical heuristic

1. The URL must be under the WooCommerce product base with a category placeholder (e.g. `/shop/%product_cat%/`). Other permalink structures get no heuristic: nothing is invented without a category in the URL.
2. The last segment must look like a product slug: it contains a letter, and is not a file, pagination, or feed segment.
3. The **longest existing category prefix** is resolved from the root, **validating each parent-child link**. A category with a matching slug in another branch is never chosen.
4. Missing levels below that prefix are allowed: deleted, renamed, or never-existing subcategories. The default is up to **3 unknown segments**, counting the product slug.
5. Starting from the deepest matched category and moving up, the first category that has a **published, catalog-visible product in stock or on backorder** is chosen; products in subcategories count. Out-of-stock-only or hidden-only categories are skipped.
6. The destination must be at least at the **minimum depth** (default `2`, e.g. Bútorok › Fotelek). A top-level category like "all furniture" is treated as too generic, like the Shop page. The home page and the Shop page are never used.

> **Honest limitation:** the heuristic cannot tell a deleted product from a mistyped or made-up slug under a real category; both are sent to that category. This is a deliberate trade-off in favour of recovering real visitors, and it is why heuristic redirects default to `302`.

---

## Installation

1. In **WPCode** or **Code Snippets**, add a PHP snippet, paste [`snippet.php`](snippet.php), set it to **Run Everywhere**, and **Activate**.
2. Open any admin page once. The registry table is created and verified, and products already in the Trash are back-filled in the background (time-boxed, resumable).
3. Check **WooCommerce → Törölt termék-URL-ek → Áttekintés**. The registry status should read *Rendben*, and the back-fill *Kész*.
4. Keep the snippet active permanently. On ordinary page views it does no work; it only runs on 404 requests and on product or category changes.

No manual database steps, Composer, or server configuration are needed.

## Configuration (WooCommerce → Törölt termék-URL-ek → Beállítások)

| Setting | Default | Meaning |
| :--- | :--- | :--- |
| Historical URL heuristic | on | Also the `wc_deleted_product_redirect_heuristic` filter |
| Heuristic status | `302` | `301` makes search engines replace the old URL permanently (see SEO notes) |
| Minimum destination depth | `2` | `1` would also allow top-level categories |
| Maximum unknown segments | `3` | Includes the product slug |
| Destination notice | on | Dismissible notice on the category page, only after a redirect |
| Statistics | on, 30 days | Sampled counters (1 in 10, `wcdpr_stats_sample_rate`) |
| Forwarded parameters | `gclid, gbraid, wbraid, dclid, gclsrc, fbclid, msclkid, ttclid, _gl, utm_*` | Allowlist; `utm_*` is a prefix wildcard |

### Administration

- **Áttekintés** (overview):
  - registry health, back-fill progress with a retry button, and whether a persistent object cache is in use;
  - entry counts by method and state;
  - estimated redirect counts per source;
  - the latest unresolved product-like URLs, each with a one-click *create redirect* link.
- **Átirányítások** (redirects):
  - search and filter by method or disabled state;
  - edit any entry: target URL or category (`term:ID`, survives renames), status `301` / `302` / `410` / automatic;
  - enable / disable or delete entries;
  - add a manual redirect;
  - CSV export.
- **Import**: recover historical URLs from a Search Console export, an old Google / Meta / Árukereső feed, a CSV, or a plain list (paste or upload: TXT, CSV, TSV, XML, max. 5 MB).
  - A **Dry run** classifies every URL: new, live product, already known, administrator entry, external domain, invalid, or not a product URL. It shows where each would lead, and changes nothing.
  - The import then runs in resumable, idempotent batches.
  - Administrator entries are never overwritten. URLs are only extracted as text: no remote fetches, and no XML parser, so no XXE.

---

## SEO

- **Only relevant destinations.** The product's own category, or its closest parent with purchasable products. Never the home page or the Shop page, which search engines treat as soft 404s. When nothing specific enough is left, the honest `404` or `410` stays.
- **`302` vs `301`.**
  - A `302` tells search engines the move is temporary: the old URL stays indexed longer, and nothing is "locked in".
  - A `301` transfers the old URL's signals to the category and makes engines drop the old URL. Browsers cache it, so later changes reach returning visitors only after the cache expires.
  - This is why the snippet uses `302` for restorable products and for heuristic guesses, `301` for confirmed deletions and administrator choices, and `410` when a deleted product has no related category.
- **Untouched**:
  - existing products and pages, WordPress canonical redirects, canonical tags;
  - sitemaps and `robots.txt` (files are out of scope), structured data, SEO plugins.
- **No cloaking.** Every client (browsers, Googlebot, AdsBot, Meta crawlers) receives exactly the same response; there is no user-agent logic.

## Google, Meta and Feed Compatibility

- **Feeds and catalogs are not modified.** Product URLs, IDs, SKUs, prices, availability, and Merchant Center / Meta catalog identifiers stay as they are. Deleted and trashed products must leave active feeds and external catalogs through your existing feed synchronisation (e.g. the XML feed plugin regenerating). The redirect does not hide obsolete listings from ad crawlers.
- **A category page is not a product landing page.** A redirect does not satisfy Google Shopping or Meta catalog landing-page requirements for a product that is still advertised. Remove such products from campaigns and feeds.
- **Attribution is preserved.** Allow-listed click identifiers and `utm_*` parameters are carried over: validated (no control characters, max. 512 characters, at most 20 parameters) and URL-encoded without altering legitimate values. Cart, nonce, session, token, payment, admin, and redirect parameters are never forwarded.
- **No synthetic events.** The snippet creates no page views, `ViewContent`, `AddToCart`, or conversions, and never associates a deleted product ID with the category. The destination page fires its normal tags through your existing integrations and consent management.

## Caching (WP Rocket, Cloudflare, Redis)

- **Never publicly cached.** Redirects are sent with `Cache-Control: private`; with marketing parameters, or for `302`, also `no-store`. A visitor's click identifiers can never be served to someone else. `301`s without parameters may be kept by the visitor's own browser for one hour.
- **Destination cache.** Lookups are cached in the WordPress object cache (persistent with Redis / Memcached), keyed by the category path, never by the random product slug. A version counter invalidates the cache whenever:
  - a product is published, unpublished, or trashed, restored, or deleted;
  - stock status changes;
  - product category assignments change;
  - a category is created, edited, or deleted;
  - the permalinks or the settings change.
- **No global purges.** Nothing is purged in WP Rocket or Cloudflare.
- **The notice is cache-safe.** The redirect appends `#wcdpr-gone` (registry / import) or `#wcdpr-moved` (heuristic) to the destination. The fragment never reaches the server, so the cached category page is identical for everyone; a tiny inline script shows the notice only when the fragment is present. There are no cookies, sessions, or cache variations. Heuristic redirects do not claim the product was deleted.
- **Limitation.** Browsers that already followed a `301` may keep it for up to an hour after you change that entry. Page caches never store these redirects as long as they respect `Cache-Control: private`, which WP Rocket and Cloudflare do by default.

## Performance and Security

- **Scope.** Only front-end 404s for `GET` / `HEAD`. Everything else is excluded:
  - admin, AJAX, REST, cron, and XML-RPC requests, plus `wc-ajax` and `wc-api` endpoints;
  - search, feeds, embeds, pagination, and files / assets (any dot in a segment);
  - cart, checkout, and account pages with their endpoints;
  - over-long URLs (>1024 characters), more than 12 segments, and control characters.
- **Bounded cost.**
  - Lookups are a single primary-key query on the registry, plus at most a handful of term lookups and one product query per candidate category.
  - Random bot URLs share cache entries and never create registry rows.
  - Statistics are sampled. The unresolved-URL list is capped at 200 entries, and daily counters at the retention period.
  - Nothing stores IP addresses, user agents, click identifiers, or query strings.
- **Safe destinations.**
  - Only internal URLs (`wp_validate_redirect` / `wp_safe_redirect`).
  - Targets are checked against loops (back to the same path) and chains (a target that is itself a redirect source).
  - Header injection is prevented; parameter keys and values are validated.
- **Administration.** Every action requires `manage_woocommerce` and a nonce; the CSV export escapes formula injection.

## Database: Migration and Rollback

- **Table.** `{prefix}wc_deleted_product_urls`, keyed by an MD5 of the normalized path, with indexes on product ID and method/state.
- **Installation and migration.** Both run automatically through `dbDelta`. The schema version (`wcdpr_db_version` = `2`) is stored **only after every column has been verified**. A failure is shown on the overview page and retried (hourly on the front end, on every admin page load).
  - Version 1 tables (from the previous release) are upgraded in place, and their rows are kept.
- **Writes.** Lifecycle writes are idempotent upserts and never overwrite administrator entries. URL and categories are captured **before** a product is trashed or deleted, and stored **after** WordPress reports success, so a failed delete leaves the entry unchanged. Restoring or republishing a product removes its automatic entries.
- **Rollback.**
  - Deactivate the snippet; redirects stop immediately, and the data stays.
  - To remove everything:

    ```sql
    DROP TABLE wp_wc_deleted_product_urls;
    DELETE FROM wp_options WHERE option_name LIKE 'wcdpr\_%';
    ```

    The table prefix may differ from `wp_`.

---

## Tested Behaviour

The [end-to-end suite](../../tests/e2e/) (WordPress + WooCommerce + MariaDB in Docker; 145 checks across both suites, run in CI on every push) covers, among others:

| Area | Covered |
| :--- | :--- |
| Historical URLs | Never-recorded URLs; deleted category → parent; 2–3 missing levels; too many missing levels (`404`); out-of-stock-only category; products only in subcategories / on backorder; same slug in another branch; top level below minimum depth; unknown category; numeric slugs, files, control characters, over-long URLs; switching the heuristic off (setting and filter); `301` setting |
| Registry | Trash → `302`, delete → `301`, deleted destination category → parent, nothing left → `410`; back-fill of products trashed before activation; failed deletion keeps the state; restore / republish removes the entry; unsupported permalink structure |
| Administrator | Override of a registry entry; category target; `410`; disable → `404` without fallback; external, protocol-relative, and chained targets rejected; CSV export |
| Marketing | Google, Meta, Microsoft, TikTok click IDs and all `utm_*` kept; unsafe parameters dropped; UTF-8 and special characters encoded; CRLF injection and over-long values dropped; no leakage between visitors; identical answers for browsers, Googlebot, AdsBot, and Meta crawlers; notice script has no tracking calls |
| Security / caching | `GET` / `HEAD` only; REST, `wc-ajax`, pagination, files excluded; live products and pages untouched; `private` / `no-store` headers; cache invalidation when stock changes; 300 random URLs with bounded time and storage; unauthorized settings and import requests rejected |
| Failures | Registry query failure (no guessing); failed schema installation (storefront unaffected, recovers); import database failure; interrupted import and back-fill resume; concurrent back-fill requests never overlap |
| Import | Plain text, CSV, XML (paste and file upload, entities not expanded); duplicates; live products; external and invalid URLs; dry run without changes; idempotent re-import; administrator entries preserved |

## Production Deployment Checklist

1. Back up the database.
2. Replace the snippet in Code Snippets (Run Everywhere) and open an admin page.
3. **Áttekintés**: registry *Rendben*, back-fill *Kész*. If it shows an error, use *Újrapróbálás* and check database permissions.
4. Test a few real old URLs (e.g. from Search Console → Pages → Not found):

   ```bash
   curl -sI "https://yourstore.com/shop/category/old-product/?gclid=TEST" | grep -iE '^(HTTP|location|cache-control|x-redirect-by)'
   ```

   Expect `302` / `301`, a category `Location` with `gclid=TEST`, and `Cache-Control: private`.
5. Open the destination in a browser: the notice appears once, and the category's normal analytics fire.
6. Optional: import the Search Console "Not found" export, plus old feeds, via **Import** (Dry run first).
7. After a week, review **Áttekintés → Nem feloldható termék-URL-ek** and add manual redirects for the valuable ones.

## Known Limitations

- **Mistyped or made-up slugs.** The heuristic cannot distinguish them from deleted products under the same category (hence the `302` default).
- **Products deleted before activation** are only recognised through the heuristic or an import. Their exact original category chain is unknown if their category was renamed: the heuristic then falls back to the deepest unchanged parent, or a `404`.
- **No prefix rules.** Whole removed category trees (e.g. a discontinued product line) have no relevant destination and answer `404` / `410`. Use a CDN rule for such prefixes if you have an alternative page.
- **Statistics are sampled estimates**, not unique visitors.
- **The notice** relies on JavaScript and the destination being a WooCommerce product category page.
