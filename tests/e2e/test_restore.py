"""End-to-end tests for restore-trashed-out-of-stock-products: products that were published when they were
trashed come back published (slug, variations, stock status intact); trashed drafts stay in the Trash.
Runs after test_suite.py and test_redirect.py against the same disposable stack.
"""
import json
import re
import subprocess
import sys
import tempfile
import time

from e2e_lib import Session, check, failures, raw, wp, wp_eval

admin = Session()
admin.login()


def page_nonce(slug):
    for _ in range(6):
        status, html = admin.req(f"/wp-admin/admin.php?page={slug}")
        m = re.search(r"const nonce = '([a-z0-9]+)'", html)
        if m:
            js = re.findall(r"<script>\s*(\(\(\) => \{.*?\}\)\(\);)\s*</script>", html, re.S)
            return m.group(1), (js[0] if js else "")
        admin.login()
        time.sleep(2)
    return None, ""


def ajax(action, nonce, mode, **extra):
    return admin.ajax(dict(action=action, nonce=nonce, mode=mode, **extra))


def run_until_done(action, nonce, mode, **extra):
    total, last = 0, None
    for _ in range(500):
        res = ajax(action, nonce, mode, **extra)
        last = res.get("data", res)
        if last.get("busy"):
            time.sleep(1)
            continue
        total += last.get("changed", 0)
        if last.get("error") or last.get("done"):
            break
    return total, last


def status(pid):
    return wp("post", "get", str(pid), "--field=post_status")


def meta(pid, key):
    return wp_eval(f'echo (string) get_post_meta({pid}, "{key}", true);')


def tool_ids():
    return json.loads(wp_eval('echo wp_json_encode(array_map("intval", (array) get_option("wcpc_trashed_ids", [])));') or "[]")


# --- Fixtures --------------------------------------------------------------------------------------------
ids = json.loads(wp_eval(r'''
$cat = term_exists("restore-cat", "product_cat") ?: wp_insert_term("Restore Cat", "product_cat", ["slug" => "restore-cat"]);
$cat = (int) (is_array($cat) ? $cat["term_id"] : $cat);
$simple = function ($name, $slug, $status, $stock) use ($cat) {
    $p = new WC_Product_Simple();
    $p->set_name($name); $p->set_slug($slug); $p->set_status($status); $p->set_regular_price("1000");
    $p->set_stock_status($stock); $p->set_category_ids([$cat]); $p->set_sku(strtoupper($slug));
    return $p->save();
};
$a = $simple("Restore A (out of stock)", "restore-a-oos", "publish", "outofstock");
$b = $simple("Restore B (draft)", "restore-b-draft", "draft", "instock");
$d = $simple("Restore D (in stock, untouched)", "restore-d-instock", "publish", "instock");
$attr = new WC_Product_Attribute(); $attr->set_name("Szín"); $attr->set_options(["Kék", "Zöld"]); $attr->set_visible(true); $attr->set_variation(true);
$c = new WC_Product_Variable(); $c->set_name("Restore C (variable, out of stock)"); $c->set_slug("restore-c-var"); $c->set_status("publish");
$c->set_category_ids([$cat]); $c->set_attributes([$attr]); $c->set_sku("RESTORE-C-VAR"); $c_id = $c->save();
$vars = [];
foreach ([["Kék", "publish"], ["Zöld", "private"]] as [$color, $vstatus]) {
    $v = new WC_Product_Variation(); $v->set_parent_id($c_id); $v->set_attributes(["szin" => $color]);
    $v->set_regular_price("2000"); $v->set_stock_status("outofstock"); $v->set_status($vstatus); $vars[] = $v->save();
}
WC_Product_Variable::sync($c_id);
echo wp_json_encode(["a" => $a, "b" => $b, "c" => $c_id, "d" => $d, "v1" => $vars[0], "v2" => $vars[1]]);
'''))
check("fixtures created", all(ids.get(k) for k in ("a", "b", "c", "d", "v1", "v2")), str(ids))
check("variable product is out of stock after sync", meta(ids["c"], "_stock_status") == "outofstock")

# --- Yesterday's mistake: the cleanup tool trashes drafts AND published out-of-stock products ----------------
n_clean, _ = page_nonce("wc-product-cleanup")
ajax("wcpc_cleanup_products", n_clean, "dry")
moved, last = run_until_done("wcpc_cleanup_products", n_clean, "move")
check("cleanup tool moved products to the Trash", moved >= 3 and last.get("done"), str(last))
for key in ("a", "b", "c"):
    check(f"{key} is in the Trash", status(ids[key]) == "trash")
check("trashed product slug got the __trashed suffix", wp("post", "get", str(ids["a"]), "--field=post_name") == "restore-a-oos__trashed")
check("previous status recorded: publish (out of stock)", meta(ids["a"], "_wp_trash_meta_status") == "publish")
check("previous status recorded: draft", meta(ids["b"], "_wp_trash_meta_status") == "draft")
check("variations were trashed with the parent", status(ids["v1"]) == "trash" and status(ids["v2"]) == "trash")
check("D (in stock) untouched", status(ids["d"]) == "publish")

# A product trashed by hand (not by the tool): only the "all" scope restores it.
e = int(wp_eval(r'''
$p = new WC_Product_Simple(); $p->set_name("Restore E (trashed by hand)"); $p->set_slug("restore-e-manual"); $p->set_status("publish");
$p->set_regular_price("500"); $p->set_stock_status("outofstock"); $id = $p->save(); wp_trash_post($id); echo $id;
'''))
check("E trashed by hand", status(e) == "trash" and e not in tool_ids())

# --- The restore tool ----------------------------------------------------------------------------------------
nonce, js = page_nonce("wc-restore-trashed-products")
check("restore admin page renders with a nonce", bool(nonce))
with tempfile.NamedTemporaryFile("w", suffix=".js", delete=False) as fh:
    fh.write(js)
check("admin page script is valid JavaScript", subprocess.run(["node", "--check", fh.name], capture_output=True).returncode == 0)

stats = ajax("wcrt_restore_products", nonce, "stats")["data"]
check("stats: previously published and draft products counted", stats["prev_publish"] >= 3 and stats["prev_draft"] >= 1, json.dumps(stats))
check("stats: tool scope smaller than all scope", stats["scope_tool"] < stats["scope_all"], f"{stats['scope_tool']} / {stats['scope_all']}")

check("restore without a Dry run is refused", "Nincs érvényes jóváhagyás" in (ajax("wcrt_restore_products", nonce, "restore")["data"].get("error") or ""))

dry = ajax("wcrt_restore_products", nonce, "dry", scope="tool", hours="0")["data"]
sample_ids = [p["id"] for p in dry["sample"]]
check("Dry run (tool scope) selects A and C", ids["a"] in sample_ids and ids["c"] in sample_ids, str(sample_ids))
check("Dry run never selects the draft or the hand-trashed product", ids["b"] not in sample_ids and e not in sample_ids)
check("Dry run changes nothing", status(ids["a"]) == "trash")

# Busy: another maintenance batch holds the shared lock.
wp_eval('global $wpdb; $wpdb->insert($wpdb->options, ["option_name" => "wc_maintenance_lock", "option_value" => (time() + 60) . "|other-owner", "autoload" => "no"]);')
check("a held maintenance lock answers busy", ajax("wcrt_restore_products", nonce, "restore")["data"].get("busy") is True)
wp_eval('delete_option("wc_maintenance_lock");')

restored, last = run_until_done("wcrt_restore_products", nonce, "restore")
check("restore finished without error", last.get("done") and not last.get("error"), str(last))
check("A restored as published (not draft)", status(ids["a"]) == "publish")
check("A got its original slug back", wp("post", "get", str(ids["a"]), "--field=post_name") == "restore-a-oos")
check("A is still out of stock", meta(ids["a"], "_stock_status") == "outofstock")
check("A trash bookkeeping removed", meta(ids["a"], "_wp_trash_meta_status") == "")
check("C restored as published", status(ids["c"]) == "publish")
check("C variations restored to their previous statuses", status(ids["v1"]) == "publish" and status(ids["v2"]) == "private", f"{status(ids['v1'])} {status(ids['v2'])}")
check("B (draft) stays in the Trash", status(ids["b"]) == "trash")
check("E (trashed by hand) stays in the Trash with the tool scope", status(e) == "trash")
check("D untouched", status(ids["d"]) == "publish")
check("restored products leave the cleanup tool's Trash list", ids["a"] not in tool_ids() and ids["c"] not in tool_ids() and ids["b"] in tool_ids())
st, loc, _, _ = raw("GET", "/shop/restore-cat/restore-a-oos/")
check("restored product page is reachable again", st == 200, f"{st} {loc}")

again = ajax("wcrt_restore_products", nonce, "restore")["data"]
check("a second run of the same snapshot does nothing", again.get("done") and again.get("changed") == 0)

# A product restored by hand (as draft) between Dry run and restore is skipped, not republished.
dry_all = ajax("wcrt_restore_products", nonce, "dry", scope="all", hours="24")["data"]
check("all scope (last 24 h) selects the hand-trashed product", e in [p["id"] for p in dry_all["sample"]])
f = int(wp_eval(r'''
$p = new WC_Product_Simple(); $p->set_name("Restore F"); $p->set_status("publish"); $p->set_regular_price("1"); $p->set_stock_status("outofstock");
$id = $p->save(); wp_trash_post($id); echo $id;
'''))
ajax("wcrt_restore_products", nonce, "dry", scope="all", hours="24")
wp_eval(f"wp_untrash_post({f});")  # a manual restore between Dry run and restore
f_status_after_manual = status(f)
print("INFO manual wp_untrash_post() of a published product gave status:", f_status_after_manual, flush=True)
_, last = run_until_done("wcrt_restore_products", nonce, "restore")
check("all scope restore finished", last.get("done") and not last.get("error"), str(last))
check("E restored as published", status(e) == "publish")
check("F restored by hand meanwhile: skipped by the tool (keeps whatever status the manual restore gave it)", status(f) == f_status_after_manual, f"{f_status_after_manual} -> {status(f)}")
check("B (draft) still in the Trash after the all-scope run", status(ids["b"]) == "trash")

print(f"\n{len(failures)} failure(s)" if failures else "\nAll restore tests passed")
sys.exit(1 if failures else 0)
