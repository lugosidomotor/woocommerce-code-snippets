# Find & Replace Text in Yoast SEO Fields

An admin page (**Eszközök → Yoast szövegcsere**, i.e. *Tools*) that finds a text in the **hand-written Yoast
SEO fields** and replaces it after approval. Typical use: unify how a brand name is written in titles that
were written by hand over the years, e.g. `AcmeShop` → `Acme Shop`.

> The admin UI labels are in Hungarian: *Keresett szöveg* (find), *Csere erre* (replace with), *Dry run*,
> *Csere* (replace), *Lista letöltése (CSV)*.

## What Is Searched

| Where | Fields | Stored in |
| --- | --- | --- |
| Products, pages, posts and other content (published, drafts, scheduled, private; **not the Trash**) | SEO title, meta description, Facebook title and description, X title and description, breadcrumb title | post meta `_yoast_wpseo_*` |
| Product categories, tags and other terms | the same fields | option `wpseo_taxonomy_meta` |
| Yoast settings | title / description / social templates (`title-*`, `metadesc-*`, `social-title-*`, `social-description-*`, `bctitle-*`), site name, organization name | option `wpseo_titles` |

Titles that come from a **template** (no hand-written title) are covered by changing the template once.
Post content, product names and URLs are **not** touched.

## Matching

- **Case-sensitive** and **whole word** by default: `AcmeShop` matches `Sofa | AcmeShop`, but not
  `AcmeShopHungary` (a social profile name) or `acmeshop.com` (a domain). Both can be switched off.
- The text is taken literally (no wildcards or regular expressions); at most 200 characters.

## Safety

- **Dry run first, approval snapshot.** The Dry run (read-only: one database query for the post fields, the two
  Yoast options for the rest) lists every field that would change, with its current and new text, links to
  the edit screens, and a CSV export. It stores the exact list with the old values for the current user (valid
  for 24 hours); *Csere* only writes that list.
- **Compare-and-swap.** Every field is read again right before it is written; a field edited since the Dry run
  is skipped, not overwritten. Post fields are updated only where the database still holds the approved old
  value.
- **Yoast stays consistent.** After a post or term field changes, its Yoast *indexable* is rebuilt, so the
  page title, the social tags and the schema show the new text at once (after a page-cache purge). Template changes are read by Yoast directly.
- **No page-cache purge per page.** The purge callbacks of WP Rocket, the Cloudflare plugin and LiteSpeed Cache
  are detached during a batch and attached again afterwards: on a real store each per-page purge cost about a
  second, and a batch of 50 changed products ran past Cloudflare's timeout (HTTP 524). Purge the whole page
  cache once at the end. `add_filter( 'wcyr_skip_cache_purge', '__return_false' )` keeps the per-page purges.
- **Write success is read back.** A field counts as changed only if it reads back with the new value; a failed
  write stops the run with the field named, and other plugins' failing queries during the update cannot stop it.
- **Time-boxed batches**: at most 50 fields and ~20 seconds per request (filters `wcyr_batch_size`,
  `wcyr_batch_seconds`); shared owner-token maintenance lock (`wc_maintenance_lock`); server-side progress, safe
  to click again after an interruption. A Dry run with more than 5,000 matches is refused (filter
  `wcyr_max_items`).
- **Authenticated AJAX POST only**: nonce, `manage_options`, and `edit_post` / `edit_term` for every item.

## Usage

1. Paste `snippet.php` into **Code Snippets** / **WPCode** (PHP, Run Everywhere) and activate it.
2. Open **Eszközök → Yoast szövegcsere**, fill in *Keresett szöveg* and *Csere erre*, keep *Csak egész szóként*
   and *Kis- és nagybetű számít* ticked, and click **Dry run**.
3. Check the list (or download it as CSV). If something must not change, edit that field by hand first and run
   the Dry run again.
4. Click **Csere** and leave the page open until it says *KÉSZ*.
5. **Purge the page cache** (e.g. WP Rocket, Cloudflare), so visitors and crawlers get the new titles.
6. Deactivate the snippet.

## Tests

`tests/e2e/test_yoast_replace.py` runs against WordPress + WooCommerce + **Yoast SEO**: product, page and draft
post fields, a category's term fields and a title template; whole-word and case-sensitive matching (a longer
word and a lowercase variant stay), the Trash excluded, a field edited after the Dry run skipped, the busy
lock, rebuilt Yoast indexables, and the new `<title>` on the product page.
