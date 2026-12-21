# PixelYourSite Free: Purchase Event Only Once per Order

**PixelYourSite Free** sends the WooCommerce purchase event again every time the order-received ("thank you")
page is reloaded, with the same order number: the Meta Pixel *Purchase*, its Conversions API copy and the GA4
*purchase*. A customer who refreshes the page, reopens the tab or comes back from the browser history can count
the same order two or three times in Meta and GA4. The setting that prevents this, *Fire the event only once for
each order*, only works in PixelYourSite PRO.

This snippet makes the purchase event go out **once per order**. It has no admin page and nothing to configure.

## How It Works

The snippet drops the repeated purchase event in PixelYourSite's own `pys_validate_pixel_event` filter, for every
pixel (Meta, GA4 …), so neither the browser event nor its server-side (Conversions API) copy is sent. Other events
(PageView, ViewContent, AddToCart …) and WooCommerce itself are not touched.

The purchase event is dropped when:

| Case | How it is detected |
| --- | --- |
| The order was already measured on an earlier load | PixelYourSite's own order flag `_pys_purchase_event_fired`, read on `wp`, before PixelYourSite sets it for the current request. Orders placed **before** the snippet was installed are covered too. |
| Several loads of the same thank-you page run at the same time | One option per order, `wcppo_purchase_<order ID>` (not autoloaded), created with `add_option()`. The unique `option_name` makes it atomic: exactly one request sends the event. |

The claim option is deleted when the order is **deleted permanently**. Moving the order to the Trash keeps it, so a
restored order is not measured again.

**PixelYourSite's settings are never changed.** Switching *woo_purchase_enabled* off for one request in memory
would look simpler, but any settings save later in the same request (by PixelYourSite or another plugin) would
store it, and purchase tracking would silently stop for every order. The e2e test simulates exactly that save.

## Usage

1. Paste `snippet.php` into **Code Snippets** / **WPCode** (PHP, **Run Everywhere**: the clean-up on permanent
   order deletion runs in the admin) and activate it. Keep it active.
2. Run only one snippet of this kind; deactivate any other "purchase once" code.
3. No cache purge is needed: the order-received page is never cached.

## Verifying

Use a **new** order every time: an order's thank-you page measures once, so a reloaded test order shows nothing.

- In the page source of the thank-you page, `"woo_purchase"` appears inside `pysOptions` on the first load and is
  gone after a reload, while the PageView (`init_event`) stays.
- Or watch the Meta Pixel Helper / GA4 DebugView: one *Purchase* / *purchase* on the first load, none on reloads.

After a PixelYourSite update, reload a test order's thank-you page once more. If PixelYourSite renamed the filter
or the event, the snippet has no effect and the old behaviour returns; it never blocks the first purchase.

## Related Setting: Variation IDs in GA4

If your Merchant Center feed lists **variations** (as most WooCommerce feeds do) but GA4 receives the **parent**
product ID, Google Ads cannot match sold items to the feed. That is a PixelYourSite setting, not a snippet:
**PixelYourSite → WooCommerce → Google Tags ID settings → *Treat variable products like simple products* → off**,
with the ID set to *Product ID* (or whatever your feed uses). Purge the page cache afterwards, because the setting
is part of every cached page.

## Tests

[`tests/e2e/test_pys_purchase_once.py`](../../tests/e2e/test_pys_purchase_once.py) installs PixelYourSite Free
11.4.9.1 in the disposable stack and checks: the duplicate without the snippet, a pre-install order, once per new
order, eight simultaneous loads, a wrong order key, an untouched product page, a simulated settings save, and the
clean-up on permanent deletion.
