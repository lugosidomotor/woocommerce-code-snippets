"""End-to-end tests for replace-text-in-yoast-seo-fields, with Yoast SEO active.

A Dry run finds exactly the hand-written Yoast fields that contain the text as a whole, case-sensitive word
(posts, pages, products, drafts; terms; templates) and changes nothing; the replace writes only the approved old
values (a field edited after the Dry run is skipped), rebuilds Yoast's indexables, and the front end shows the
new title. Runs last, after Yoast SEO has been activated by run.sh.
"""
import json
import re
import subprocess
import sys
import tempfile
import time

from e2e_lib import Session, check, failures, flag, wp, wp_eval

admin = Session()
admin.login()


def page():
    for _ in range(6):
        _, html = admin.req("/wp-admin/tools.php?page=wc-yoast-text-replace")
        m = re.search(r"const nonce = '([a-z0-9]+)'", html)
        if m:
            js = re.findall(r"<script>\s*(\(\(\) => \{.*?\}\)\(\);)\s*</script>", html, re.S)
            return m.group(1), (js[0] if js else "")
        admin.login()
        time.sleep(2)
    return None, ""


def ajax(mode, **extra):
    return admin.ajax(dict(action="wcyr_replace", nonce=nonce, mode=mode, **extra))


def post_meta(pid, key):
    return wp_eval(f'echo (string) get_post_meta({pid}, "{key}", true);')


def term_meta(tid, key):
    return wp_eval(f'$o = get_option("wpseo_taxonomy_meta"); echo (string) ($o["product_cat"][{tid}]["{key}"] ?? "");')


def setting(key):
    return wp_eval(f'$o = get_option("wpseo_titles"); echo (string) ($o["{key}"] ?? "");')


check("Yoast SEO is active", wp_eval('echo defined("WPSEO_VERSION") ? 1 : 0;') == "1")

# --- Fixtures ------------------------------------------------------------------------------------------------
ids = json.loads(wp_eval(r'''
$mk = function ($name) { $p = new WC_Product_Simple(); $p->set_name($name); $p->set_status("publish"); $p->set_regular_price("100"); return $p->save(); };
$p1 = $mk("Yoast P1");
update_post_meta($p1, "_yoast_wpseo_title", "Kanapé | AcmeShop");
update_post_meta($p1, "_yoast_wpseo_opengraph-title", "Kanapé | AcmeShop");
update_post_meta($p1, "_yoast_wpseo_metadesc", "Kövess minket: AcmeShopHungary");
$p2 = $mk("Yoast P2");
update_post_meta($p2, "_yoast_wpseo_title", "kisbetűs acmeshop cím");
$p3 = $mk("Yoast P3");
update_post_meta($p3, "_yoast_wpseo_title", "Lomtár | AcmeShop");
wp_trash_post($p3);
$page = wp_insert_post(["post_type" => "page", "post_status" => "publish", "post_title" => "Rólunk"]);
update_post_meta($page, "_yoast_wpseo_title", "Rólunk | AcmeShop");
$draft = wp_insert_post(["post_type" => "post", "post_status" => "draft", "post_title" => "Vázlat"]);
update_post_meta($draft, "_yoast_wpseo_metadesc", "AcmeShop blog");
$t = wp_insert_term("Yoast Kat", "product_cat", ["slug" => "yoast-kat"]);
$tid = (int) $t["term_id"];
$o = get_option("wpseo_taxonomy_meta", []);
if (!is_array($o)) { $o = []; }
$o["product_cat"][$tid] = ["wpseo_title" => "Kategória | AcmeShop", "wpseo_desc" => "Leírás AcmeShopHungary"];
update_option("wpseo_taxonomy_meta", $o);
WPSEO_Options::set("title-product", "%%title%% | AcmeShop");
echo wp_json_encode(["p1" => $p1, "p2" => $p2, "p3" => $p3, "page" => $page, "draft" => $draft, "term" => $tid]);
'''))
check("fixtures created", all(ids.values()), str(ids))
check("term fields stored by Yoast", term_meta(ids["term"], "wpseo_title") == "Kategória | AcmeShop")
check("template stored by Yoast", setting("title-product") == "%%title%% | AcmeShop", setting("title-product"))

nonce, js = page()
check("admin page (Tools) renders with a nonce", bool(nonce))
with tempfile.NamedTemporaryFile("w", suffix=".js", delete=False) as fh:
    fh.write(js)
check("admin page script is valid JavaScript", subprocess.run(["node", "--check", fh.name], capture_output=True).returncode == 0)

# --- Validation ----------------------------------------------------------------------------------------------
check("empty search refused", "keresett" in str(ajax("dry", search="", replace="x").get("data")))
check("identical texts refused", "azonos" in str(ajax("dry", search="AcmeShop", replace="AcmeShop").get("data")))
check("replace without a Dry run refused", "Nincs érvényes jóváhagyás" in str(ajax("run").get("data", {}).get("error")))
_, anon_body = Session().req("/wp-admin/admin-ajax.php", dict(action="wcyr_replace", nonce=nonce, mode="stats"))
check("anonymous request refused", anon_body.strip() in ("0", "-1"), anon_body[:80])

# --- Dry run --------------------------------------------------------------------------------------------------
dry = ajax("dry", search="AcmeShop", replace="Acme Shop", whole="1", case="1")["data"]
found = {(i["kind"], i["id"], i["field"]) for i in dry["items"]}
expected = {
    ("post", ids["p1"], "SEO-cím"),
    ("post", ids["p1"], "Facebook-cím"),
    ("post", ids["page"], "SEO-cím"),
    ("post", ids["draft"], "Meta leírás"),
    ("term", ids["term"], "SEO-cím"),
    ("setting", 0, "title-product"),
}
check("Dry run finds exactly the six whole-word, case-sensitive matches", found == expected, str(sorted(found ^ expected)))
check("counts by kind", dry["counts"] == {"post": 4, "term": 1, "setting": 1}, str(dry["counts"]))
p1_title = next(i for i in dry["items"] if i["id"] == ids["p1"] and i["field"] == "SEO-cím")
check("item shows old and new text", p1_title["old"] == "Kanapé | AcmeShop" and p1_title["new"] == "Kanapé | Acme Shop", str(p1_title))
check("item links to its edit screen", "post.php?post=" + str(ids["p1"]) in p1_title["edit"], p1_title["edit"])
check("Dry run changes nothing", post_meta(ids["p1"], "_yoast_wpseo_title") == "Kanapé | AcmeShop")

loose = ajax("dry", search="acmeshop", replace="Acme Shop", whole="0", case="0")["data"]
loose_ids = {(i["id"], i["field"]) for i in loose["items"]}
check("loose matching also finds the lowercase title and the longer word", (ids["p2"], "SEO-cím") in loose_ids and (ids["p1"], "Meta leírás") in loose_ids, str(loose_ids))
check("the Trash is never searched", ids["p3"] not in {i["id"] for i in loose["items"]})

# Approve the strict rule again, then edit one field by hand before the replace.
ajax("dry", search="AcmeShop", replace="Acme Shop", whole="1", case="1")
wp_eval(f'update_post_meta({ids["p1"]}, "_yoast_wpseo_opengraph-title", "Kézzel átírva | AcmeShop");')

wp_eval('global $wpdb; $wpdb->insert($wpdb->options, ["option_name" => "wc_maintenance_lock", "option_value" => (time() + 60) . "|other-owner", "autoload" => "no"]);')
check("a held maintenance lock answers busy", ajax("run")["data"].get("busy") is True)
wp_eval('delete_option("wc_maintenance_lock");')

# --- Replace (the WP Rocket / Cloudflare doubles of test-fake-purgers.php record any purge) -----------------
wp_eval('delete_option("e2e_purges");')
flag("record-purges", True)
last, changed, skipped = None, 0, 0
for _ in range(50):
    last = ajax("run")["data"]
    if last.get("busy"):
        time.sleep(1)
        continue
    changed += last.get("changed", 0)
    skipped += last.get("skipped", 0)
    if last.get("error") or last.get("done"):
        break
flag("record-purges", False)
purge_log = json.loads(wp_eval('echo wp_json_encode((array) get_option("e2e_purges", []));') or "[]")
wp_eval('delete_option("e2e_purges");')
check("replace finished without error", last.get("done") and not last.get("error"), str(last))
check("no per-page cache purge during the replace", purge_log == [], str(purge_log[:8]))
check("purges attached again afterwards", wp_eval('echo has_action("clean_post_cache", "rocket_clean_post") ? 1 : 0;') == "1")
check("5 fields changed, the hand-edited one skipped", changed == 5 and skipped == 1, f"{changed} / {skipped}")
check("product SEO title replaced", post_meta(ids["p1"], "_yoast_wpseo_title") == "Kanapé | Acme Shop", post_meta(ids["p1"], "_yoast_wpseo_title"))
check("field edited after the Dry run left alone", post_meta(ids["p1"], "_yoast_wpseo_opengraph-title") == "Kézzel átírva | AcmeShop")
check("longer word untouched", post_meta(ids["p1"], "_yoast_wpseo_metadesc") == "Kövess minket: AcmeShopHungary")
check("lowercase text untouched", post_meta(ids["p2"], "_yoast_wpseo_title") == "kisbetűs acmeshop cím")
check("trashed product untouched", post_meta(ids["p3"], "_yoast_wpseo_title") == "Lomtár | AcmeShop")
check("page title replaced", post_meta(ids["page"], "_yoast_wpseo_title") == "Rólunk | Acme Shop")
check("draft description replaced", post_meta(ids["draft"], "_yoast_wpseo_metadesc") == "Acme Shop blog")
check("term title replaced", term_meta(ids["term"], "wpseo_title") == "Kategória | Acme Shop", term_meta(ids["term"], "wpseo_title"))
check("term description (longer word) untouched", term_meta(ids["term"], "wpseo_desc") == "Leírás AcmeShopHungary")
check("template replaced", setting("title-product") == "%%title%% | Acme Shop", setting("title-product"))

indexed = json.loads(wp_eval(f'''
global $wpdb;
$t = $wpdb->prefix . "yoast_indexable";
echo wp_json_encode([
  "post" => $wpdb->get_var($wpdb->prepare("SELECT title FROM $t WHERE object_id = %d AND object_type = 'post'", {ids["p1"]})),
  "term" => $wpdb->get_var($wpdb->prepare("SELECT title FROM $t WHERE object_id = %d AND object_type = 'term'", {ids["term"]})),
]);
'''))
check("Yoast indexable of the product rebuilt", indexed["post"] == "Kanapé | Acme Shop", str(indexed))
check("Yoast indexable of the category rebuilt", indexed["term"] == "Kategória | Acme Shop", str(indexed))

path = re.sub(r"^https?://[^/]+", "", wp_eval(f'echo get_permalink({ids["p1"]});'))
_, html = Session().req(path)
title = re.search(r"<title>(.*?)</title>", html, re.S)
check("front end shows the new title", bool(title) and "Kanapé | Acme Shop" in title.group(1), title.group(1) if title else html[:200])

again = ajax("run")["data"]
check("a second run of the same snapshot does nothing", again.get("done") and again.get("changed") == 0, str(again))
stats = ajax("stats")["data"]["snapshot"]
check("snapshot summary kept on the server", stats["changed"] == 5 and stats["skipped"] == 1 and stats["pos"] == stats["total"] == 6, str(stats))

print(f"\n{len(failures)} failure(s)" if failures else "\nAll Yoast replace tests passed")
sys.exit(1 if failures else 0)
