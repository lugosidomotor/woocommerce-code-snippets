"""End-to-end tests: clean-draft-and-out-of-stock-products skips the page-cache purges while emptying the Trash.

Uses the WP Rocket / Cloudflare plugin doubles of test-fake-purgers.php. Emptying the Trash must call none of
them (a trashed product is on no public page), moving products to the Trash must still purge, the purges are
attached again after the batch, and the wcpc_skip_cache_purge_on_empty filter turns the behaviour off.
Runs last, against the same disposable stack.
"""
import json
import re
import sys
import time

from e2e_lib import Session, check, failures, flag, wp, wp_eval

admin = Session()
admin.login()


def page_nonce(slug):
    for _ in range(6):
        _, html = admin.req(f"/wp-admin/admin.php?page={slug}")
        m = re.search(r"const nonce = '([a-z0-9]+)'", html)
        if m:
            return m.group(1)
        admin.login()
        time.sleep(2)
    return None


def ajax(mode, **extra):
    return admin.ajax(dict(action="wcpc_cleanup_products", nonce=nonce, mode=mode, **extra)).get("data", {})


def purges():
    return json.loads(wp_eval('echo wp_json_encode((array) get_option("e2e_purges", []));') or "[]")


def exists(pid):
    return wp_eval(f"echo get_post({pid}) ? 1 : 0;") == "1"


# --- Fixtures: trashed simple products and a trashed variable product ------------------------------------
ids = json.loads(wp_eval(r'''
$simple = function ($name) {
    $p = new WC_Product_Simple(); $p->set_name($name); $p->set_status("publish"); $p->set_regular_price("100");
    $p->set_stock_status("outofstock"); $id = $p->save(); wp_trash_post($id); return $id;
};
$out = ["s1" => $simple("Purge S1"), "s2" => $simple("Purge S2")];
$attr = new WC_Product_Attribute(); $attr->set_name("Méret"); $attr->set_options(["S", "M"]); $attr->set_visible(true); $attr->set_variation(true);
$v = new WC_Product_Variable(); $v->set_name("Purge V"); $v->set_status("publish"); $v->set_attributes([$attr]); $vid = $v->save();
foreach (["S", "M"] as $size) {
    $var = new WC_Product_Variation(); $var->set_parent_id($vid); $var->set_attributes(["meret" => $size]); $var->set_regular_price("200"); $out["var_" . $size] = $var->save();
}
WC_Product_Variable::sync($vid); wp_trash_post($vid); $out["v"] = $vid;
echo wp_json_encode($out);
'''))
check("fixtures created and trashed", all(ids.values()) and wp("post", "get", str(ids["v"]), "--field=post_status") == "trash", str(ids))

flag("record-purges", True)

# --- Control: a normal permanent delete calls both doubles ---------------------------------------------
control = int(wp_eval(r'''
$p = new WC_Product_Simple(); $p->set_name("Purge control"); $p->set_status("publish"); $p->set_regular_price("1");
$id = $p->save(); wp_trash_post($id); delete_option("e2e_purges"); wc_get_product($id)->delete(true); echo $id;
'''))
log = purges()
check("control: a normal permanent delete calls the WP Rocket double", f"rocket:{control}" in log, str(log[:8]))
check("control: a normal permanent delete calls the Cloudflare double", f"cf:{control}" in log, str(log[:8]))

# --- Emptying the Trash through the tool: no purge --------------------------------------------------------
wp_eval('delete_option("e2e_purges");')
nonce = page_nonce("wc-product-cleanup")
check("cleanup admin page renders with a nonce", bool(nonce))
dry = ajax("dry")
check("Dry run approves the trashed products", dry["snapshot"]["empty_all"] >= 3, str(dry.get("snapshot")))

last, detached, speeds = None, 0, []
for _ in range(200):
    last = ajax("empty", scope="all")
    if last.get("busy"):
        time.sleep(1)
        continue
    detached = max(detached, last.get("purges_detached", 0))
    if last.get("ms_per_product") is not None:
        speeds.append(last["ms_per_product"])
    if last.get("error") or last.get("done"):
        break
check("emptying finished without error", last.get("done") and not last.get("error"), str(last))
check("fixture products and variations are deleted", not any(exists(pid) for pid in ids.values()))
log = purges()
deleted = {str(pid) for pid in ids.values()}
check("emptying called no WP Rocket / Cloudflare purge", not any(entry.split(":")[1] in deleted for entry in log), str(log[:8]))
check("the batch reports the detached purge callbacks (3: two WP Rocket hooks + Cloudflare)", detached == 3, str(detached))
check("the batch reports the time per deleted product", bool(speeds) and all(isinstance(s, int) and s >= 0 for s in speeds), str(speeds))

# --- Purges are attached again within the same request ------------------------------------------------------
same = json.loads(wp_eval(r'''
$p = new WC_Product_Simple(); $p->set_name("Purge reattach"); $p->set_status("publish"); $p->set_regular_price("1"); $id = $p->save(); wp_trash_post($id);
wcpc_create_snapshot();
$r = wcpc_process_batch("empty", "all");
$cf = false;
foreach ((array) ($GLOBALS["wp_filter"]["deleted_post"]->callbacks ?? []) as $cbs) {
    foreach ($cbs as $c) { if (is_array($c["function"]) && $c["function"][0] instanceof CF\WordPress\Hooks) { $cf = true; } }
}
echo wp_json_encode(["gone" => null === get_post($id), "detached" => $r["purges_detached"], "rocket_delete" => (bool) has_action("delete_post", "rocket_clean_post"), "rocket_clean" => (bool) has_action("clean_post_cache", "rocket_clean_post"), "cf" => $cf]);
'''))
check("in-process batch deleted the product with the purges detached", same["gone"] and same["detached"] == 3, str(same))
check("WP Rocket purges attached again after the batch", same["rocket_delete"] and same["rocket_clean"], str(same))
check("Cloudflare purge attached again after the batch", same["cf"], str(same))

# --- The filter keeps the purges ------------------------------------------------------------------------------
kept = json.loads(wp_eval(r'''
add_filter("wcpc_skip_cache_purge_on_empty", "__return_false");
$p = new WC_Product_Simple(); $p->set_name("Purge kept"); $p->set_status("publish"); $p->set_regular_price("1"); $id = $p->save(); wp_trash_post($id);
delete_option("e2e_purges"); wcpc_create_snapshot();
$r = wcpc_process_batch("empty", "all");
echo wp_json_encode(["id" => $id, "detached" => $r["purges_detached"], "log" => (array) get_option("e2e_purges", [])]);
'''))
check("filter off: nothing detached", kept["detached"] == 0, str(kept["detached"]))
check("filter off: the delete purges as before", f"rocket:{kept['id']}" in kept["log"] and f"cf:{kept['id']}" in kept["log"], str(kept["log"][:8]))

# --- Moving to the Trash still purges (those pages change) ---------------------------------------------------
moved = int(wp_eval(r'''
$p = new WC_Product_Simple(); $p->set_name("Purge move"); $p->set_status("publish"); $p->set_regular_price("1"); $p->set_stock_status("outofstock"); echo $p->save();
'''))
wp_eval('delete_option("e2e_purges");')
ajax("dry")
for _ in range(200):
    last = ajax("move")
    if last.get("busy"):
        time.sleep(1)
        continue
    if last.get("error") or last.get("done"):
        break
check("move finished", last.get("done") and not last.get("error"), str(last))
check("moved product is in the Trash", wp("post", "get", str(moved), "--field=post_status") == "trash")
check("moving to the Trash keeps the WP Rocket purge", f"rocket:{moved}" in purges(), str(purges()[:8]))
check("moving reports no detached purges", last.get("purges_detached") == 0, str(last.get("purges_detached")))

flag("record-purges", False)
wp_eval('delete_option("e2e_purges");')

print(f"\n{len(failures)} failure(s)" if failures else "\nAll purge tests passed")
sys.exit(1 if failures else 0)
