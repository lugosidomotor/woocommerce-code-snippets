"""End-to-end tests for redirect-deleted-products-to-category: historical heuristic, registry lifecycle,
administrator redirects, import, marketing parameters, security, caching and failure handling.
Runs after test_suite.py against the same disposable stack.
"""
import concurrent.futures
import json
import re
import sys
import time
import uuid

from e2e_lib import Session, check, failures, flag, raw, registry_count, registry_row, wp, wp_eval

admin = Session()
admin.login()


def expect(method, path, status, location=None, label="", headers=None, fragment=None):
    st, loc, cc, hdrs = raw(method, path, headers)
    base, _, frag = loc.partition("#")
    ok = st == status and (location is None or base == location) and (fragment is None or frag == fragment)
    check(f"{method} {path[:90]} -> {status} {location or ''} {label}".strip(), ok, f"got {st} {loc}")
    return st, loc, cc, hdrs


def product(name, slug, cat_slugs, stock="instock", status="publish"):
    ids = ",".join(f'(int) get_term_by("slug", "{c}", "product_cat")->term_id' for c in cat_slugs)
    return int(wp_eval(f'$p = new WC_Product_Simple(); $p->set_name("{name}"); $p->set_slug("{slug}"); $p->set_regular_price("100"); $p->set_category_ids([{ids}]); $p->set_stock_status("{stock}"); $p->set_status("{status}"); echo $p->save();'))


def cat(name, slug, parent_slug=None):
    parent = f'(int) get_term_by("slug", "{parent_slug}", "product_cat")->term_id' if parent_slug else "0"
    return int(wp_eval(f'$r = wp_insert_term("{name}", "product_cat", ["slug" => "{slug}", "parent" => {parent}]); echo is_wp_error($r) ? get_term_by("slug", "{slug}", "product_cat")->term_id : $r["term_id"];'))


def settings(**changes):
    html = admin.admin_html("page=wc-deleted-product-urls&tab=settings", "wcdpr_save_settings")
    nonce = admin.form_nonce(html, "wcdpr_save_settings")
    current = {"heuristic": "1", "heuristic_status": "302", "heuristic_min_depth": "2", "heuristic_max_unknown": "3", "notice": "1", "stats": "1", "retention_days": "30",
               "params": "gclid,gbraid,wbraid,dclid,gclsrc,fbclid,msclkid,ttclid,_gl,utm_*"}
    current.update({k: str(v) for k, v in changes.items()})
    fields = {"action": "wcdpr_save_settings", "_wpnonce": nonce}
    fields.update({k: v for k, v in current.items() if v not in ("0", "")})
    admin.post_admin(fields)


def save_redirect(**fields):
    html = admin.admin_html("page=wc-deleted-product-urls&tab=redirects", "wcdpr_save_redirect")
    nonce = admin.form_nonce(html, "wcdpr_save_redirect")
    data = {"action": "wcdpr_save_redirect", "_wpnonce": nonce}
    data.update(fields)
    status, body = admin.post_admin(data)
    return body


# ------------------------------------------------------------------------------------------------
# Fixtures: a separate category tree
# ------------------------------------------------------------------------------------------------
cat("Történeti", "hist")
cat("Hist fotelek", "hist-fotelek", "hist")
cat("Hist kira", "hist-kira", "hist-fotelek")
cat("Hist székek", "hist-szekek", "hist")
cat("Hist elfogyott", "hist-oos", "hist")
cat("Hist leszármazott", "hist-desc", "hist")
cat("Hist leszármazott gyerek", "hist-desc-child", "hist-desc")
cat("Hist törlendő", "hist-del", "hist")
ids = {
    "hk-a": product("HK A", "hk-a", ["hist-kira"]),
    "hk-b": product("HK B", "hk-b", ["hist-kira"]),
    "hk-c": product("HK C", "hk-c", ["hist-kira"]),
    "hf-a": product("HF A", "hf-a", ["hist-fotelek"]),
    "hs-a": product("HS A", "hs-a", ["hist-szekek"]),
    "ho-a": product("HO A", "ho-a", ["hist-oos"], "outofstock"),
    "hdc": product("HDC", "hdc-a", ["hist-desc-child"], "onbackorder"),
    "hd-x": product("HD X", "hd-x", ["hist-del"]),
    "hd-y": product("HD Y", "hd-y", ["hist-del"]),
}
check("heuristic is on by default", "Bekapcsolva" in admin.admin_html("page=wc-deleted-product-urls", "wcdpr-health"))

# ------------------------------------------------------------------------------------------------
# Historical URLs (deleted before the registry existed: never recorded)
# ------------------------------------------------------------------------------------------------
expect("GET", "/shop/hist/hist-fotelek/hist-kira/regi-termek/", 302, "/product-category/hist/hist-fotelek/hist-kira/", "(category exists)", fragment="wcdpr-moved")
expect("GET", "/shop/hist/hist-fotelek/torolt-kat/regi-termek/", 302, "/product-category/hist/hist-fotelek/", "(deleted category -> parent)")
expect("GET", "/shop/hist/hist-fotelek/t1/t2/regi/", 302, "/product-category/hist/hist-fotelek/", "(3 unknown levels)")
expect("GET", "/shop/hist/hist-fotelek/t1/t2/t3/regi/", 404, None, "(4 unknown levels: too speculative)")
expect("GET", "/shop/hist/hist-oos/regi/", 404, None, "(only out-of-stock products; parent too generic)")
expect("GET", "/shop/hist/hist-desc/regi/", 302, "/product-category/hist/hist-desc/", "(products only in a subcategory, on backorder)")
expect("GET", "/shop/hist/hist-szekek/hist-kira/regi/", 302, "/product-category/hist/hist-szekek/", "(same slug elsewhere is ignored)")
expect("GET", "/shop/hist/regi/", 404, None, "(top level only: below the minimum depth)")
expect("GET", "/shop/nincs-ilyen/regi/", 404, None, "(no known category)")
expect("GET", "/shop/hist/hist-fotelek/1600/", 404, None, "(numeric slug is not a product)")
expect("GET", "/shop/hist/hist-fotelek/kep.jpg", 404, None, "(file)")
expect("GET", "/shop/hist/hist-fotelek/%00x/", 404, None, "(control character)")
expect("GET", "/shop/hist/hist-fotelek/" + "a" * 1100 + "/", 404, None, "(over-long URL)")
expect("GET", "/shop/hist/hist-fotelek/hist-kira/hk-a/", 200, None, "(live product untouched)")
expect("GET", "/sample-page/", 200, None, "(live page untouched)")
expect("GET", "/shop/page/3/", 404, None, "(pagination)")
st, loc, _, _ = raw("GET", "/shop/hist/hist-fotelek/regi/?wc-ajax=get_refreshed_fragments")
check("wc-ajax requests are never redirected", st not in (301, 302) and loc == "", f"{st} {loc}")
expect("GET", "/wp-json/nincs/", 404, None, "(REST)")
expect("POST", "/shop/hist/hist-fotelek/hist-kira/regi-termek/", 404, None, "(POST)")
expect("HEAD", "/shop/hist/hist-fotelek/hist-kira/regi-termek/", 302, "/product-category/hist/hist-fotelek/hist-kira/")

ua_results = {raw("GET", "/shop/hist/hist-fotelek/x-old/", {"User-Agent": ua})[:2] for ua in (
    "Mozilla/5.0 (Windows NT 10.0) Chrome/140", "Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)",
    "AdsBot-Google (+http://www.google.com/adsbot.html)", "facebookexternalhit/1.1", "meta-externalads/1.1")}
check("identical answer for browsers, Googlebot, AdsBot and Meta crawlers (no cloaking)", len(ua_results) == 1, ua_results)

# Settings: status, switch, filter
settings(heuristic_status=301)
expect("GET", "/shop/hist/hist-fotelek/regi-301/", 301, "/product-category/hist/hist-fotelek/", "(heuristic status set to 301)")
settings(heuristic=0)
expect("GET", "/shop/hist/hist-fotelek/regi-off/", 404, None, "(heuristic switched off in settings)")
settings()
flag("heuristic-off", True)
expect("GET", "/shop/hist/hist-fotelek/regi-filter/", 404, None, "(heuristic switched off by filter)")
flag("heuristic-off", False)

# ------------------------------------------------------------------------------------------------
# Marketing parameters and caching
# ------------------------------------------------------------------------------------------------
q = ("gclid=CjwKCAiA-1&gbraid=0AAAA-x&wbraid=Ck-1&dclid=CNa1&gclsrc=aw.ds&fbclid=IwAR0-abc_DEF&msclkid=ms-1&ttclid=tt1&_gl=1*abc*_ga"
     "&utm_source=facebook&utm_medium=cpc&utm_campaign=Kar%C3%A1csony%202026&utm_content=a%2Bb&utm_term=kanap%C3%A9&utm_id=123"
     "&add-to-cart=12&remove_item=x&_wpnonce=abc&session_id=s1&redirect_to=https%3A%2F%2Fevil.example&token=t")
st, loc, cc, hdrs = raw("GET", "/shop/hist/hist-fotelek/regi-utm/?" + q)
query = loc.split("?", 1)[1].split("#")[0] if "?" in loc else ""
keys = [kv.split("=")[0] for kv in query.split("&")]
check("click IDs and utm_* kept", all(k in keys for k in ("gclid", "gbraid", "wbraid", "dclid", "gclsrc", "fbclid", "msclkid", "ttclid", "_gl", "utm_source", "utm_medium", "utm_campaign", "utm_content", "utm_term", "utm_id")), keys)
check("unsafe parameters dropped", not any(k in keys for k in ("add-to-cart", "remove_item", "_wpnonce", "session_id", "redirect_to", "token")), keys)
check("values encoded correctly (UTF-8, +, *)", "utm_campaign=Kar%C3%A1csony%202026" in query and "utm_content=a%2Bb" in query and "_gl=1%2Aabc%2A_ga" in query, query[:200])
check("click-ID responses are never stored by caches", "no-store" in cc and "private" in cc, cc)
st, loc, cc, hdrs = raw("GET", "/shop/hist/hist-fotelek/regi-inj/?utm_source=a%0d%0aSet-Cookie:%20x=1&gclid=" + "x" * 600 + "&fbclid=ok")
check("CRLF injection and over-long values are dropped", "Set-Cookie" not in hdrs and "utm_source" not in loc and "gclid" not in loc and "fbclid=ok" in loc, loc)
a = raw("GET", "/shop/hist/hist-fotelek/regi-iso/?gclid=AAA")[1]
b = raw("GET", "/shop/hist/hist-fotelek/regi-iso/?gclid=BBB")[1]
check("no attribution leaks between visitors", "gclid=AAA" in a and "gclid=BBB" in b and "AAA" not in b, (a, b))

# Destination cache invalidation (availability changes)
expect("GET", "/shop/hist/hist-oos/regi-cache/", 404, None, "(before restock)")
wp_eval(f'wc_update_product_stock_status({ids["ho-a"]}, "instock");')
expect("GET", "/shop/hist/hist-oos/regi-cache/", 302, "/product-category/hist/hist-oos/", "(after restock: cache invalidated)")
wp_eval(f'wc_update_product_stock_status({ids["ho-a"]}, "outofstock");')
expect("GET", "/shop/hist/hist-oos/regi-cache/", 404, None, "(out of stock again)")

# ------------------------------------------------------------------------------------------------
# Notice on the destination (fragment, no events)
# ------------------------------------------------------------------------------------------------
st, html = Session().req("/product-category/hist/hist-fotelek/")
script = re.search(r'<script id="wcdpr-notice">(.*?)</script>', html, re.S)
check("notice script present on category pages", bool(script))
check("notice script fires no analytics / pixel events", script and not re.search(r"fbq\(|gtag\(|dataLayer|ga\(|ttq\.", script.group(1)))
settings(notice=0)
expect("GET", "/shop/hist/hist-fotelek/regi-nonotice/", 302, "/product-category/hist/hist-fotelek/", "(notice off: no fragment)", fragment="")
settings()

# ------------------------------------------------------------------------------------------------
# Registry lifecycle, administrator redirects
# ------------------------------------------------------------------------------------------------
wp_eval(f'wp_trash_post({ids["hk-b"]});')
expect("GET", "/shop/hist/hist-fotelek/hist-kira/hk-b/", 302, "/product-category/hist/hist-fotelek/hist-kira/", "(trashed -> registry 302)", fragment="wcdpr-gone")
check("registry recorded the trashed product", (registry_row("shop/hist/hist-fotelek/hist-kira/hk-b") or {}).get("state") == "trashed")

save_redirect(source="/shop/hist/hist-fotelek/hist-kira/hk-b/", target="/product-category/hist/hist-szekek/", status="301")
expect("GET", "/shop/hist/hist-fotelek/hist-kira/hk-b/", 301, "/product-category/hist/hist-szekek/", "(administrator override wins)", fragment="")
wp_eval(f'wc_get_product({ids["hk-b"]})->delete(true);')
row = registry_row("shop/hist/hist-fotelek/hist-kira/hk-b")
check("permanent delete keeps the administrator entry", row and row["method"] == "manual" and row["target"] == "/product-category/hist/hist-szekek/", row)

h = re.search(r"edit=([a-f0-9]{32})", admin.admin_html("page=wc-deleted-product-urls&tab=redirects&q=hk-b", "hk-b"))
row_nonce_html = admin.admin_html("page=wc-deleted-product-urls&tab=redirects&q=hk-b", "wcdpr_row_action")
row_nonce = re.search(r"do=disable(?:&amp;|&#038;)hash=[a-f0-9]{32}(?:&amp;|&#038;)_wpnonce=([a-f0-9]+)", row_nonce_html)
admin.req(f"/wp-admin/admin-post.php?action=wcdpr_row_action&do=disable&hash={h.group(1)}&_wpnonce={row_nonce.group(1)}")
expect("GET", "/shop/hist/hist-fotelek/hist-kira/hk-b/", 404, None, "(disabled entry: 404, no heuristic fallback)")
admin.req(f"/wp-admin/admin-post.php?action=wcdpr_row_action&do=enable&hash={h.group(1)}&_wpnonce={row_nonce.group(1)}")
expect("GET", "/shop/hist/hist-fotelek/hist-kira/hk-b/", 301, "/product-category/hist/hist-szekek/", "(enabled again)")

before = registry_count()
save_redirect(source="/shop/hist/x-evil/", target="https://evil.example/x", status="301")
save_redirect(source="/shop/hist/x-evil2/", target="//evil.example/x", status="301")
save_redirect(source="/shop/hist/x-loop/", target="/shop/hist/hist-fotelek/hist-kira/hk-b/", status="301")
check("external, protocol-relative and chained targets are rejected", registry_count() == before and not registry_row("shop/hist/x-evil") and not registry_row("shop/hist/x-loop"))
save_redirect(source="/shop/hist/hist-fotelek/kezi-410/", status="410")
expect("GET", "/shop/hist/hist-fotelek/kezi-410/", 410, None, "(administrator 410)")
save_redirect(source="/shop/hist/hist-fotelek/kezi-kat/", target_term=wp("term", "get", "product_cat", "hist-szekek", "--by=slug", "--field=term_id"), status="302")
expect("GET", "/shop/hist/hist-fotelek/kezi-kat/", 302, "/product-category/hist/hist-szekek/", "(administrator category target)")

# Deleted destination category: registry walks up (registry allows the top level)
wp_eval(f'$p = wc_get_product({ids["hd-x"]}); $p->delete(false); wc_get_product({ids["hd-x"]})->delete(true);')
expect("GET", "/shop/hist/hist-del/hd-x/", 301, "/product-category/hist/hist-del/", "(deleted product -> its category)")
wp_eval(f'wc_get_product({ids["hd-y"]})->delete(true); wp_delete_term(get_term_by("slug", "hist-del", "product_cat")->term_id, "product_cat");')
expect("GET", "/shop/hist/hist-del/hd-x/", 301, "/product-category/hist/", "(its category deleted -> parent)")

# Failed deletion does not finalize the state
wp_eval(f'wp_trash_post({ids["hk-c"]});')
flag("block-delete", True)
wp_eval(f'wp_delete_post({ids["hk-c"]}, true);')
flag("block-delete", False)
check("failed permanent delete keeps the entry 'trashed'", (registry_row("shop/hist/hist-fotelek/hist-kira/hk-c") or {}).get("state") == "trashed" and wp("post", "get", str(ids["hk-c"]), "--field=post_status") == "trash")
wp_eval(f'wp_untrash_post({ids["hk-c"]}); wp_update_post(["ID" => {ids["hk-c"]}, "post_status" => "publish"]);')
check("restore + publish removes the automatic entry", registry_row("shop/hist/hist-fotelek/hist-kira/hk-c") is None)

# Registry unavailable: never fall back to a guess
flag("break-lookup", True)
expect("GET", "/shop/hist/hist-fotelek/hist-kira/hk-b/", 404, None, "(registry error: no guess overrides the admin entry)")
expect("GET", "/shop/hist/hist-fotelek/regi-dbfail/", 404, None, "(registry error: heuristic not used)")
flag("break-lookup", False)

# ------------------------------------------------------------------------------------------------
# Import (dry run, batches, duplicates, protection of administrator entries)
# ------------------------------------------------------------------------------------------------
text = "\n".join([
    "http://localhost:8089/shop/hist/hist-fotelek/import-old-1/",
    "/shop/hist/hist-fotelek/hist-kira/import-old-2/",
    "http://localhost:8089/shop/hist/hist-fotelek/hist-kira/hk-a/",
    "https://external.example/shop/hist/x/",
    "/shop/hist/../etc/passwd",
    "http://localhost:8089/shop/hist/hist-fotelek/import-old-1/",
    "id,link",
    '"1","http://localhost:8089/shop/hist/hist-szekek/import-old-3/"',
    "<item><g:link><![CDATA[http://localhost:8089/shop/hist/hist-desc/import-old-4/]]></g:link></item>",
    "http://localhost:8089/shop/hist/hist-fotelek/hist-kira/hk-b/",
])
before = registry_count()
html = admin.admin_html("page=wc-deleted-product-urls&tab=import", "wcdpr_import_preview")
admin.post_admin({"action": "wcdpr_import_preview", "_wpnonce": admin.form_nonce(html, "wcdpr_import_preview"), "urls": text})
html = admin.admin_html("page=wc-deleted-product-urls&tab=import", "wcdpr-import-run")
counts = dict(re.findall(r"<tr><td>([^<]+)</td><td>(\d+)</td></tr>", html))
check("import dry run classifies URLs", counts.get("Új, felvehető") == "4" and counts.get("Élő termék (kihagyva)") == "1" and counts.get("Más domain (elutasítva)") == "1" and counts.get("Érvénytelen (elutasítva)") == "1" and counts.get("Kézi átirányítás (érintetlen)") == "1", counts)
check("dry run changes nothing", registry_count() == before)

nonce = re.search(r"const nonce = '([a-f0-9]+)'", html).group(1)
flag("break-import", True)
r = admin.ajax({"action": "wcdpr_import_batch", "nonce": nonce})["data"]
flag("break-import", False)
check("database failure during import is reported, nothing skipped", r["error"] and r["processed"] == 0 and registry_count() == before, r)
flag("import-small", True)
r1 = admin.ajax({"action": "wcdpr_import_batch", "nonce": nonce})["data"]
flag("import-small", False)
check("interrupted import keeps its progress", r1["processed"] == 1 and not r1["done"], r1)
r2 = admin.ajax({"action": "wcdpr_import_batch", "nonce": nonce})["data"]
check("import resumes and finishes", r2["done"] and r2["processed"] == 4 and registry_count() == before + 4, r2)
check("administrator entry untouched by the import", (registry_row("shop/hist/hist-fotelek/hist-kira/hk-b") or {}).get("target") == "/product-category/hist/hist-szekek/")
expect("GET", "/shop/hist/hist-fotelek/import-old-1/", 301, "/product-category/hist/hist-fotelek/", "(imported historical URL -> 301)", fragment="wcdpr-gone")

html = admin.admin_html("page=wc-deleted-product-urls&tab=import", "wcdpr_import_preview")
admin.post_admin({"action": "wcdpr_import_preview", "_wpnonce": admin.form_nonce(html, "wcdpr_import_preview"), "urls": text})
html = admin.admin_html("page=wc-deleted-product-urls&tab=import", "wcdpr-import-run")
counts = dict(re.findall(r"<tr><td>([^<]+)</td><td>(\d+)</td></tr>", html))
check("re-import is idempotent (all known)", counts.get("Új, felvehető") == "0" and counts.get("Már szerepel (kihagyva)") == "4", counts)

boundary = uuid.uuid4().hex
html = admin.admin_html("page=wc-deleted-product-urls&tab=import", "wcdpr_import_preview")
xml = '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><item><g:link>http://localhost:8089/shop/hist/hist-szekek/xml-old-5/</g:link><d>&x;</d></item></rss>'
body = "".join([
    f"--{boundary}\r\nContent-Disposition: form-data; name=\"action\"\r\n\r\nwcdpr_import_preview\r\n",
    f"--{boundary}\r\nContent-Disposition: form-data; name=\"_wpnonce\"\r\n\r\n{admin.form_nonce(html, 'wcdpr_import_preview')}\r\n",
    f"--{boundary}\r\nContent-Disposition: form-data; name=\"urls\"\r\n\r\n\r\n",
    f"--{boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"feed.xml\"\r\nContent-Type: text/xml\r\n\r\n{xml}\r\n--{boundary}--\r\n",
]).encode()
admin.req("/wp-admin/admin-post.php", raw_body=body, headers={"Content-Type": f"multipart/form-data; boundary={boundary}"})
html = admin.admin_html("page=wc-deleted-product-urls&tab=import", "wcdpr-import-run")
check("XML file upload parsed as text (no entity expansion)", "xml-old-5" in html and "root:" not in html)

# ------------------------------------------------------------------------------------------------
# Unauthorized requests
# ------------------------------------------------------------------------------------------------
wp("user", "create", "vevo", "vevo@example.com", "--role=customer", "--user_pass=vevo", check_rc=False)
customer = Session()
customer.login("vevo", "vevo")
st, _ = customer.post_admin({"action": "wcdpr_save_settings", "heuristic_status": "301"})
st2, _ = admin.post_admin({"action": "wcdpr_save_settings", "heuristic_status": "301"})
check("settings change without nonce / without capability is rejected", st in (302, 403) and st2 == 403 and "301" != json.loads(wp("option", "get", "wcdpr_settings", "--format=json") or "{}").get("heuristic_status", "302"), (st, st2))
r = customer.ajax({"action": "wcdpr_import_batch", "nonce": nonce})
check("import batch rejected for customers", r == -1 or (isinstance(r, dict) and r.get("status") in (400, 403)), str(r)[:80])

# ------------------------------------------------------------------------------------------------
# Bot traffic: bounded cost and storage
# ------------------------------------------------------------------------------------------------
rows_before = registry_count()
t0 = time.time()


def hit(i):
    return raw("GET", f"/shop/hist/hist-fotelek/rnd-{i}-{uuid.uuid4().hex[:6]}/" if i % 2 else f"/shop/rnd-{i}-{uuid.uuid4().hex[:6]}/x-{i}/")[0]


with concurrent.futures.ThreadPoolExecutor(8) as ex:
    codes = list(ex.map(hit, range(300)))
elapsed = time.time() - t0
unresolved = json.loads(wp("option", "get", "wcdpr_unresolved", "--format=json") or "{}")
check("300 random URLs: products-like under a category redirect, the rest 404", codes.count(302) == 150 and codes.count(404) == 150, {c: codes.count(c) for c in set(codes)})
check("random traffic is fast (< 60 s for 300 requests)", elapsed < 60, f"{elapsed:.1f}s")
check("no registry growth from random traffic", registry_count() == rows_before)
check("unresolved list stays bounded (<= 200)", len(unresolved) <= 200, len(unresolved))
daily = json.loads(wp("option", "get", "wcdpr_daily", "--format=json") or "{}")
check("heuristic hits are counted (aggregated per day)", sum(int(v.get("heuristic", 0)) for v in daily.values()) >= 150, daily)

st, csv = admin.req("/wp-admin/admin-post.php?action=wcdpr_export&_wpnonce=" + re.search(r"action=wcdpr_export(?:&amp;|&#038;)_wpnonce=([a-f0-9]+)", admin.admin_html("page=wc-deleted-product-urls&tab=redirects", "wcdpr_export")).group(1))
check("CSV export", st == 200 and csv.startswith("path,method,state") and "hk-b" in csv)

# ------------------------------------------------------------------------------------------------
# Back-fill: interrupted and concurrent runs
# ------------------------------------------------------------------------------------------------
bf = [product(f"BF {i}", f"bf-{i}", ["hist-kira"]) for i in range(9)]
wp_eval("foreach ([" + ",".join(map(str, bf)) + "] as $id) { wp_trash_post($id); } global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->prefix}wc_deleted_product_urls WHERE slug LIKE 'bf-%'\"); update_option('wcdpr_backfill', '0', false); update_option('e2e_bf_max', 0, false); update_option('e2e_bf_running', 0, false);")
flag("backfill-slow", True)
admin.admin_html("page=wc-deleted-product-urls")
progress = wp("option", "get", "wcdpr_backfill")
check("interrupted back-fill keeps numeric progress", progress.isdigit() and progress != "0", progress)
with concurrent.futures.ThreadPoolExecutor(6) as ex:
    list(ex.map(lambda _: admin.req("/wp-admin/admin.php?page=wc-deleted-product-urls"), range(12)))
for _ in range(10):
    if wp("option", "get", "wcdpr_backfill") == "done":
        break
    admin.req("/wp-admin/admin.php?page=wc-deleted-product-urls")
flag("backfill-slow", False)
check("concurrent back-fill requests never overlap (lock)", wp("option", "get", "e2e_bf_max") == "1", wp("option", "get", "e2e_bf_max"))
check("back-fill completes and records every trashed product once", wp("option", "get", "wcdpr_backfill") == "done" and all((registry_row(f"shop/hist/hist-fotelek/hist-kira/bf-{i}") or {}).get("state") == "trashed" for i in range(9)))
check("back-fill lock released", wp("option", "get", "wcdpr_backfill_lock", check_rc=False) == "")

# ------------------------------------------------------------------------------------------------
# Unsupported permalink structure, then schema failure (destructive: last)
# ------------------------------------------------------------------------------------------------
wp_eval('$p = get_option("woocommerce_permalinks"); $p["product_base"] = "/product/"; update_option("woocommerce_permalinks", $p);')
wp("rewrite", "flush")
expect("GET", "/product/regi-termek/", 404, None, "(no category in product URLs: nothing invented)")
wp_eval('$p = get_option("woocommerce_permalinks"); $p["product_base"] = "/shop/%product_cat%/"; update_option("woocommerce_permalinks", $p);')
wp("rewrite", "flush")
expect("GET", "/shop/hist/hist-fotelek/hist-kira/hk-a/", 200, None, "(permalinks restored)")

flag("break-schema", True)
wp_eval('global $wpdb; $wpdb->query("DROP TABLE {$wpdb->prefix}wc_deleted_product_urls"); delete_option("wcdpr_db_version"); delete_option("wcdpr_install_error");')
health = admin.admin_html("page=wc-deleted-product-urls", "wcdpr-health")
check("failed schema install: version not stored, health shows the error", wp("option", "get", "wcdpr_db_version", check_rc=False) == "" and "HIBA" in health)
expect("GET", "/shop/hist/hist-fotelek/regi-noschema/", 404, None, "(registry unavailable: storefront keeps working)")
expect("GET", "/shop/hist/hist-fotelek/hist-kira/hk-a/", 200, None, "(live product during schema failure)")
flag("break-schema", False)
admin.admin_html("page=wc-deleted-product-urls", "wcdpr-health")
check("schema installs once the failure is gone", wp("option", "get", "wcdpr_db_version") == "2")

print("\n" + ("ALL PASS" if not failures else f"{len(failures)} FAILED: " + "; ".join(failures)), flush=True)
sys.exit(1 if failures else 0)
