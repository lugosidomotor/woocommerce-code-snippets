<?php
/**
 * Snippet Name: Clean Empty WooCommerce Product Categories (DB-Verified)
 * Repository:   https://github.com/lugosidomotor/woocommerce-code-snippets
 * Path:         snippets/clean-empty-product-categories/snippet.php
 * License:      GPL-2.0-or-later
 *
 * Safely inspects and deletes ONLY 100% empty `product_cat` terms by querying
 * `wp_term_relationships` + `wp_posts` directly (avoiding WooCommerce's filtered
 * `$term->count` trap, which can report `0` for categories containing out-of-stock,
 * draft, private, or catalog-hidden products).
 *
 * Usage:
 *   1. Paste into WPCode / Code Snippets (PHP Snippet, Run Everywhere) and Activate.
 *   2. Open: https://yourstore.com/wp-admin/?wc_clean_empty_cats=1 (read-only Dry-Run preview).
 *   3. Review the table, back up your database, and click "Delete Empty Categories" (POST + Nonce).
 *   4. Deactivate / remove this snippet immediately after cleanup.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'init',
	static function (): void {
		if ( empty( $_REQUEST['wc_clean_empty_cats'] ) ) {
			return;
		}
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized. Administrator / Shop Manager capability required.', 'woocommerce' ), 403 );
		}

		// Prevent browser, page-cache, or CDN caching of the diagnostic / deletion output.
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		header( 'Content-Type: text/html; charset=utf-8' );

		global $wpdb;

		$default_cat = (int) get_option( 'default_product_cat', 0 );

		// Query real product relationships directly from the database (publish, draft, private, pending, future).
		$rows = $wpdb->get_results(
			"SELECT t.term_id, t.name, t.slug, tt.term_taxonomy_id, tt.parent, tt.count AS raw_count,
				(
					SELECT COUNT(DISTINCT tr.object_id)
					FROM {$wpdb->term_relationships} tr
					INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
					WHERE tr.term_taxonomy_id = tt.term_taxonomy_id
					  AND p.post_type = 'product'
					  AND p.post_status NOT IN ('trash', 'auto-draft')
				) AS real_products,
				(
					SELECT COUNT(DISTINCT tr2.object_id)
					FROM {$wpdb->term_relationships} tr2
					INNER JOIN {$wpdb->posts} p2 ON p2.ID = tr2.object_id
					WHERE tr2.term_taxonomy_id = tt.term_taxonomy_id
					  AND p2.post_type = 'product'
					  AND p2.post_status = 'publish'
				) AS published_products
			FROM {$wpdb->terms} t
			INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
			WHERE tt.taxonomy = 'product_cat'
			ORDER BY t.name ASC"
		);

		if ( ! is_array( $rows ) ) {
			echo '<p>Database query failed.</p>';
			exit;
		}

		$by_id    = array();
		$children = array();
		foreach ( $rows as $r ) {
			$tid                 = (int) $r->term_id;
			$r->wc_meta_count    = (int) get_term_meta( $tid, 'product_count_product_cat', true );
			$by_id[ $tid ]       = $r;
			$children[ (int) $r->parent ][] = $tid;
		}

		$has_active_descendant = static function ( int $tid ) use ( &$has_active_descendant, $by_id, $children ): bool {
			foreach ( $children[ $tid ] ?? array() as $cid ) {
				if ( ! isset( $by_id[ $cid ] ) ) {
					continue;
				}
				$ch = $by_id[ $cid ];
				if ( (int) $ch->real_products > 0 || (int) $ch->wc_meta_count > 0 || $has_active_descendant( $cid ) ) {
					return true;
				}
			}
			return false;
		};

		$deletable       = array();
		$skipped_parents = array();
		$draft_only      = array();

		foreach ( $rows as $r ) {
			$tid = (int) $r->term_id;
			if ( $tid === $default_cat ) {
				continue;
			}
			if ( (int) $r->real_products > 0 ) {
				if ( 0 === (int) $r->published_products ) {
					$draft_only[] = $r;
				}
				continue;
			}
			if ( (int) $r->wc_meta_count > 0 ) {
				continue;
			}
			if ( $has_active_descendant( $tid ) ) {
				$skipped_parents[] = $r;
				continue;
			}
			$deletable[] = $r;
		}

		$did_delete   = false;
		$deleted_list = array();
		$failed_list  = array();

		// Execute deletion ONLY on authenticated POST with valid CSRF nonce.
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && ! empty( $_POST['wc_confirm_delete'] ) ) {
			$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'wc_clean_empty_cats_delete' ) ) {
				wp_die( esc_html__( 'Invalid security nonce. Please reload the preview and try again.', 'woocommerce' ), 403 );
			}

			$did_delete = true;
			foreach ( $deletable as $r ) {
				$tid = (int) $r->term_id;
				$res = wp_delete_term( $tid, 'product_cat' );
				if ( true === $res ) {
					$deleted_list[] = $r;
				} else {
					$failed_list[] = $r;
				}
			}

			if ( function_exists( 'wc_recount_all_terms' ) ) {
				wc_recount_all_terms();
			}
		}

		$self_url = admin_url( '?wc_clean_empty_cats=1' );
		?>
		<!DOCTYPE html>
		<html lang="en">
		<head>
			<meta charset="UTF-8">
			<title>WooCommerce Empty Product Categories Cleaner</title>
			<style>
				body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; max-width: 980px; margin: 32px auto; padding: 0 20px; color: #111827; background: #f8fafc; }
				.card { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 20px 24px; margin-bottom: 18px; }
				h1 { margin: 0 0 8px; font-size: 22px; }
				.stats { display: flex; gap: 14px; flex-wrap: wrap; margin: 14px 0; }
				.stat { background: #f1f5f9; border-radius: 8px; padding: 10px 14px; font-size: 13px; }
				.stat strong { font-size: 18px; display: block; }
				.notice-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; }
				.notice-warn { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; }
				table { width: 100%; border-collapse: collapse; font-size: 13px; }
				th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid #e2e8f0; }
				th { background: #f8fafc; font-size: 11px; text-transform: uppercase; color: #64748b; }
				code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }
				.btn-danger { background: #dc2626; color: #fff; border: 0; border-radius: 8px; padding: 10px 18px; font-size: 14px; font-weight: 600; cursor: pointer; }
				.btn-danger:hover { background: #b91c1c; }
				.btn-link { display: inline-block; margin-left: 12px; color: #1d4ed8; text-decoration: none; font-size: 13.5px; }
			</style>
		</head>
		<body>
			<div class="card">
				<h1>WooCommerce Empty Product Categories Cleaner (DB-Verified)</h1>
				<div class="stats">
					<div class="stat"><span>Total Categories</span><strong><?php echo count( $rows ); ?></strong></div>
					<div class="stat"><span>100% Empty (Deletable)</span><strong><?php echo count( $deletable ); ?></strong></div>
					<div class="stat"><span>Protected: Active Subcategories</span><strong><?php echo count( $skipped_parents ); ?></strong></div>
					<div class="stat"><span>Protected: Draft / Private Products Only</span><strong><?php echo count( $draft_only ); ?></strong></div>
				</div>

				<?php if ( $did_delete ) : ?>
					<div class="notice-ok">
						<strong>Cleanup completed:</strong> Deleted <strong><?php echo count( $deleted_list ); ?></strong> empty categories (<?php echo count( $failed_list ); ?> failed).
						Please <strong>deactivate this snippet now</strong> and purge your page/CDN cache.
					</div>
					<p><a class="btn-link" href="<?php echo esc_url( $self_url ); ?>">&larr; Reload Dry-Run Preview</a></p>
				<?php elseif ( empty( $deletable ) ) : ?>
					<div class="notice-ok"><strong>All clean!</strong> Zero 100%-empty product categories remain in the database. You can safely deactivate this snippet now.</div>
				<?php else : ?>
					<div class="notice-warn">
						<strong>Dry-Run Preview (no changes made yet):</strong>
						Every category below has <code>0</code> non-trashed products in <code>wp_term_relationships</code>, <code>0</code> in WooCommerce term meta, and <code>0</code> active subcategories.
						Back up your database before clicking Delete.
					</div>
					<form method="post" action="<?php echo esc_url( $self_url ); ?>" onsubmit="return confirm('Delete <?php echo count( $deletable ); ?> truly empty product categories? Make sure you have a database backup first.');">
						<?php wp_nonce_field( 'wc_clean_empty_cats_delete' ); ?>
						<input type="hidden" name="wc_clean_empty_cats" value="1" />
						<input type="hidden" name="wc_confirm_delete" value="1" />
						<button type="submit" class="btn-danger">Delete <?php echo count( $deletable ); ?> Empty Categories</button>
						<a class="btn-link" href="<?php echo esc_url( admin_url( 'edit-tags.php?taxonomy=product_cat&post_type=product' ) ); ?>">Open WP Admin Categories</a>
					</form>
				<?php endif; ?>
			</div>

			<?php if ( ! $did_delete && ! empty( $deletable ) ) : ?>
				<div class="card">
					<h2 style="margin-top:0;font-size:16px;">Deletable Empty Categories (<?php echo count( $deletable ); ?>)</h2>
					<table>
						<thead><tr><th>Term ID</th><th>Name</th><th>Slug</th><th>Parent</th></tr></thead>
						<tbody>
							<?php foreach ( $deletable as $r ) : ?>
								<?php $pname = isset( $by_id[ (int) $r->parent ] ) ? $by_id[ (int) $r->parent ]->name : '— (Top level)'; ?>
								<tr>
									<td><code>#<?php echo (int) $r->term_id; ?></code></td>
									<td><strong><?php echo esc_html( html_entity_decode( (string) $r->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); ?></strong></td>
									<td><code><?php echo esc_html( (string) $r->slug ); ?></code></td>
									<td><?php echo esc_html( html_entity_decode( (string) $pname, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $skipped_parents ) ) : ?>
				<div class="card">
					<h2 style="margin-top:0;font-size:16px;">Protected Parent Categories (0 direct products, but active subcategories)</h2>
					<ul>
						<?php foreach ( $skipped_parents as $r ) : ?>
							<li><code>#<?php echo (int) $r->term_id; ?></code> — <?php echo esc_html( html_entity_decode( (string) $r->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); ?> (<code><?php echo esc_html( (string) $r->slug ); ?></code>)</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>
		</body>
		</html>
		<?php
		exit;
	},
	99
);
