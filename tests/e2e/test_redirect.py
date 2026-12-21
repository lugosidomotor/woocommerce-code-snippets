"""End-to-end tests for redirect-deleted-products-to-category: historical heuristic, registry lifecycle,
administrator redirects and the redirect graph, import jobs, marketing parameters, security, caching,
statistics and failure handling. Runs after test_suite.py against the same disposable stack.
"""
import concurrent.futures
import json
import re
import subprocess
import sys
import time
import uuid

from e2e_lib import COMPOSE, Session, check, failures, flag, raw, registry_count, registry_row, wp, wp_eval

admin = Session()
admin.login()
TABLE = "{$wpdb->prefix}wc_deleted_product_urls"
STATS = "{$wpdb->prefix}wc_deleted_product_url_stats"


def expect(method, path, status, location=None, label="", headers=None, fragment=None):
    st, loc, cc, hdrs = raw(method, path, headers)
    base, _, frag = loc.partition("#")
    ok = st == status and (location is None or base == location) and (fragment is None or frag == fragment)
    check(f"{method} {path[:90]} -> {status} {location or ''} {label}".strip(), ok, f"got {st} {loc}")
    return st, loc, cc, hdrs


def product(name, slug, cat_slugs, stock="instock", status="publish", price="100"):
    ids = ",".join(f'(int) get_term_by("slug", "{c}", "product_cat")->term_id' for c in cat_slugs)
    return int(wp_eval(f'$p = new WC_Product_Simple(); $p->set_name("{name}"); $p->set_slug("{slug}"); $p->set_regular_price("{price}"); $p->set_category_ids([{ids}]); $p->set_stock_status("{stock}"); $p->set_status("{status}"); echo $p->save();'))


def cat(name, slug, parent_slug=None):
    parent = f'(int) get_term_by("slug", "{parent_slug}", "product_cat")->term_id' if parent_slug else "0"
    return int(wp_eval(f'$r = wp_insert_term("{name}", "product_cat", ["slug" => "{slug}", "parent" => {parent}]); echo is_wp_error($r) ? get_term_by("slug", "{slug}", "product_cat")->term_id : $r["term_id"];'))


def sql(query):
    return json.loads(wp_eval(f'global $wpdb; echo wp_json_encode($wpdb->get_results("{query}", ARRAY_A));') or "[]")


def settings(**changes):
    html = admin.admin_html("page=wc-deleted-product-urls&tab=settings", "wcdpr_save_settings")
    nonce = admin.form_nonce(html, "wcdpr_save_settings")
    current = {"heuristic": "1", "heuristic_status": "302", "heuristic_min_depth": "2", "heuristic_max_unknown": "3",
               "category": "1", "category_status": "301", "category_min_depth": "1", "notice": "1", "stats": "1", "retention_days": "30",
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


def row_action(path_query, do):
    html = admin.admin_html(f"page=wc-deleted-product-urls&tab=redirects&q={path_query}", "wcdpr_row_action")
    m = re.search(r"do=(?:enable|disable)(?:&amp;|&#038;)hash=([a-f0-9]{32})(?:&amp;|&#038;)_wpnonce=([a-f0-9]+)", html)
    status, body = admin.req(f"/wp-admin/admin-post.php?action=wcdpr_row_action&do={do}&hash={m.group(1)}&_wpnonce={m.group(2)}")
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
cat("Hist ár nélkül", "hist-noprice", "hist")
ids = {
    "hk-a": product("HK A", "hk-a", ["hist-kira"]),
    "hk-b": product("HK B", "hk-b", ["hist-kira"]),
    "hk-c": product("HK C", "hk-c", ["hist-kira"]),
    "hf-a": product("HF A", "hf-a", ["hist-fotelek"]),
    "hs-a": product("HS A", "hs-a", ["hist-szekek"]),
    "hr-a": product("HR A", "hr-a", ["hist-szekek"]),
    "ho-a": product("HO A", "ho-a", ["hist-oos"], "outofstock"),
    "hdc": product("HDC", "hdc-a", ["hist-desc-child"], "onbackorder"),
    "hd-x": product("HD X", "hd-x", ["hist-del"]),
    "hd-y": product("HD Y", "hd-y", ["hist-del"]),
    "hn-a": product("HN A", "hn-a", ["hist-noprice"], price=""),
}
check("heuristic is on by default", "Bekapcsolva" in admin.admin_html("page=wc-deleted-product-urls", "wcdpr-health"))
check("schema version 3 with the statistics table", wp("option", "get", "wcdpr_db_version") == "3" and sql(f"SHOW TABLES LIKE '{STATS}'"))

# ------------------------------------------------------------------------------------------------
# Historical URLs (deleted before the registry existed: never recorded)
# ------------------------------------------------------------------------------------------------
expect("GET", "/shop/hist/hist-fotelek/hist-kira/regi-termek/", 302, "/product-category/hist/hist-fotelek/hist-kira/", "(category exists)", fragment="wcdpr-moved")
expect("GET", "/shop/hist/hist-fotelek/torolt-kat/regi-termek/", 302, "/product-category/hist/hist-fotelek/", "(deleted category -> parent)")
expect("GET", "/shop/hist/hist-fotelek/t1/t2/regi/", 302, "/product-category/hist/hist-fotelek/", "(3 unknown levels)")
expect("GET", "/shop/hist/hist-fotelek/t1/t2/t3/regi/", 404, None, "(4 unknown levels: too speculative)")
expect("GET", "/shop/hist/hist-oos/regi/", 404, None, "(only out-of-stock products; parent too generic)")
expect("GET", "/shop/hist/hist-noprice/regi/", 404, None, "(only a product without price: not purchasable)")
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
# Deleted category URLs (404 under the category base -> closest live parent, 301 by default)
# ------------------------------------------------------------------------------------------------
expect("GET", "/product-category/hist/hist-fotelek/torolt-alkat/", 301, "/product-category/hist/hist-fotelek/", "(deleted subcategory -> parent)", fragment="wcdpr-moved")
expect("GET", "/product-category/hist/hist-fotelek/t1/t2/", 301, "/product-category/hist/hist-fotelek/", "(2 missing levels)")
expect("GET", "/product-category/hist/t1/t2/t3/t4/", 404, None, "(4 missing levels: too speculative)")
expect("GET", "/product-category/hist/torolt-kat/", 301, "/product-category/hist/", "(deleted 2nd-level category -> top level, min depth 1)")
expect("GET", "/product-category/hist/hist-oos/torolt/", 301, "/product-category/hist/", "(parent without purchasable products is skipped)")
expect("GET", "/product-category/hist/hist-szekek/hist-kira/torolt/", 301, "/product-category/hist/hist-szekek/", "(same slug in another branch is not a match)")
expect("GET", "/product-category/nincs-ilyen-fokat/", 404, None, "(unknown top-level category)")
expect("GET", "/product-category/hist/hist-oos/", 200, None, "(existing category without purchasable products is never redirected)")
expect("GET", "/product-category/hist/hist-fotelek/hist-kira/", 200, None, "(live category untouched)")
expect("GET", "/product-category/hist/torolt-kat/page/2/", 404, None, "(pagination of a deleted category)")
st, loc, _, _ = raw("GET", "/product-category/hist/torolt-kat/feed/")
check("feeds of deleted categories are never redirected", st not in (301, 302), f"{st} {loc}")
expect("POST", "/product-category/hist/torolt-kat/", 404, None, "(POST)")
expect("HEAD", "/product-category/hist/hist-fotelek/torolt-alkat/", 301, "/product-category/hist/hist-fotelek/")
st, loc, cc, _ = raw("GET", "/product-category/hist/torolt-kat/?gclid=K1&utm_source=fb&add-to-cart=5&redirect_to=x")
check("deleted category: click IDs kept, unsafe parameters dropped, never cached", st == 301 and "gclid=K1" in loc and "utm_source=fb" in loc and "add-to-cart" not in loc and "redirect_to" not in loc and "no-store" in cc, (st, loc, cc))
st, loc, cc, _ = raw("GET", "/product-category/hist/torolt-kat-cc/")
check("deleted category 301 without parameters: private, short browser cache only", st == 301 and "private" in cc and "max-age=3600" in cc and "no-store" not in cc, (st, cc))
check("deleted category unresolved URL is reported", sql(f"SELECT path FROM {STATS} WHERE kind = 'unresolved' AND path LIKE 'product-category/hist/t1/%'"))

# Self-healing: the redirect only exists while the URL is a 404
expect("GET", "/product-category/hist/hist-szekek/ujra-kat/", 301, "/product-category/hist/hist-szekek/", "(before the category is re-created)")
cat("Újra", "ujra-kat", "hist-szekek")
expect("GET", "/product-category/hist/hist-szekek/ujra-kat/", 200, None, "(re-created, still empty category is served again)")
wp_eval('wp_delete_term(get_term_by("slug", "ujra-kat", "product_cat")->term_id, "product_cat");')
expect("GET", "/product-category/hist/hist-szekek/ujra-kat/", 301, "/product-category/hist/hist-szekek/", "(deleted again: redirect again)")

# Settings and switches (independent of the product heuristic)
settings(heuristic=0)
expect("GET", "/product-category/hist/hist-fotelek/torolt-h0/", 301, "/product-category/hist/hist-fotelek/", "(product heuristic off: categories still redirected)")
settings(category_status=302)
expect("GET", "/product-category/hist/hist-fotelek/torolt-302/", 302, "/product-category/hist/hist-fotelek/", "(category status set to 302)")
settings(category_min_depth=2)
expect("GET", "/product-category/hist/torolt-md2/", 404, None, "(below the configured minimum depth)")
expect("GET", "/product-category/hist/hist-fotelek/torolt-md2/", 301, "/product-category/hist/hist-fotelek/", "(at the configured minimum depth)")
settings(category=0)
expect("GET", "/product-category/hist/hist-fotelek/torolt-off/", 404, None, "(category redirects switched off in settings)")
expect("GET", "/shop/hist/hist-fotelek/regi-cat-off/", 302, "/product-category/hist/hist-fotelek/", "(product heuristic unaffected)")
settings()
flag("category-off", True)
expect("GET", "/product-category/hist/hist-fotelek/torolt-filter/", 404, None, "(category redirects switched off by filter)")
flag("category-off", False)

# An administrator entry for a category URL wins over the automatic rule
save_redirect(source="/product-category/hist/kezi-kat-forras/", target="/product-category/hist/hist-szekek/", status="302")
expect("GET", "/product-category/hist/kezi-kat-forras/", 302, "/product-category/hist/hist-szekek/", "(administrator entry for a category URL)", fragment="")

check("deleted-category redirects are counted", int((sql(f"SELECT SUM(hits) AS n FROM {STATS} WHERE kind = 'day_category'") or [{}])[0].get("n") or 0) >= 10)
html = admin.admin_html("page=wc-deleted-product-urls", "wcdpr-health")
check("overview shows the category rule and its counter", "Törölt kategóriák</td><td>Bekapcsolva (301, min. mélység 1)" in html and re.search(r"<td>Törölt kategória</td><td>[1-9]", html))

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

settings(params="gclid,add-to-cart,redirect_to,wp_*,a*,token,utm_*")
saved = json.loads(wp("option", "get", "wcdpr_settings", "--format=json"))["params"]
check("denied parameters cannot be allowed in the settings", saved == "gclid,a*,utm_*", saved)
loc = raw("GET", "/shop/hist/hist-fotelek/regi-deny/?gclid=1&add-to-cart=5&action=x&auth=1&utm_source=x")[1]
check("hard denylist wins over a broad allowlist entry (a*)", "gclid=1" in loc and "utm_source=x" in loc and not re.search(r"[?&](add-to-cart|action|auth)=", loc), loc)
settings()

# Destination cache invalidation (availability changes)
gen1 = wp("option", "get", "wcdpr_cache_version")
expect("GET", "/shop/hist/hist-oos/regi-cache/", 404, None, "(before restock)")
wp_eval(f'wc_update_product_stock_status({ids["ho-a"]}, "instock");')
gen2 = wp("option", "get", "wcdpr_cache_version")
check("cache generation is a fresh unique token after a change", gen1 != gen2 and re.fullmatch(r"[0-9a-f-]{36}", gen2), (gen1, gen2))
expect("GET", "/shop/hist/hist-oos/regi-cache/", 302, "/product-category/hist/hist-oos/", "(after restock: cache invalidated)")
wp_eval(f'wc_update_product_stock_status({ids["ho-a"]}, "outofstock");')
expect("GET", "/shop/hist/hist-oos/regi-cache/", 404, None, "(out of stock again)")

# ------------------------------------------------------------------------------------------------
# Notice on the destination (fragment, no events, no history changes)
# ------------------------------------------------------------------------------------------------
st, html = Session().req("/product-category/hist/hist-fotelek/")
script = re.search(r'<script id="wcdpr-notice">(.*?)</script>', html, re.S)
check("notice script present on category pages", bool(script))
check("notice script fires no analytics / pixel events", script and not re.search(r"fbq\(|gtag\(|dataLayer|ga\(|ttq\.", script.group(1)))
check("notice script does not touch the history (no History Change page views)", script and not re.search(r"replaceState|pushState", script.group(1)))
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

row_action("hk-b", "disable")
expect("GET", "/shop/hist/hist-fotelek/hist-kira/hk-b/", 404, None, "(disabled entry: 404, no heuristic fallback)")
row_action("hk-b", "enable")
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

# Redirect graph: no chains in either direction, also when enabling; defensive runtime handling
save_redirect(source="/shop/hist/graph-a/", target="/shop/hist/graph-b/", status="301")
body = save_redirect(source="/shop/hist/graph-b/", target="/product-category/hist/hist-szekek/", status="301")
check("reverse chain refused (B is already the target of A)", registry_row("shop/hist/graph-a") and not registry_row("shop/hist/graph-b") and "Átirányítási láncot nem hozunk létre" in body)
save_redirect(source="/shop/hist/graph-e/", target="/product-category/hist/hist-szekek/", status="301", disabled="1")
save_redirect(source="/shop/hist/graph-d/", target="/shop/hist/graph-e/", status="301")
body = row_action("graph-e", "enable")
check("enabling an entry that would form a chain is refused", (registry_row("shop/hist/graph-e") or {}).get("enabled") == "0" and "Átirányítási láncot nem hozunk létre" in body)

save_redirect(source="/shop/hist/graph-x/", target="/shop/hist/hist-szekek/hr-a/", status="301")
expect("GET", "/shop/hist/graph-x/", 301, "/shop/hist/hist-szekek/hr-a/", "(replacement product)")
wp_eval(f'wp_trash_post({ids["hr-a"]});')
expect("GET", "/shop/hist/graph-x/", 301, "/product-category/hist/hist-szekek/", "(replacement trashed later: one redirect to its category)")
wp_eval('global $wpdb; foreach ([["shop/hist/loop-1", "/shop/hist/loop-2/"], ["shop/hist/loop-2", "/shop/hist/loop-1/"]] as [$p, $t]) { $wpdb->insert($wpdb->prefix . "wc_deleted_product_urls", ["path_hash" => md5($p), "path" => $p, "method" => "manual", "state" => "historical", "target" => $t, "status" => 301, "enabled" => 1, "updated" => current_time("mysql", true)]); }')
expect("GET", "/shop/hist/loop-1/", 404, None, "(loop created directly in the database: no redirect loop)")

# Deleted destination category: registry walks up (registry allows the top level)
wp_eval(f'$p = wc_get_product({ids["hd-x"]}); $p->delete(false); wc_get_product({ids["hd-x"]})->delete(true);')
expect("GET", "/shop/hist/hist-del/hd-x/", 301, "/product-category/hist/hist-del/", "(deleted product -> its category)")
wp_eval(f'wc_get_product({ids["hd-y"]})->delete(true); wp_delete_term(get_term_by("slug", "hist-del", "product_cat")->term_id, "product_cat");')
expect("GET", "/shop/hist/hist-del/hd-x/", 301, "/product-category/hist/", "(its category deleted -> parent)")

# Database error while checking destinations: never a guessed 301 / 410
flag("break-target", True)
expect("GET", "/shop/hist/hist-del/hd-x/", 404, None, "(product query fails: 404, not 410 / 301)")
expect("GET", "/shop/hist/hist-fotelek/regi-tfail/", 404, None, "(product query fails: no heuristic guess)")
flag("break-target", False)
expect("GET", "/shop/hist/hist-del/hd-x/", 301, "/product-category/hist/", "(error not cached: works again)")

# Failed deletion does not finalize the state
wp_eval(f'wp_trash_post({ids["hk-c"]});')
flag("block-delete", True)
wp_eval(f'wp_delete_post({ids["hk-c"]}, true);')
flag("block-delete", False)
check("failed permanent delete keeps the entry 'trashed'", (registry_row("shop/hist/hist-fotelek/hist-kira/hk-c") or {}).get("state") == "trashed" and wp("post", "get", str(ids["hk-c"]), "--field=post_status") == "trash")
wp_eval(f'wp_untrash_post({ids["hk-c"]}); wp_update_post(["ID" => {ids["hk-c"]}, "post_status" => "publish"]);')
check("restore + publish removes the automatic entry", registry_row("shop/hist/hist-fotelek/hist-kira/hk-c") is None)

# Unpublishing records the public URL captured before the change
wp_eval(f'wp_update_post(["ID" => {ids["hf-a"]}, "post_status" => "draft"]);')
expect("GET", "/shop/hist/hist-fotelek/hf-a/", 302, "/product-category/hist/hist-fotelek/", "(unpublished -> 302)", fragment="wcdpr-gone")

# Failed registry writes are reported
flag("break-write", True)
bw = product("BW A", "bw-a", ["hist-szekek"])
wp_eval(f"wp_trash_post({bw});")
flag("break-write", False)
html = admin.admin_html("page=wc-deleted-product-urls", "wcdpr-errors")
cell = re.search(r'id="wcdpr-errors">(.*?)</td>', html, re.S)
check("failed registry write is shown on the overview page", cell and "Nyilvántartás írása" in cell.group(1) and f"#{bw}" in cell.group(1), cell.group(1)[:200] if cell else None)
admin.post_admin({"action": "wcdpr_clear_errors", "_wpnonce": admin.form_nonce(html, "wcdpr_clear_errors")})
check("error list can be cleared", wp("option", "get", "wcdpr_errors", check_rc=False) == "")

# Registry unavailable: never fall back to a guess
flag("break-lookup", True)
expect("GET", "/shop/hist/hist-fotelek/hist-kira/hk-b/", 404, None, "(registry error: no guess overrides the admin entry)")
expect("GET", "/shop/hist/hist-fotelek/regi-dbfail/", 404, None, "(registry error: heuristic not used)")
flag("break-lookup", False)

# ------------------------------------------------------------------------------------------------
# Import jobs (unique IDs, batched Dry run and import, source confidence, locks)
# ------------------------------------------------------------------------------------------------
LABELS = {"new": "Új, felvehető", "upgrade": "Megerősítendő (bizonytalan → megerősített)", "live": "Élő termék (kihagyva)", "exists": "Már szerepel (kihagyva)",
          "manual": "Kézi átirányítás (érintetlen)", "external": "Más domain (elutasítva)", "invalid": "Érvénytelen (elutasítva)", "not_product": "Nem termék-URL (kihagyva)"}


def new_job(text, confidence="uncertain"):
    html = admin.admin_html("page=wc-deleted-product-urls&tab=import", "wcdpr_import_preview")
    status, body = admin.post_admin({"action": "wcdpr_import_preview", "_wpnonce": admin.form_nonce(html, "wcdpr_import_preview"), "urls": text, "confidence": confidence})
    m = re.search(r'data-job="([0-9a-f-]+)" data-nonce="([a-f0-9]+)"', body)
    return m.group(1), m.group(2)


def step(job, nonce, phase, session=None):
    return (session or admin).ajax({"action": "wcdpr_import_step", "nonce": nonce, "job": job, "phase": phase})


def run_phase(job, nonce, phase):
    r = {}
    for _ in range(100):
        r = step(job, nonce, phase)["data"]
        if r.get("busy"):
            time.sleep(0.5)
            continue
        if r.get("error") or r.get("done"):
            break
    return r


def job_counts(job):
    html = admin.admin_html(f"page=wc-deleted-product-urls&tab=import&job={job}", "wcdpr-import")
    found = dict(re.findall(r"<tr><td>([^<]+)</td><td>(\d+)</td></tr>", html))
    return {k: int(found.get(v, 0)) for k, v in LABELS.items()}, html


text = "\n".join([
    "http://localhost:8089/shop/hist/hist-fotelek/import-old-1/",
    "/shop/hist/hist-fotelek/hist-kira/import-old-2/",
    "http://localhost:8089/shop/hist/hist-fotelek/hist-kira/hk-a/",
    "https://external.example/shop/hist/x/",
    "/shop/hist/../etc/passwd",
    "http://localhost:8089/shop/hist/hist-fotelek/import-old-1/?utm_source=x",
    "id,link",
    '"1","http://localhost:8089/shop/hist/hist-szekek/import-old-3/"',
    "<item><g:link><![CDATA[http://localhost:8089/shop/hist/hist-desc/import-old-4/]]></g:link></item>",
    "http://localhost:8089/shop/hist/hist-fotelek/hist-kira/hk-b/",
])
before = registry_count()
job1, nonce = new_job(text)
flag("import-small", True)
r = step(job1, nonce, "classify")["data"]
flag("import-small", False)
check("Dry run runs in steps (interrupted after 1 URL)", r["processed"] == 1 and not r["done"], r)
r = run_phase(job1, nonce, "classify")
counts, html = job_counts(job1)
check("Dry run classifies URLs (duplicates merged)", r["done"] and r["total"] == 8 and counts == {"new": 4, "upgrade": 0, "live": 1, "exists": 0, "manual": 1, "external": 1, "invalid": 1, "not_product": 0}, (r, counts))
check("Dry run changes nothing", registry_count() == before)
check("uncertain source preview: closest category or 404", "/product-category/hist/hist-fotelek/" in html and ">410<" not in html)

flag("break-import", True)
r = step(job1, nonce, "import")["data"]
flag("break-import", False)
check("database failure during import is reported, nothing skipped", r["error"] and r["processed"] == 0 and registry_count() == before, r)
flag("import-small", True)
r1 = step(job1, nonce, "import")["data"]
flag("import-small", False)
check("interrupted import keeps its progress", r1["processed"] == 1 and not r1["done"], r1)
r2 = run_phase(job1, nonce, "import")
check("import resumes and finishes", r2["done"] and r2["added"] == 4 and registry_count() == before + 4, r2)
check("administrator entry untouched by the import", (registry_row("shop/hist/hist-fotelek/hist-kira/hk-b") or {}).get("target") == "/product-category/hist/hist-szekek/")
check("uncertain imports are stored as 'uncertain'", (registry_row("shop/hist/hist-fotelek/import-old-1") or {}).get("state") == "uncertain")
expect("GET", "/shop/hist/hist-fotelek/import-old-1/", 302, "/product-category/hist/hist-fotelek/", "(uncertain import -> 302, 'moved' notice)", fragment="wcdpr-moved")

job2, nonce2 = new_job(text, "confirmed")
run_phase(job2, nonce2, "classify")
counts, _ = job_counts(job2)
check("confirmed source upgrades the uncertain entries", counts["upgrade"] == 4 and counts["new"] == 0, counts)
r = run_phase(job2, nonce2, "import")
check("confirmation import", r["done"] and r["upgraded"] == 4 and r["added"] == 0, r)
expect("GET", "/shop/hist/hist-fotelek/import-old-1/", 301, "/product-category/hist/hist-fotelek/", "(confirmed historical URL -> 301)", fragment="wcdpr-gone")

job3, nonce3 = new_job(text, "confirmed")
run_phase(job3, nonce3, "classify")
counts, html = job_counts(job3)
check("re-import is idempotent (all known, nothing to import)", counts["exists"] == 4 and counts["new"] == 0 and counts["upgrade"] == 0 and re.search(r'id="wcdpr-import-run"\s+disabled', html), counts)

# Parallel jobs are isolated; parallel steps of one job never double-process (owner-token lock)
job_a, nonce_a = new_job("/shop/hist/hist-szekek/par-a1/\n/shop/hist/hist-szekek/par-a2/")
job_b, nonce_b = new_job("\n".join(f"/shop/hist/hist-szekek/par-b{i}/" for i in range(12)))
check("each Dry run gets its own job", job_a != job_b)
flag("import-small", True)
with concurrent.futures.ThreadPoolExecutor(4) as ex:
    list(ex.map(lambda _: [step(job_b, nonce_b, "classify") for _ in range(6)], range(4)))
flag("import-small", False)
run_phase(job_b, nonce_b, "classify")
run_phase(job_a, nonce_a, "classify")
ca, _ = job_counts(job_a)
cb, _ = job_counts(job_b)
check("parallel steps on one job: every URL counted exactly once", sum(cb.values()) == 12 and cb["new"] == 12, cb)
check("jobs do not overwrite each other", sum(ca.values()) == 2 and ca["new"] == 2, ca)

boundary = uuid.uuid4().hex
html = admin.admin_html("page=wc-deleted-product-urls&tab=import", "wcdpr_import_preview")
xml = '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><item><g:link>http://localhost:8089/shop/hist/hist-szekek/xml-old-5/</g:link><d>&x;</d></item></rss>'
body = "".join([
    f"--{boundary}\r\nContent-Disposition: form-data; name=\"action\"\r\n\r\nwcdpr_import_preview\r\n",
    f"--{boundary}\r\nContent-Disposition: form-data; name=\"_wpnonce\"\r\n\r\n{admin.form_nonce(html, 'wcdpr_import_preview')}\r\n",
    f"--{boundary}\r\nContent-Disposition: form-data; name=\"urls\"\r\n\r\n\r\n",
    f"--{boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"feed.xml\"\r\nContent-Type: text/xml\r\n\r\n{xml}\r\n--{boundary}--\r\n",
]).encode()
status, page = admin.req("/wp-admin/admin-post.php", raw_body=body, headers={"Content-Type": f"multipart/form-data; boundary={boundary}"})
m = re.search(r'data-job="([0-9a-f-]+)" data-nonce="([a-f0-9]+)"', page)
run_phase(m.group(1), m.group(2), "classify")
counts, html = job_counts(m.group(1))
check("XML file upload parsed as text (no entity expansion)", counts["new"] == 1 and "xml-old-5" in html and "root:" not in html, counts)

# ------------------------------------------------------------------------------------------------
# Unauthorized requests
# ------------------------------------------------------------------------------------------------
wp("user", "create", "vevo", "vevo@example.com", "--role=customer", "--user_pass=vevo", check_rc=False)
customer = Session()
customer.login("vevo", "vevo")
st, _ = customer.post_admin({"action": "wcdpr_save_settings", "heuristic_status": "301"})
st2, _ = admin.post_admin({"action": "wcdpr_save_settings", "heuristic_status": "301"})
check("settings change without nonce / without capability is rejected", st in (302, 403) and st2 == 403 and "301" != json.loads(wp("option", "get", "wcdpr_settings", "--format=json") or "{}").get("heuristic_status", "302"), (st, st2))
r = step(job_a, nonce_a, "import", customer)
check("import steps rejected for customers", r == -1 or (isinstance(r, dict) and r.get("status") in (400, 403)), str(r)[:80])

# ------------------------------------------------------------------------------------------------
# Statistics and bot traffic: atomic counters, bounded cost and storage
# ------------------------------------------------------------------------------------------------
for _ in range(6):
    raw("GET", "/shop/hist/hist-fotelek/nepszeru-regi-fotel/")
rows_before = registry_count()
t0 = time.time()


def hit(i):
    return raw("GET", f"/shop/hist/hist-fotelek/rnd-{i}-{uuid.uuid4().hex[:6]}/" if i % 2 else f"/shop/rnd-{i}-{uuid.uuid4().hex[:6]}/x-{i}/")[0]


with concurrent.futures.ThreadPoolExecutor(8) as ex:
    codes = list(ex.map(hit, range(300)))
elapsed = time.time() - t0
check("300 random URLs: products-like under a category redirect, the rest 404", codes.count(302) == 150 and codes.count(404) == 150, {c: codes.count(c) for c in set(codes)})
check("random traffic is fast (< 60 s for 300 requests)", elapsed < 60, f"{elapsed:.1f}s")
check("no registry growth from random traffic", registry_count() == rows_before)
per_url = sql(f"SELECT kind, COUNT(*) AS n FROM {STATS} WHERE kind IN ('redirected', 'unresolved') GROUP BY kind")
check("per-URL statistics stay bounded (test limit 100)", sum(int(x["n"]) for x in per_url) <= 100, per_url)
daily = sql(f"SELECT SUM(hits) AS n FROM {STATS} WHERE kind = 'day_heuristic'")
check("parallel hits are all counted (atomic daily counter)", int(daily[0]["n"] or 0) >= 155, daily)
html = admin.admin_html("page=wc-deleted-product-urls", "wcdpr-redirected")
top = re.search(r'id="wcdpr-redirected">.*?<tbody>\s*<tr><td><code>([^<]+)</code></td><td>(\d+)', html, re.S)
check("most requested old product URL report (frequent URL survives pruning)", top and top.group(1) == "/shop/hist/hist-fotelek/nepszeru-regi-fotel/" and int(top.group(2)) == 6, top.groups() if top else None)
check("unresolved URL report", re.search(r'id="wcdpr-unresolved">.*?<code>/shop/rnd-', html, re.S))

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
for _ in range(40):
    if wp("option", "get", "wcdpr_backfill") == "done":
        break
    admin.req("/wp-admin/admin.php?page=wc-deleted-product-urls")
flag("backfill-slow", False)
check("concurrent back-fill requests never overlap (owner-token lock)", wp("option", "get", "e2e_bf_max") == "1", wp("option", "get", "e2e_bf_max"))
check("back-fill completes and records every trashed product once", wp("option", "get", "wcdpr_backfill") == "done" and all((registry_row(f"shop/hist/hist-fotelek/hist-kira/bf-{i}") or {}).get("state") == "trashed" for i in range(9)))
check("back-fill lock released", wp("option", "get", "wcdpr_backfill_lock", check_rc=False) == "")
check("a foreign token cannot release a lock", wp_eval('$t = wcdpr_lock_acquire("wcdpr_test_lock", 60); wcdpr_lock_release("wcdpr_test_lock", "foreign"); $held = false === wcdpr_lock_acquire("wcdpr_test_lock", 60); wcdpr_lock_release("wcdpr_test_lock", $t); echo $held && false !== wcdpr_lock_acquire("wcdpr_test_lock", 60) ? "ok" : "bad";') == "ok")

# ------------------------------------------------------------------------------------------------
# Unsupported permalink structure, then schema failures (destructive: last)
# ------------------------------------------------------------------------------------------------
wp_eval('$p = get_option("woocommerce_permalinks"); $p["product_base"] = "/product/"; update_option("woocommerce_permalinks", $p);')
wp("rewrite", "flush")
expect("GET", "/product/regi-termek/", 404, None, "(no category in product URLs: nothing invented)")
wp_eval('$p = get_option("woocommerce_permalinks"); $p["product_base"] = "/shop/%product_cat%/"; update_option("woocommerce_permalinks", $p);')
wp("rewrite", "flush")
expect("GET", "/shop/hist/hist-fotelek/hist-kira/hk-a/", 200, None, "(permalinks restored)")

wp_eval(f'global $wpdb; $wpdb->query("ALTER TABLE {TABLE} DROP INDEX method_state"); delete_option("wcdpr_db_version");')
flag("break-schema", True)
health = admin.admin_html("page=wc-deleted-product-urls", "wcdpr-health")
check("missing index detected: version not stored, health shows it", wp("option", "get", "wcdpr_db_version", check_rc=False) == "" and "method_state" in health)
flag("break-schema", False)
admin.admin_html("page=wc-deleted-product-urls", "wcdpr-health")
check("index repaired automatically once possible", wp("option", "get", "wcdpr_db_version") == "3" and any(r["Key_name"] == "method_state" for r in sql(f"SHOW INDEX FROM {TABLE}")))

flag("break-schema", True)
wp_eval('global $wpdb; $wpdb->query("DROP TABLE {$wpdb->prefix}wc_deleted_product_urls"); delete_option("wcdpr_db_version"); delete_option("wcdpr_install_error");')
health = admin.admin_html("page=wc-deleted-product-urls", "wcdpr-health")
check("failed schema install: version not stored, health shows the error", wp("option", "get", "wcdpr_db_version", check_rc=False) == "" and "HIBA" in health)
expect("GET", "/shop/hist/hist-fotelek/regi-noschema/", 404, None, "(registry unavailable: storefront keeps working)")
expect("GET", "/shop/hist/hist-fotelek/hist-kira/hk-a/", 200, None, "(live product during schema failure)")
flag("break-schema", False)
admin.admin_html("page=wc-deleted-product-urls", "wcdpr-health")
check("schema installs once the failure is gone", wp("option", "get", "wcdpr_db_version") == "3")

logs = subprocess.run(COMPOSE + ["logs", "wp"], capture_output=True, text=True).stdout
php_errors = [line for line in logs.splitlines() if re.search(r"PHP (Warning|Notice|Fatal|Deprecated|Parse)", line) and "mu-plugins" in line]
check("no PHP warnings/notices/errors from the snippets", not php_errors, php_errors[:3])

print("\n" + ("ALL PASS" if not failures else f"{len(failures)} FAILED: " + "; ".join(failures)), flush=True)
sys.exit(1 if failures else 0)
