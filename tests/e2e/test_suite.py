"""End-to-end tests for the snippets, against the disposable stack started by run.sh.

Exercises the real admin AJAX endpoints (login cookie + nonce), the redirect registry over HTTP,
and the database state through WP-CLI inside the WordPress container.
"""
import http.client
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

HOST, PORT = "127.0.0.1", 8089
SITE = f"localhost:{PORT}"
BASE = f"http://{HOST}:{PORT}"
COMPOSE = ["docker", "compose", "-f", os.path.join(os.path.dirname(os.path.abspath(__file__)), "docker-compose.yml")]
OUT = os.environ.get("E2E_OUT", "/tmp")

failures = []


def check(label, cond, extra=""):
    print(("PASS " if cond else "FAIL ") + label + (f"  [{extra}]" if extra else ""), flush=True)
    if not cond:
        failures.append(label)


def wp(*args):
    cmd = COMPOSE + ["exec", "-T", "-u", "www-data", "-e", "WP_CLI_CACHE_DIR=/tmp/wpcli", "wp", "wp", *args]
    return subprocess.run(cmd, capture_output=True, text=True).stdout.strip()


def flag(name, on):
    path = f"/var/www/html/wp-content/e2e-{name}.flag"
    action = ["touch", path] if on else ["rm", "-f", path]
    subprocess.run(COMPOSE + ["exec", "-T", "-u", "www-data", "wp", *action], check=True)


def wp_eval(code):
    return wp("eval", code, "--user=admin")


# --- HTTP ---------------------------------------------------------------------------------------
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
jar.set_cookie(http.cookiejar.Cookie(0, "wordpress_test_cookie", "WP Cookie check", None, False, HOST, True, False, "/", True, False, None, False, None, None, {}))


def http_req(path, data=None):
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    r = urllib.request.Request(BASE + path, data=body, headers={"Host": SITE})
    try:
        with opener.open(r, timeout=200) as resp:
            return resp.status, resp.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace")


def login():
    http_req("/wp-login.php", {"log": "admin", "pwd": "admin", "wp-submit": "Log In", "testcookie": "1", "redirect_to": BASE + "/wp-admin/"})


def admin_page(slug):
    for _ in range(6):
        status, html = http_req(f"/wp-admin/admin.php?page={slug}")
        m = re.search(r"const nonce = '([a-z0-9]+)'", html)
        if m or slug == "wc-deleted-product-urls":
            js = re.findall(r"<script>\s*(\(\(\) => \{.*?\}\)\(\);)\s*</script>", html, re.S)
            return status, (m.group(1) if m else None), (js[0] if js else ""), html
        login()
        time.sleep(2)
    return status, None, "", html


def ajax(action, nonce, mode, **extra):
    status, body = http_req("/wp-admin/admin-ajax.php", dict(action=action, nonce=nonce, mode=mode, **extra))
    try:
        return json.loads(body)
    except ValueError:
        return {"raw": body[:300], "status": status}


def run_until_done(action, nonce, mode, **extra):
    """Loops a batch endpoint like the admin page does; returns (sum_changed, batches, last)."""
    total, batches, last = 0, [], None
    for _ in range(500):
        res = ajax(action, nonce, mode, **extra)
        last = res.get("data", res)
        if last.get("busy"):
            time.sleep(1)
            continue
        total += last.get("changed", 0)
        batches.append(last.get("changed", 0))
        if last.get("error") or last.get("done"):
            break
    return total, batches, last


def raw(method, path):
    conn = http.client.HTTPConnection(HOST, PORT, timeout=60)
    conn.request(method, path, headers={"Host": SITE})
    resp = conn.getresponse()
    resp.read()
    loc = (resp.getheader("Location") or "").replace(f"http://{SITE}", "").split("#")[0]
    return resp.status, loc, resp.getheader("Cache-Control") or ""


def expect(method, path, status, location=None, label=""):
    st, loc, cc = raw(method, path)
    ok = st == status and (location is None or loc == location)
    check(f"{method} {path} -> {status} {location or ''} {label}".strip(), ok, f"got {st} {loc}")
    return st, loc, cc


def registry(sql_where="1=1"):
    code = ('global $wpdb; foreach ($wpdb->get_results("SELECT path, state FROM {$wpdb->prefix}wc_deleted_product_urls WHERE '
            + sql_where + '") as $r) { echo $r->path . "\\t" . $r->state . "\\n"; }')
    out = wp("eval", code)
    return [line.split("\t") for line in out.splitlines() if line.strip()]


ids = json.loads(wp("option", "get", "e2e_ids", "--format=json"))
login()
flag("heuristic-off", True)  # This suite checks the registry alone; test_redirect.py covers the heuristic.

# Admin pages, nonces and JS syntax -----------------------------------------------------------
st_p, n_p, js_p, _ = admin_page("wc-product-cleanup")
st_c, n_c, js_c, _ = admin_page("wc-empty-categories")
check("admin pages load with nonces", st_p == 200 and st_c == 200 and n_p and n_c, f"{st_p}/{st_c}")
for name, js in (("product", js_p), ("category", js_c)):
    path = os.path.join(OUT, f"e2e-{name}.js")
    with open(path, "w") as fh:
        fh.write(js)
    ok = subprocess.run(["node", "--check", path], capture_output=True).returncode == 0
    check(f"{name} admin JS parses (node --check)", ok)

# Registry back-fill (product trashed before the redirect snippet was active) ---------------------
admin_page("wc-deleted-product-urls")
check("back-fill recorded the previously trashed product", ["shop/butor/fotelek/kira/regi-kuka", "trashed"] in registry())

# Category scan before any product cleanup ------------------------------------------------------
d = ajax("wcec_empty_categories", n_c, "stats")["data"]
s = d["stats"]
print("category stats #1:", s, flush=True)
check("deletable = 2 (ures1, ures1-gyerek)", s["deletable"] == 2)
check("references protect 7 (menu item, menu custom link, page link, shortcode, block, Elementor, widget)", s["referenced"] == 7, s["referenced"])
check("manual protection (term meta)", s["protected"] == 1)
check("stale WooCommerce meta protected", s["stale"] == 1)
check("draft/private-only protected", s["draft_only"] == 2)
check("parents with protected descendants", s["parents"] == 4, s["parents"])

# Product cleanup: snapshot, lock ownership, time budget -----------------------------------------
p = ajax("wcpc_cleanup_products", n_p, "dry")["data"]
print("product dry:", {k: v for k, v in p.items() if k != "snapshot"}, p["snapshot"], flush=True)
check("dry run: 4 drafts + 28 out-of-stock approved", p["draft"] == 4 and p["outofstock"] == 28 and p["snapshot"]["move_total"] == 32)

wp_eval(f'wc_update_product_stock_status({ids["gyerek-t"]}, "outofstock");')  # became eligible AFTER approval

wp("eval", 'global $wpdb; $wpdb->insert($wpdb->options, ["option_name" => "wc_maintenance_lock", "option_value" => (time() + 300) . "|foreign-token", "autoload" => "no"]);')
r = ajax("wcpc_cleanup_products", n_p, "move")["data"]
check("held maintenance lock -> product batch reports busy", r.get("busy") is True, r)
wp_eval('wc_maint_lock_release("someone-else");')
check("a foreign token cannot release the lock", wp("option", "get", "wc_maintenance_lock").endswith("|foreign-token"))
r = ajax("wcec_empty_categories", n_c, "dry")
d = ajax("wcec_empty_categories", n_c, "delete")["data"]
check("shared lock also blocks the category cleanup", d.get("busy") is True, d)
wp("option", "delete", "wc_maintenance_lock")

flag("slow", True)
r = ajax("wcpc_cleanup_products", n_p, "move")["data"]
flag("slow", False)
check("time budget stops a slow batch early (<= 4 of 50)", 1 <= r["changed"] <= 4 and r["processed"] == r["changed"] and not r["done"], r)
moved, batches, last = run_until_done("wcpc_cleanup_products", n_p, "move")
moved += r["changed"]
check("move finishes the approved snapshot exactly (32)", moved == 32 and last["done"] and last["processed"] == 32, f"{moved} {last}")
check("product that became eligible after the Dry run is untouched", wp("post", "get", str(ids["gyerek-t"]), "--field=post_status") == "publish")
check("private and backorder products kept", all(wp("post", "get", str(ids[k]), "--field=post_status") in ("private", "publish") for k in ("privat-p", "bo1", "bo2")))
check("lock released after batches", wp("option", "get", "wc_maintenance_lock") == "")
stats = ajax("wcpc_cleanup_products", n_p, "stats")["data"]
check("server-side progress kept in the snapshot", stats["snapshot"]["move_pos"] == 32 and stats["trash_tool"] == 32 and stats["trash"] == 33, stats["snapshot"])

recorded = [r for r in registry("state = 'trashed'")]
check("registry: 28 published products recorded on trash (+1 back-filled), drafts not recorded", len(recorded) == 29, len(recorded))

# Redirects while products are in the Trash (temporary) ------------------------------------------
st, loc, cc = expect("GET", "/shop/butor/fotelek/solter/solter-oos/", 302, "/product-category/butor/fotelek/", "(category empty -> parent)")
check("302 is not cacheable", "no-store" in cc, cc)
expect("GET", "/shop/butor/szekek/hajlitott-fa-etkezoszekek/bent-szek-dio-fekete/", 302, "/product-category/butor/szekek/", "(only hidden out-of-stock left)")
expect("GET", "/shop/butor/tomeg/tomeg-1/", 302, "/product-category/butor/")
expect("GET", "/shop/butor/fotelek/kira/regi-kuka/", 302, "/product-category/butor/fotelek/kira/", "(back-filled)")
expect("GET", "/shop/butor/fotelek/solter/solter-oos/?utm_source=fb&gclid=X1&add-to-cart=5&foo=bar", 302, "/product-category/butor/fotelek/?utm_source=fb&gclid=X1", "(marketing params only)")
expect("POST", "/shop/butor/fotelek/solter/solter-oos/", 404)
expect("GET", "/shop/butor/fotelek/sosem-letezett/", 404, None, "(unknown URL stays 404)")
flag("heuristic-off", False)
expect("GET", "/shop/butor/fotelek/sosem-letezett/", 302, "/product-category/butor/fotelek/", "(historical heuristic, 302 by default)")
flag("heuristic-off", True)

# Empty trash: tool-only scope, then whole trash -------------------------------------------------
p = ajax("wcpc_cleanup_products", n_p, "dry")["data"]
check("new Dry run approves 32 tool-trashed / 33 total", p["snapshot"]["empty_tool"] == 32 and p["snapshot"]["empty_all"] == 33, p["snapshot"])
gone, batches, last = run_until_done("wcpc_cleanup_products", n_p, "empty", scope="tool")
check("empty (tool scope) deletes exactly the 32 tool-trashed products", gone == 32 and last["done"], f"{gone} {batches}")
check("product trashed by someone else is kept", wp("post", "get", str(ids["regi"]), "--field=post_status") == "trash")
check("registry: permanently deleted -> state 'deleted'", len(registry("state = 'deleted'")) == 28)
st, loc, cc = expect("GET", "/shop/butor/fotelek/solter/solter-oos/", 301, "/product-category/butor/fotelek/", "(deleted -> permanent)")
check("301 cache policy private, 1 h", "private, max-age=3600" in cc, cc)
expect("HEAD", "/shop/butor/fotelek/solter/solter-oos/", 301, "/product-category/butor/fotelek/")
p = ajax("wcpc_cleanup_products", n_p, "dry")["data"]
gone, batches, last = run_until_done("wcpc_cleanup_products", n_p, "empty", scope="all")
check("empty (all scope) deletes the remaining trashed product", gone == 1 and wp("post", "list", "--post_type=product", "--post_status=trash", "--format=count") == "0")

# Category cleanup after products are gone --------------------------------------------------------
wp_eval(f'$p = wc_get_product({ids["kifuto"]}); $p->delete(false); wc_get_product({ids["kifuto"]})->delete(true);')
d = ajax("wcec_empty_categories", n_c, "dry")["data"]
dele = {x["slug"] for x in d["deletable"]}
print("category dry #2:", d["stats"], sorted(dele), flush=True)
expected = {"ures1", "ures1-gyerek", "solter", "vazlatos", "tomeg", "hajlitott-fa-etkezoszekek", "kifuto", "kifuto-al"}
check("approved deletable categories", dele == expected, sorted(dele ^ expected))
depth = [x["depth"] for x in d["deletable"]]
check("deepest first", depth == sorted(depth, reverse=True))
wp("term", "create", "product_cat", "Új üres", "--slug=uj-ures")

before = set(wp("term", "list", "product_cat", "--field=slug").split())
flag("break-usage", True)
r = ajax("wcec_empty_categories", n_c, "delete")["data"]
flag("break-usage", False)
check("database error -> stops, honest message, nothing deleted", r["error"] and "0 kategória törlődött" in r["error"] and set(wp("term", "list", "product_cat", "--field=slug").split()) == before, (r.get("error") or "")[:120])
check("lock released after the error", wp("option", "get", "wc_maintenance_lock") == "")

deleted, batches, last = run_until_done("wcec_empty_categories", n_c, "delete")
after = set(wp("term", "list", "product_cat", "--field=slug").split())
check("deleted exactly the approved 8 categories", before - after == expected and deleted == 8, sorted(before - after))
check("category created after the Dry run is untouched", "uj-ures" in after)
check("referenced / manual / default categories kept", {"menu-ures", "link-menu", "oldal-link", "shortcode-ref", "block-ref", "elementor-ref", "widget-ref", "kezi-vedett", "uncategorized"} <= after)

# Redirects after their categories were deleted (regression of the strict-path version) ---------
expect("GET", "/shop/butor/fotelek/solter/solter-oos/", 301, "/product-category/butor/fotelek/", "(solter deleted -> fotelek)")
expect("GET", "/shop/butor/szekek/hajlitott-fa-etkezoszekek/bent-szek-dio-bezs/", 301, "/product-category/butor/szekek/", "(hajlitott deleted -> szekek)")
expect("GET", "/shop/butor/tomeg/tomeg-7/", 301, "/product-category/butor/", "(tomeg deleted -> butor)")
expect("GET", "/kifuto/kifuto-al/kifuto-termek/", 404, None, "(not the product base)")
expect("GET", "/shop/kifuto/kifuto-al/kifuto-termek/", 410, None, "(deleted, no category left -> 410)")

# Unpublish / restore lifecycle -------------------------------------------------------------------
wp_eval(f'wp_trash_post({ids["jazz-old"]});')
expect("GET", "/shop/butor/ulogarnitura/jazz-%C2%A2/jazz-regi-kanape/", 302, "/product-category/butor/ulogarnitura/jazz-%c2%a2/", "(special-character slug)")
wp_eval(f'wp_update_post(["ID" => {ids["leon"]}, "post_status" => "draft"]);')
expect("GET", "/shop/butor/fotelek/leon-forgofotel/", 302, "/product-category/butor/fotelek/", "(unpublished)")
wp_eval(f'wp_update_post(["ID" => {ids["leon"]}, "post_status" => "publish"]);')
expect("GET", "/shop/butor/fotelek/leon-forgofotel/", 200, None, "(republished)")
check("republished product removed from the registry", not registry(f"product_id = {ids['leon']}"))
wp_eval(f'wp_trash_post({ids["kira-zold"]});')
expect("GET", "/shop/butor/fotelek/kira/kira-fotel-zold/", 302, "/product-category/butor/fotelek/kira/", "(trashed)")
wp_eval(f'wp_untrash_post({ids["kira-zold"]}); wp_update_post(["ID" => {ids["kira-zold"]}, "post_status" => "publish"]);')
expect("GET", "/shop/butor/fotelek/kira/kira-fotel-zold/", 200, None, "(restored)")

# Untouched behaviour -------------------------------------------------------------------------------
expect("GET", "/shop/butor/fotelek/kira/kira-a/", 200, None, "(live product)")
expect("GET", "/shop/butor/szekek/kira-a/", 301, "/shop/butor/fotelek/kira/kira-a/", "(WordPress canonical)")
expect("GET", "/shop/page/99/", 404)
expect("GET", "/nincs-ilyen-oldal/", 404)

# Protection checkbox on the category edit screen -------------------------------------------------
tid = wp("term", "get", "product_cat", "uj-ures", "--by=slug", "--field=term_id")
wp_eval(f'$_POST["wcec_protect_nonce"] = wp_create_nonce("wcec_protect"); $_POST["wcec_protected"] = "yes"; do_action("edited_product_cat", {tid}, 0);')
check("checkbox saves the protection", wp("term", "meta", "get", tid, "_wc_cleanup_protected") == "yes")
wp_eval(f'$_POST["wcec_protect_nonce"] = wp_create_nonce("wcec_protect"); unset($_POST["wcec_protected"]); do_action("edited_product_cat", {tid}, 0);')
check("unchecking removes it", wp("term", "meta", "get", tid, "_wc_cleanup_protected") == "")
wp_eval(f'$_POST["wcec_protect_nonce"] = "bad"; $_POST["wcec_protected"] = "yes"; do_action("edited_product_cat", {tid}, 0);')
check("invalid nonce is ignored", wp("term", "meta", "get", tid, "_wc_cleanup_protected") == "")

st, _, _, html = admin_page("wc-deleted-product-urls")
check("registry overview page renders", st == 200 and "Törölt termék-URL-ek" in html)
check("bad nonce rejected", ajax("wcec_empty_categories", "bad", "stats") == -1)

logs = subprocess.run(COMPOSE + ["logs", "wp"], capture_output=True, text=True).stdout
php_errors = [l for l in logs.splitlines() if re.search(r"PHP (Warning|Notice|Fatal|Deprecated|Parse)", l) and "mu-plugins" in l]
check("no PHP warnings/notices/errors from the snippets", not php_errors, php_errors[:3])

flag("heuristic-off", False)
print("\n" + ("ALL PASS" if not failures else f"{len(failures)} FAILED: " + "; ".join(failures)), flush=True)
sys.exit(1 if failures else 0)
