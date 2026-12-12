#!/usr/bin/env bash
# Companion WP-CLI script for: clean-empty-product-categories
# Usage:
#   bash wp-cli.sh /path/to/wordpress          # Dry-run preview (default, safe)
#   bash wp-cli.sh /path/to/wordpress --delete # Exports DB backup, then deletes truly empty categories
set -euo pipefail

WP_PATH="${1:-.}"
MODE="${2:---dry-run}"

if [[ "${MODE}" == "--delete" ]]; then
  BACKUP="backup-before-empty-cats-$(date +%Y%m%d-%H%M%S).sql"
  echo "Creating database backup: ${BACKUP}"
  wp --path="${WP_PATH}" db export "${BACKUP}"
fi

DELETE_FLAG="0"
if [[ "${MODE}" == "--delete" ]]; then
  DELETE_FLAG="1"
fi

wp --path="${WP_PATH}" eval '
global $wpdb;
$do_delete   = ("'"${DELETE_FLAG}"'" === "1");
$default_cat = (int) get_option("default_product_cat", 0);

$rows = $wpdb->get_results("
    SELECT t.term_id, t.name, t.slug, tt.term_taxonomy_id, tt.parent,
           (
               SELECT COUNT(DISTINCT tr.object_id)
               FROM {$wpdb->term_relationships} tr
               INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
               WHERE tr.term_taxonomy_id = tt.term_taxonomy_id
                 AND p.post_type = \"product\"
                 AND p.post_status NOT IN (\"trash\", \"auto-draft\")
           ) AS real_products,
           (
               SELECT COUNT(DISTINCT tr3.object_id)
               FROM {$wpdb->term_relationships} tr3
               INNER JOIN {$wpdb->posts} p3 ON p3.ID = tr3.object_id
               WHERE tr3.term_taxonomy_id = tt.term_taxonomy_id
                 AND p3.post_type = \"product\"
                 AND p3.post_status = \"trash\"
           ) AS trashed_products
    FROM {$wpdb->terms} t
    INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
    WHERE tt.taxonomy = \"product_cat\"
    ORDER BY t.name ASC
");

$by_id = [];
$children = [];
foreach ($rows as $r) {
    $tid = (int) $r->term_id;
    $r->wc_meta_count = (int) get_term_meta($tid, "product_count_product_cat", true);
    $by_id[$tid] = $r;
    $children[(int) $r->parent][] = $tid;
}

$has_active = function (int $tid) use (&$has_active, $by_id, $children, $default_cat): bool {
    foreach ($children[$tid] ?? [] as $cid) {
        if (!isset($by_id[$cid])) continue;
        if ($cid === $default_cat || (int) $by_id[$cid]->real_products > 0 || (int) $by_id[$cid]->trashed_products > 0 || (int) $by_id[$cid]->wc_meta_count > 0 || $has_active($cid)) {
            return true;
        }
    }
    return false;
};

echo $do_delete ? "=== LIVE DELETE ===\n" : "=== DRY-RUN (NO CHANGES) ===\n";
$count = 0;
foreach ($rows as $r) {
    $tid = (int) $r->term_id;
    if ($tid === $default_cat || (int) $r->real_products > 0 || (int) $r->trashed_products > 0 || (int) $r->wc_meta_count > 0) {
        continue;
    }
    if ($has_active($tid)) {
        echo "[SKIPPED - active child] #{$tid}\t{$r->slug}\t{$r->name}\n";
        continue;
    }
    $count++;
    if ($do_delete) {
        $res = wp_delete_term($tid, "product_cat");
        echo (true === $res)
            ? "[DELETED] #{$tid}\t{$r->slug}\t{$r->name}\n"
            : "[FAILED]  #{$tid}\t{$r->slug}\t{$r->name}\n";
    } else {
        echo "[EMPTY]   #{$tid}\t{$r->slug}\t{$r->name}\n";
    }
}
echo "\nTotal truly empty categories: {$count}\n";
if ($do_delete && function_exists("wc_recount_all_terms")) {
    wc_recount_all_terms();
}
'

if [[ "${MODE}" == "--delete" ]]; then
  wp --path="${WP_PATH}" cache flush
fi
