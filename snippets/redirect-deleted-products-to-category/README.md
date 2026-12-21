# Redirect Deleted WooCommerce Products to Their Category (Registry + Historical URLs)

Visitors keep arriving at product URLs that no longer exist: from Google, Facebook and Instagram posts, backlinks, old product feeds, ads, and bookmarks. Instead of a dead end, this snippet sends them to the **most relevant category that still has products they can buy**. This also works for products that were **deleted long before the snippet was installed**.

```text
/shop/butor/fotelek/kira/kira-zold-fotel/
  "kira" exists and has purchasable products   ->  /product-category/butor/fotelek/kira/
  "kira" deleted or empty                       ->  /product-category/butor/fotelek/
  nothing specific enough left                  ->  404 (or 410 for a confirmed deletion)
```

**Deleted categories** are covered too: a category URL that is now a `404` goes to its closest live parent, and only for as long as it is a `404`:

```text
/product-category/butor/fotelek/kira/
  "kira" deleted           ->  301 /product-category/butor/fotelek/
  "kira" created again     ->  200, the category page itself (no redirect)
```

It pairs with [`clean-draft-and-out-of-stock-products`](../clean-draft-and-out-of-stock-products/) and [`clean-empty-product-categories`](../clean-empty-product-categories/).

---

## Resolution Order

For a front-end `GET` / `HEAD` request that WordPress has already resolved as **404** (after its own canonical redirect):

| # | Source | Answer |
| :--- | :--- | :--- |
| 1 | **Administrator redirect** (manual entry: URL, category, or 410) | Its status (default `301`) |
| 2 | **Registry**: URLs recorded when a published product was trashed, unpublished, or deleted, plus back-filled trashed products | `302` while the product can come back (trashed / unpublished), `301` after deletion, `410` when no related category with products is left |
| 2b | **Imported URLs**, by source confidence | *Confirmed* (old product feed, catalog export): like a deleted product, `301` / `410`. *Uncertain* (Search Console, logs): like a recognised historical URL, `302` / `404`, never `410` |
| 3a | **Deleted categories** (on by default), for `404` URLs under the product category base (`/product-category/…`) | Configurable, **`301` by default** |
| 3b | **Historical heuristic** (on by default), for unrecorded URLs under the product permalink base | Configurable, **`302` by default** |
| 4 | Nothing meaningful | The original `404` stays |

Three rules apply across all sources:

- **Disabled entries** always answer `404`; they never fall back to the heuristic.
- **Unknown answers** never become a guess. When the database cannot answer (registry lookup, category map, product query), the request keeps its `404`, and nothing is cached. A transient error can never produce a `410` or a guessed `301`.
- **Redirect chains are followed at most once.** If a destination is itself an active redirect source (for example a replacement product that was deleted later), the redirect goes straight to the final URL, up to 5 hops. Loops answer `404`.

### Historical heuristic

1. The URL must be under the WooCommerce product base with a category placeholder (e.g. `/shop/%product_cat%/`). Other permalink structures get no heuristic: nothing is invented without a category in the URL.
2. The last segment must look like a product slug: it contains a letter, and is not a file, pagination, or feed segment.
3. The **longest existing category prefix** is resolved from the root, **validating each parent-child link** against a cached map of all product categories. A category with a matching slug in another branch is never chosen.
4. Missing levels below that prefix are allowed: deleted, renamed, or never-existing subcategories. The default is up to **3 unknown segments**, counting the product slug.
5. Starting from the deepest matched category and moving up, the first category with a **purchasable product** is chosen, counting products in subcategories. A product qualifies when it is:
   - published and catalog-visible;
   - in stock or on backorder;
   - priced, and accepted by WooCommerce's own `is_purchasable()`, so catalog-mode plugins are respected.

   Up to 10 candidate products per category are checked (`wcdpr_purchasable_candidates`).
6. The destination must be at least at the **minimum depth** (default `2`, e.g. Bútorok › Fotelek). A top-level category like "all furniture" is treated as too generic, like the Shop page. The home page and the Shop page are never used.

> **Limitation:** the heuristic cannot tell a deleted product from a mistyped or made-up slug under a real category; both are sent to that category. This trade-off favours recovering real visitors, and it is why heuristic redirects default to `302`.

### Deleted categories

Category URLs break when a subcategory is deleted (for example by [`clean-empty-product-categories`](../clean-empty-product-categories/)), merged, or renamed. They stay in search results, menus of other sites, and old ads.

1. Only URLs under the WooCommerce category base (`product-category` by default) that WordPress already answered with **`404`**. A category that exists, **even an empty one**, is a normal page and is never touched.
2. The longest existing category prefix is resolved from the root, parent by parent, exactly like for product URLs. A category with the same slug in another branch is never chosen.
3. Up to **3 missing levels** (the same *maximum unknown segments* setting).
4. Starting from the deepest matched category and moving up, the first one with a purchasable product is chosen, at least at the **minimum depth** of this rule (default `1`: a deleted second-level category may lead to its top-level category).
5. Pagination (`/page/2/`) and feeds of deleted categories are left alone.

**Self-healing.** Nothing is stored for these redirects. They are computed only while the URL answers `404`, so when a category with the same slug and parent is created again (by hand or by a product import), its page is served immediately, with no rule to remove. This is the difference from a CDN or `.htaccess` rule, which would keep hiding the re-created category.

**Why `301` by default.** Unlike a product URL, a category URL that answers `404` was, in practice, a real category that was deleted or renamed, and the `301` moves its search signals to the parent. Browsers may keep it for at most one hour (`Cache-Control: private, max-age=3600`), so a re-created category reaches returning visitors quickly. Choose `302` if categories come and go often.

An administrator redirect for a category URL (**Átirányítások**) still wins, for example to send a renamed category to its new URL instead of the parent.

---

## Installation

1. In **WPCode** or **Code Snippets**, add a PHP snippet, paste [`snippet.php`](snippet.php), set it to **Run Everywhere**, and **Activate**.
2. Open any admin page once. The tables are created and verified (columns and indexes), and products already in the Trash are back-filled in the background (time-boxed, resumable).
3. Check **WooCommerce → Törölt termék-URL-ek → Áttekintés**. The registry should read *Rendben (séma v3)*, the back-fill *Kész*, and write errors *Nincs*.
4. Keep the snippet active permanently. On ordinary page views it does no work; it only runs on 404 requests and on product or category changes.

No manual database steps, Composer, or server configuration are needed.

## Configuration (WooCommerce → Törölt termék-URL-ek → Beállítások)

| Setting | Default | Meaning |
| :--- | :--- | :--- |
| Historical URL heuristic | on | Also the `wc_deleted_product_redirect_heuristic` filter |
| Heuristic status | `302` | `301` makes search engines replace the old URL permanently (see SEO notes) |
| Minimum destination depth | `2` | `1` would also allow top-level categories; also used for *uncertain* imported URLs |
| Maximum unknown segments | `3` | Includes the product slug; for category URLs, the number of missing category levels |
| Deleted categories | on | Also the `wc_deleted_product_redirect_categories` filter |
| Deleted category status | `301` | `302` if deleted categories are often re-created |
| Deleted category minimum depth | `1` | `2` keeps deleted second-level categories at `404` instead of sending them to a top-level category |
| Destination notice | on | Dismissible notice on the category page, only after a redirect |
| Statistics | on, 30 days | Sampled counters (1 in 10, `wcdpr_stats_sample_rate`); 30–90 days is a sensible range |
| Forwarded parameters | `gclid, gbraid, wbraid, dclid, gclsrc, fbclid, msclkid, ttclid, _gl, utm_*` | Allowlist (`utm_*` is a prefix wildcard), always combined with a fixed denylist |

### Administration

- **Áttekintés** (overview):
  - registry health, back-fill progress with a retry button, the last failed registry writes (with a clear button), and whether a persistent object cache is in use;
  - entry counts by method and state;
  - estimated redirect counts per source (administrator, registry / import, deleted category, heuristic);
  - **most requested old product and category URLs** that were redirected: the discontinued products and categories with the most demand, each with a link to set a replacement product or another target;
  - **unresolved product- and category-like URLs** (the `404`s), each with a *create redirect* link.
- **Átirányítások** (redirects):
  - search and filter by method or disabled state;
  - edit any entry: target URL or category (`term:ID`, survives renames), status `301` / `302` / `410` / automatic;
  - enable / disable or delete entries;
  - add a manual redirect;
  - CSV export.

  Saving or enabling an entry is refused when it would create a **chain** in either direction: its target is an active source, or another active administrator entry already points at it.
- **Import**: recover historical URLs from a Search Console export, an old Google / Meta / Árukereső feed, a CSV, or a plain list (paste or upload: TXT, CSV, TSV, XML, max. 5 MB / 10 000 URLs).
  - **Choose the source.** *Uncertain* (the default: Search Console 404 list, logs, hand-made lists) or *confirmed* (old product feed, Merchant Center / Meta catalog export).
    - A later confirmed import upgrades matching uncertain entries.
  - **Every upload is its own job.** It gets a unique ID, so two uploads in two browser tabs never overwrite each other. Jobs expire after two days.
  - **Dry run first.** The **Dry run** runs in short steps, so 10 000 URLs never hit a request timeout. It classifies every URL and shows where each would lead, without changing anything:
    - new;
    - to be confirmed;
    - live product;
    - already known;
    - administrator entry;
    - external domain;
    - invalid;
    - not a product URL.
  - **Then the import.** It also runs in short, resumable steps, and re-checks each URL, so anything that changed since the Dry run is skipped. It is idempotent and stops at the first database error without skipping anything.
  - **One step at a time.** An owner-token lock keeps parallel steps of the same job from running twice. Administrator entries are never overwritten.
  - **Safe parsing.** URLs are only extracted as text: there are no remote fetches and no XML parser, so no XXE.

---

## SEO

- **Only relevant destinations.** The product's own category, or its closest parent with purchasable products. Never the home page or the Shop page, which search engines treat as soft 404s. When nothing specific enough is left, the `404` or `410` stays.
- **`302` vs `301`.**
  - A `302` tells search engines the move is temporary: the old URL stays indexed longer, and nothing is "locked in".
  - A `301` transfers the old URL's signals to the category and makes engines drop the old URL. Browsers cache it, so later changes reach returning visitors only after the cache expires.
  - This is why the snippet uses:
    - `302` for restorable products, heuristic guesses, and uncertain imports;
    - `301` for confirmed deletions and administrator choices;
    - `410` only when a deleted product provably has no related category.
- **Untouched**:
  - existing products and pages, WordPress canonical redirects, canonical tags;
  - sitemaps and `robots.txt` (files are out of scope), structured data, SEO plugins.
- **No cloaking.** Every client (browsers, Googlebot, AdsBot, Meta crawlers) receives exactly the same response; there is no user-agent logic.

## Google, Meta and Feed Compatibility

- **Feeds and catalogs are not modified.** Product URLs, IDs, SKUs, prices, availability, and Merchant Center / Meta catalog identifiers stay as they are. Deleted and trashed products must leave active feeds and external catalogs through your existing feed synchronisation (e.g. the XML feed plugin regenerating). The redirect does not hide obsolete listings from ad crawlers.
- **A category page is not a product landing page.** A redirect does not satisfy Google Shopping or Meta catalog landing-page requirements for a product that is still advertised. Remove such products from campaigns and feeds.
- **Attribution is preserved.** Allow-listed click identifiers and `utm_*` parameters are carried over: validated (no control characters, max. 512 characters, at most 20 parameters) and URL-encoded without altering legitimate values.
- **Some parameters are never forwarded**, whatever the allowlist or the `wcdpr_allowed_params` filter says: cart and order actions, coupons, nonces, sessions, tokens and credentials, redirect targets, and WordPress / WooCommerce internals. The settings page also refuses to save them.
- **No synthetic events.** The snippet creates no page views, `ViewContent`, `AddToCart`, or conversions, and never associates a deleted product ID with the category. The destination page fires its normal tags through your existing integrations and consent management.
- **The notice does not touch the browser history.** The `#wcdpr-…` fragment stays in the address bar instead of being removed with `history.replaceState()`. Removing it could fire an extra page view through Google Tag Manager "History Change" triggers or GA4's history-based page views. Analytics tools normally ignore URL fragments.
  - Test your own tag setup once anyway (step 5 of the checklist).

## Caching (WP Rocket, Cloudflare, Redis)

- **Never publicly cached.** Redirects are sent with `Cache-Control: private`; with marketing parameters, or for `302`, also `no-store`. A visitor's click identifiers can never be served to someone else. `301`s without parameters may be kept by the visitor's own browser for one hour.
  - **Cloudflare:** custom *Cache Rules* that override the origin's cache policy (e.g. "Cache Everything" with an edge TTL) could still cache redirects. Make sure such rules respect the origin headers, or exclude 3xx responses.
- **Bounded destination cache.** Lookups use the WordPress object cache (persistent with Redis / Memcached). There is only **one entry for the category map**, plus one per real category chain and depth, so random URLs, even with random category names, never create new cache keys.
- **Invalidation by generation token.** Each change writes a new unique generation token, so parallel changes can never produce the same generation. A request that changes several things bumps the token again when it finishes. The cache is invalidated whenever:
  - a product is published, unpublished, or trashed, restored, or deleted;
  - stock status changes;
  - product category assignments change;
  - a category is created, edited, or deleted;
  - the permalinks or the settings change.
- **Errors are never cached.**
- **No stampede.** While one request recomputes an outdated entry, parallel requests keep using the previous value for a few seconds (needs a persistent object cache; without one, every request computes for itself).
- **No global purges.** Nothing is purged in WP Rocket or Cloudflare.
- **The notice is cache-safe.** The redirect appends `#wcdpr-gone` (registry / confirmed import) or `#wcdpr-moved` (heuristic / uncertain import) to the destination. The fragment never reaches the server, so the cached category page is identical for everyone; a small inline script shows the notice only when the fragment is present. There are no cookies, sessions, or cache variations.

## Performance and Security

- **Scope.** Only front-end 404s for `GET` / `HEAD`. Everything else is excluded:
  - admin, AJAX, REST, cron, and XML-RPC requests, plus `wc-ajax` and `wc-api` endpoints;
  - search, feeds, embeds, pagination, and files / assets (any dot in a segment);
  - cart, checkout, and account pages with their endpoints;
  - over-long URLs (>1024 characters), more than 12 segments, and control characters.
- **Bounded cost.**
  - Lookups are a single primary-key query on the registry, the cached category map, and, on a cache miss, one product query (plus up to 10 product loads) per candidate category.
  - Random bot URLs share cache entries and never create registry rows.
- **Statistics are bounded and private.**
  - They are kept in their own table with atomic increments, so parallel requests never lose counts.
  - They are sampled and pruned to the retention period, and to 2000 per-URL rows (`wcdpr_stats_max_urls`); the least requested rows go first.
  - Nothing stores IP addresses, user agents, click identifiers, or query strings.
- **Safe destinations.**
  - Only internal URLs (`wp_validate_redirect` / `wp_safe_redirect`).
  - Chains are rejected on save and on enable, in both directions; at runtime they are followed at most 5 hops, and loops are detected.
  - Header injection is prevented; parameter keys and values are validated.
- **Locks.** The back-fill and import steps use owner-token locks: only the request that took a lock can release it, and locks expire after a crash.
- **Administration.** Every action requires `manage_woocommerce` and a nonce; the CSV export escapes formula injection.

## Database: Migration and Rollback

- **Tables.**
  - `{prefix}wc_deleted_product_urls`: the registry, keyed by an MD5 of the normalized path, with indexes on product ID and method/state.
  - `{prefix}wc_deleted_product_url_stats`: statistics.
- **Installation and migration.** Both run automatically through `dbDelta`. The schema version (`wcdpr_db_version` = `3`) is stored **only after every column and index of both tables has been verified**. A failure is shown on the overview page and retried (hourly on the front end, on every admin page load); missing indexes are re-created automatically.
  - Version 1 and 2 tables are upgraded in place, and their rows are kept. The version 2 statistics options (`wcdpr_daily`, `wcdpr_unresolved`) are removed, and counting starts again in the new table.
- **Writes.**
  - Lifecycle writes are idempotent upserts and never overwrite administrator entries.
  - URL and categories are captured **before** a product is trashed, unpublished, or deleted, and stored **after** WordPress reports success, so a failed delete leaves the entry unchanged.
  - Failed writes are logged (last 20, plus the PHP error log) and shown on the overview page.
  - Restoring or republishing a product removes its automatic entries.
- **Rollback.**
  - Deactivate the snippet; redirects stop immediately, and the data stays.
  - Version 2 of the snippet ignores the statistics table and works with the registry as it is.
  - To remove everything:

    ```sql
    DROP TABLE wp_wc_deleted_product_urls, wp_wc_deleted_product_url_stats;
    DELETE FROM wp_options WHERE option_name LIKE 'wcdpr\_%';
    ```

    The table prefix may differ from `wp_`.

---

## Tested Behaviour

The [end-to-end suite](../../tests/e2e/) (WordPress + WooCommerce + MariaDB in Docker; 250 checks across both suites, run in CI on every push) covers, among others:

| Area | Covered |
| :--- | :--- |
| Historical URLs | Never-recorded URLs; deleted category → parent; 2–3 missing levels; too many missing levels (`404`); out-of-stock-only and price-less-only categories; products only in subcategories / on backorder; same slug in another branch; top level below minimum depth; unknown category; numeric slugs, files, control characters, over-long URLs; switching the heuristic off (setting and filter); `301` setting |
| Deleted categories | Deleted subcategory → parent (`301`, notice); 2 missing levels; 4 missing levels (`404`); deleted second-level category → top level; parent without purchasable products skipped; same slug in another branch; unknown top level; existing empty category and live category untouched; pagination, feeds and `POST` excluded; `HEAD`; marketing parameters and cache headers; unresolved report; **re-created category served again, deleted again → redirect again**; independent of the product heuristic; `302` and minimum-depth settings; switched off by setting and filter; administrator entry wins; counters and overview |
| Registry | Trash → `302`, unpublish → `302`, delete → `301`, deleted destination category → parent, nothing left → `410`; back-fill of products trashed before activation; failed deletion keeps the state; restore / republish removes the entry; unsupported permalink structure |
| Administrator | Override of a registry entry; category target; `410`; disable → `404` without fallback; external, protocol-relative, and chained targets rejected; reverse chains and chain-forming re-enables refused; replacement product deleted later → one redirect to its category; loop inserted directly in the database → `404`; CSV export |
| Marketing | Google, Meta, Microsoft, TikTok click IDs and all `utm_*` kept; unsafe parameters dropped; denylist wins over a broad allowlist entry and cannot be saved; UTF-8 and special characters encoded; CRLF injection and over-long values dropped; no leakage between visitors; identical answers for browsers, Googlebot, AdsBot, and Meta crawlers; notice script has no tracking calls and no history changes |
| Security / caching | `GET` / `HEAD` only; REST, `wc-ajax`, pagination, files excluded; live products and pages untouched; `private` / `no-store` headers; cache invalidation (unique generation token) when stock changes; 300 parallel random URLs with bounded time and storage; unauthorized settings and import requests rejected |
| Failures | Registry query failure (no guessing); product query failure → `404` instead of `410` / `301`, not cached; failed registry write shown on the overview page; missing index and failed table installation (storefront unaffected, repaired automatically); import database failure; interrupted Dry run, import, and back-fill resume; concurrent back-fill requests never overlap; foreign lock tokens cannot release a lock |
| Import | Plain text, CSV, XML (paste and file upload, entities not expanded); duplicates and query-string variants merged; live products; external and invalid URLs; uncertain (`302`) vs confirmed (`301`) sources and upgrading; Dry run without changes; idempotent re-import; administrator entries preserved; parallel jobs isolated; parallel steps of one job never double-process |
| Statistics | Atomic daily counters under parallel load; per-URL rows bounded with the most requested URL kept; most-requested and unresolved reports |

## Production Deployment Checklist

1. Back up the database.
2. Replace the snippet in Code Snippets (Run Everywhere) and open an admin page.
3. **Áttekintés**: registry *Rendben (séma v3)*, back-fill *Kész*, write errors *Nincs*. If it shows an error, use *Újrapróbálás* and check database permissions (CREATE / ALTER TABLE).
4. Test a few real old URLs (e.g. from Search Console → Pages → Not found):

   ```bash
   curl -sI "https://yourstore.com/shop/category/old-product/?gclid=TEST" | grep -iE '^(HTTP|location|cache-control|x-redirect-by)'
   ```

   Expect `302` / `301`, a category `Location` with `gclid=TEST`, and `Cache-Control: private`. Repeat the request: Cloudflare must not answer with `cf-cache-status: HIT`. Do the same for a deleted category URL (`/product-category/parent/deleted-subcategory/`): expect `301` to the parent.
   - If CDN or server rules already redirect deleted categories, remove them after this check: they would keep hiding a category that is created again.
5. Open the destination in a browser with Google Tag Assistant / Meta Pixel Helper: the notice appears once, the category's normal page view fires once, and nothing else.
6. Optional: import the Search Console "Not found" export as *uncertain*, and old product feeds as *confirmed*, via **Import** (Dry run first).
7. After a week, review **Áttekintés**:
   - **Leggyakrabban kért régi termék-URL-ek**: candidates for a replacement product, or for bringing the product back;
   - **Nem feloldható termék-URL-ek**: add manual redirects for the valuable ones.

## Known Limitations

- **Mistyped or made-up slugs.** The heuristic cannot distinguish them from deleted products under the same category (hence the `302` default).
- **Products deleted before activation** are only recognised through the heuristic or an import. Their exact original category chain is unknown if their category was renamed: the heuristic then falls back to the deepest unchanged parent, or a `404`.
- **No prefix rules.** Whole removed category trees (e.g. a discontinued product line) have no relevant destination and answer `404` / `410`. Use a CDN rule for such prefixes if you have an alternative page.
- **Renamed categories go to the parent.** A deleted category URL cannot know its successor; for a rename, add an administrator redirect to the new category URL.
- **Category URLs that WordPress does not answer with `404` are out of scope.** WordPress resolves hierarchical category URLs by their last slug, so a wrong parent path ending in a live slug (e.g. `/product-category/old-parent/chairs/`) is served as that category with its canonical tag. Use a CDN or server redirect for such paths.
- **The purchasable check samples products.** It looks at up to 10 priced, visible products per category. A category where all of those are blocked by a plugin, while others would qualify, is treated as empty.
- **Brief stale destinations.** With a persistent object cache, a destination can be up to a few seconds stale while another request recomputes it.
- **Statistics are sampled estimates**, not unique visitors.
- **The notice** relies on JavaScript and the destination being a WooCommerce product category page. Its fragment stays in the address bar; reloading or sharing that exact URL shows it again.
