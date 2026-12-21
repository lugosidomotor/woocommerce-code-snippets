"""End-to-end tests for pixelyoursite-purchase-once, with PixelYourSite Free active.

Without the snippet a reloaded thank-you page sends the purchase event again. With it the purchase goes out once
per order (also for an order placed before the install, and for simultaneous loads), other events stay, a wrong
order key sends nothing, a late PixelYourSite settings save cannot switch purchase tracking off, and the claim
option is removed on permanent deletion only. Runs last: run.sh installs PixelYourSite and test-pys-hooks.php,
this test installs the snippet itself after the pre-install order.
"""
import json
import os
import re
import subprocess
import sys
from concurrent.futures import ThreadPoolExecutor

from e2e_lib import COMPOSE, SITE, Session, check, failures, flag, wp

REPO = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", ".."))
BROWSER = {"User-Agent": "Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36"}


def php(code):
    """WP-CLI eval as a logged-out visitor (orders created here belong to no customer)."""
    return wp("eval", code)


def install_snippet():
    src = os.path.join(REPO, "snippets", "pixelyoursite-purchase-once", "snippet.php")
    dst = "/var/www/html/wp-content/mu-plugins/pixelyoursite-purchase-once.php"
    subprocess.run(COMPOSE + ["cp", src, "wp:" + dst], check=True, capture_output=True)
    subprocess.run(COMPOSE + ["exec", "-T", "wp", "chown", "www-data:www-data", dst], check=True)


def new_order():
    out = php(
        '$o = wc_create_order(array("customer_id" => 0)); $o->add_product(wc_get_product(' + str(product) + '), 1);'
        ' $o->set_billing_email("guest@example.com"); $o->calculate_totals(); $o->set_status("processing"); $o->save();'
        ' echo wp_json_encode(array($o->get_id(), $o->get_checkout_order_received_url()));'
    )
    oid, url = json.loads(out)
    return oid, url.replace(f"http://{SITE}", "")


def static_events(path):
    """PixelYourSite's static events of a page (pixel => event ids), or None when pysOptions is missing."""
    _, html = Session().req(path, headers=BROWSER)
    m = re.search(r"var pysOptions = (\{.*?\});\s*\n", html, re.S)
    if not m:
        return None
    return json.loads(m.group(1)).get("staticEvents", {})


def purchase_pixels(events):
    return sorted(p for p, e in (events or {}).items() if "woo_purchase" in e)


def claim(oid):
    return php('global $wpdb; echo (string) $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", "wcppo_purchase_' + str(oid) + '"));')


check("PixelYourSite Free is active", php('echo defined("PYS_FREE_VERSION") ? PYS_FREE_VERSION : "";') != "")

# --- Fixtures: Meta Pixel + GA4 configured, one product -------------------------------------------------------
php(r'\PixelYourSite\Facebook()->updateOptions(array("enabled" => true, "pixel_id" => array("123456789012345")));'
    r' \PixelYourSite\GA()->updateOptions(array("enabled" => true, "tracking_id" => array("G-E2ETEST123")));')
product = int(php('$p = new WC_Product_Simple(); $p->set_name("PYS once"); $p->set_status("publish"); $p->set_regular_price("1000"); echo $p->save();'))
both = ["facebook", "ga"]

# --- Without the snippet: the bug ------------------------------------------------------------------------------
pre_id, pre_url = new_order()
check("without the snippet: first load sends the purchase (Meta + GA4)", purchase_pixels(static_events(pre_url)) == both)
check("without the snippet: a reload sends it again (the bug)", purchase_pixels(static_events(pre_url)) == both)

install_snippet()

# --- Order placed before the install ---------------------------------------------------------------------------
ev = static_events(pre_url)
check("pre-install order: reload sends no purchase", ev is not None and purchase_pixels(ev) == [], str(purchase_pixels(ev)))
check("pre-install order: PageView (init_event) stays", "init_event" in (ev or {}).get("facebook", {}))
check("pre-install order: no claim option needed", claim(pre_id) == "")

# --- New order: once --------------------------------------------------------------------------------------------
oid, url = new_order()
first = static_events(url)
check("new order: first load sends the purchase (Meta + GA4)", purchase_pixels(first) == both, str(purchase_pixels(first)))
check("new order: purchase carries this order", str(oid) in json.dumps((first or {}).get("facebook", {}).get("woo_purchase", "")))
check("new order: second load sends none", purchase_pixels(static_events(url)) == [])
check("new order: third load sends none", purchase_pixels(static_events(url)) == [])
check("claim option exists and is not autoloaded", claim(oid) in ("off", "no"), claim(oid))

# --- Wrong order key --------------------------------------------------------------------------------------------
other_id, other_url = new_order()
wrong = re.sub(r"key=wc_order_[A-Za-z0-9]+", "key=wc_order_WRONGKEY00000", other_url)
check("wrong order key: no purchase", purchase_pixels(static_events(wrong)) == [])
check("wrong order key: claims nothing", claim(other_id) == "")
check("…and the real key still measures once afterwards", purchase_pixels(static_events(other_url)) == both)

# --- Simultaneous loads -----------------------------------------------------------------------------------------
for n in range(3):
    pid, purl = new_order()
    with ThreadPoolExecutor(max_workers=8) as pool:
        results = list(pool.map(lambda _: purchase_pixels(static_events(purl)), range(8)))
    sent = sum(1 for r in results if r)
    check(f"8 simultaneous loads (order {n + 1}/3): exactly one sends the purchase", sent == 1, str(results))
    check(f"…with every pixel (order {n + 1}/3)", [r for r in results if r] == [both], str(results))

# --- Other pages untouched --------------------------------------------------------------------------------------
product_path = php(f"echo get_permalink({product});").replace(f"http://{SITE}", "")
check("product page still has ViewContent", "woo_view_content" in (static_events(product_path) or {}).get("facebook", {}))

# --- A late PixelYourSite settings save cannot switch purchase tracking off --------------------------------------
flag("pys-save", True)
check("measured order reloaded while settings are saved: no purchase", purchase_pixels(static_events(url)) == [])
flag("pys-save", False)
check("purchase tracking setting is still on", php(r'echo \PixelYourSite\PYS()->getOption("woo_purchase_enabled") ? 1 : 0;') == "1")
after_id, after_url = new_order()
check("a new order after the save still sends its purchase", purchase_pixels(static_events(after_url)) == both)

# --- Clean-up ----------------------------------------------------------------------------------------------------
php(f"wc_get_order({after_id})->delete(false);")
check("moving the order to the Trash keeps its claim", claim(after_id) in ("off", "no"))
php(f"wc_get_order({oid})->delete(true);")
check("deleting the order permanently removes its claim", claim(oid) == "")

print(f"\n{len(failures)} failure(s)" if failures else "\nAll PixelYourSite purchase-once tests passed")
sys.exit(1 if failures else 0)
