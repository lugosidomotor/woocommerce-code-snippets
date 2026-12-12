<?php
/**
 * Snippet Name: Redirect Deleted WooCommerce Products to Their Category (URL registry)
 * Repository:   https://github.com/lugosidomotor/woocommerce-code-snippets
 * Path:         snippets/redirect-deleted-products-to-category/snippet.php
 * License:      GPL-2.0-or-later
 *
 * Keeps a registry of product URLs that really existed and later disappeared, and answers them
 * precisely instead of guessing:
 *
 *   - When a published product is trashed, unpublished or permanently deleted, its exact URL and its
 *     category chain (e.g. Bútorok › Fotelek › Kira) are recorded. Products that were already in the
 *     Trash when the snippet was activated are back-filled from WordPress' saved original slug.
 *   - A request for a recorded URL that now returns 404 is redirected to the deepest category of the
 *     recorded chain that still exists and still shows products. This also works after empty
 *     subcategories were deleted (e.g. "Kira" gone → "Fotelek").
 *       * product trashed or unpublished (can still come back) → 302 (temporary)
 *       * product permanently deleted                           → 301 (permanent)
 *       * permanently deleted and no category left with products → 410 (Gone)
 *   - Every other 404 stays a 404. Restoring / republishing a product removes its entry.
 *
 * Only front-end GET/HEAD 404s are handled, after WordPress' own canonical redirect. Only marketing
 * parameters (utm_*, gclid, fbclid, ...) are carried over. A read-only overview lives under
 * WooCommerce → Törölt termék-URL-ek.
 *
 * Usage: paste into WPCode / Code Snippets (PHP Snippet, Run Everywhere), activate BEFORE removing
 * products, and keep it active permanently. Category-based product permalinks (e.g. /shop/%product_cat%/)
 * provide the category chain; with other permalink bases there is no target, so recorded URLs keep
 * their 404 while trashed / unpublished and answer 410 after permanent deletion.
 *
 * Filters:
 *   wc_deleted_product_redirect_target (string $url, object $row) — change the target, '' keeps 404/410.
 *   wc_deleted_product_redirect_heuristic (bool false) — also redirect UNRECORDED product URLs whose
 *     whole category path exists (opt-in, for products deleted before the registry existed).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WCDPR_DB_VERSION' ) ) {
	define( 'WCDPR_DB_VERSION', '1' );
}

function wcdpr_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'wc_deleted_product_urls';
}

/**
 * Normalized form used for matching: no leading/trailing slashes, decoded, lowercase.
 */
function wcdpr_normalize( string $path ): string {
	$path = trim( (string) wp_parse_url( $path, PHP_URL_PATH ), '/' );
	$path = rawurldecode( $path );
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $path, 'UTF-8' ) : strtolower( $path );
}

/**
 * Path of a URL relative to the site home (supports WordPress in a subdirectory).
 */
function wcdpr_relative_path( string $url_or_path ): string {
	$path      = trim( (string) wp_parse_url( $url_or_path, PHP_URL_PATH ), '/' );
	$home_path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( '' !== $home_path && 0 === strpos( $path . '/', $home_path . '/' ) ) {
		$path = trim( substr( $path, strlen( $home_path ) ), '/' );
	}
	return $path;
}

/**
 * Builds the product URL path and category chain exactly like WooCommerce's permalink filter
 * (wc_product_post_type_link), but for any status and with a chosen slug.
 */
function wcdpr_product_path( int $product_id, string $slug ): array {
	$structure = wc_get_permalink_structure();
	$base      = trim( (string) ( $structure['product_rewrite_slug'] ?? 'product' ), '/' );
	$chain     = [];

	if ( false !== strpos( $base, '%product_cat%' ) ) {
		$terms    = wc_get_product_terms( $product_id, 'product_cat', [ 'orderby' => 'parent', 'order' => 'DESC' ] );
		$cat_path = _x( 'uncategorized', 'slug', 'woocommerce' );

		if ( ! empty( $terms ) ) {
			$term = apply_filters( 'wc_product_post_type_link_product_cat', $terms[0], $terms, get_post( $product_id ) );
			if ( $term instanceof WP_Term ) {
				$chain = array_merge( array_reverse( get_ancestors( $term->term_id, 'product_cat' ) ), [ (int) $term->term_id ] );
				$slugs = [];
				foreach ( $chain as $tid ) {
					$t = get_term( $tid, 'product_cat' );
					if ( $t instanceof WP_Term ) {
						$slugs[] = $t->slug;
					}
				}
				$cat_path = implode( '/', $slugs );
			}
		}
		$base = str_replace( '%product_cat%', $cat_path, $base );
	}

	return [ trim( $base . '/' . $slug, '/' ), $chain ];
}

/**
 * Records (or updates) the URL(s) of a product. $state: trashed | unpublished | deleted.
 */
function wcdpr_record( int $product_id, string $slug, string $state, string $extra_url = '' ): void {
	global $wpdb;

	if ( '' === $slug || ! function_exists( 'wc_get_permalink_structure' ) ) {
		return;
	}

	[ $path, $chain ] = wcdpr_product_path( $product_id, $slug );
	$paths            = [ $path ];
	if ( '' !== $extra_url ) {
		$paths[] = wcdpr_relative_path( $extra_url );
	}

	foreach ( array_unique( array_filter( $paths ) ) as $p ) {
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . wcdpr_table() . ' (path_hash, path, product_id, term_ids, state, updated)
				VALUES (%s, %s, %d, %s, %s, %s)
				ON DUPLICATE KEY UPDATE product_id = VALUES(product_id), term_ids = VALUES(term_ids), state = VALUES(state), updated = VALUES(updated)',
				md5( wcdpr_normalize( $p ) ),
				$p,
				$product_id,
				implode( ',', $chain ),
				$state,
				current_time( 'mysql', true )
			)
		);
	}
}

function wcdpr_forget( int $product_id ): void {
	global $wpdb;
	$wpdb->delete( wcdpr_table(), [ 'product_id' => $product_id ] );
}

/*
 * Table + one-time back-fill of products that were already in the Trash.
 */
add_action(
	'init',
	static function (): void {
		global $wpdb;

		if ( get_option( 'wcdpr_db_version' ) !== WCDPR_DB_VERSION ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta(
				'CREATE TABLE ' . wcdpr_table() . " (
					path_hash char(32) NOT NULL,
					path varchar(1024) NOT NULL,
					product_id bigint(20) unsigned NOT NULL DEFAULT 0,
					term_ids varchar(255) NOT NULL DEFAULT '',
					state varchar(12) NOT NULL DEFAULT 'trashed',
					updated datetime NOT NULL,
					PRIMARY KEY  (path_hash),
					KEY product_id (product_id)
				) " . $wpdb->get_charset_collate() . ';'
			);
			update_option( 'wcdpr_db_version', WCDPR_DB_VERSION, false );
		}

		if ( 'done' !== get_option( 'wcdpr_backfill' ) && function_exists( 'wc_get_permalink_structure' ) && is_admin() ) {
			$after = (int) get_option( 'wcdpr_backfill', 0 );
			$ids   = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_wp_trash_meta_status' AND s.meta_value = 'publish'
					WHERE p.post_type = 'product' AND p.post_status = 'trash' AND p.ID > %d
					ORDER BY p.ID ASC LIMIT 500",
					$after
				)
			);
			foreach ( (array) $ids as $id ) {
				$slug = (string) get_post_meta( (int) $id, '_wp_desired_post_slug', true );
				wcdpr_record( (int) $id, $slug, 'trashed' );
			}
			update_option( 'wcdpr_backfill', count( (array) $ids ) < 500 ? 'done' : (string) end( $ids ), false );
		}
	}
);

/*
 * Recording hooks.
 */
add_action(
	'wp_trash_post',
	static function ( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( $post && 'product' === $post->post_type && 'publish' === $post->post_status ) {
			wcdpr_record( (int) $post_id, $post->post_name, 'trashed', (string) get_permalink( $post ) );
		}
	}
);

add_action(
	'transition_post_status',
	static function ( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || $new_status === $old_status ) {
			return;
		}
		if ( 'publish' === $new_status ) {
			wcdpr_forget( (int) $post->ID ); // Back online: the real page answers again.
			return;
		}
		if ( 'publish' === $old_status && in_array( $new_status, [ 'draft', 'pending', 'private', 'future' ], true ) ) {
			wcdpr_record( (int) $post->ID, $post->post_name, 'unpublished' );
		}
	},
	10,
	3
);

add_action(
	'before_delete_post',
	static function ( $post_id ): void {
		global $wpdb;

		$post = get_post( (int) $post_id );
		if ( ! $post || 'product' !== $post->post_type ) {
			return;
		}

		$known = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . wcdpr_table() . ' WHERE product_id = %d', (int) $post_id ) );
		if ( $known > 0 ) {
			$wpdb->update( wcdpr_table(), [ 'state' => 'deleted', 'updated' => current_time( 'mysql', true ) ], [ 'product_id' => (int) $post_id ] );
			return;
		}

		// Not recorded yet: only products that were public before matter.
		if ( 'publish' === $post->post_status ) {
			wcdpr_record( (int) $post_id, $post->post_name, 'deleted', (string) get_permalink( $post ) );
		} elseif ( 'trash' === $post->post_status && 'publish' === get_post_meta( (int) $post_id, '_wp_trash_meta_status', true ) ) {
			wcdpr_record( (int) $post_id, (string) get_post_meta( (int) $post_id, '_wp_desired_post_slug', true ), 'deleted' );
		}
	}
);

/**
 * True if the category still shows at least one catalog-visible product (subcategories included).
 */
function wcdpr_category_has_products( int $term_id ): bool {
	$hidden = [ 'exclude-from-catalog' ];
	if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
		$hidden[] = 'outofstock';
	}

	$ids = get_posts(
		[
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'fields'         => 'ids',
			'posts_per_page' => 1,
			'no_found_rows'  => true,
			'tax_query'      => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				'relation' => 'AND',
				[
					'taxonomy'         => 'product_cat',
					'field'            => 'term_id',
					'terms'            => [ $term_id ],
					'include_children' => true,
				],
				[
					'taxonomy' => 'product_visibility',
					'field'    => 'name',
					'terms'    => $hidden,
					'operator' => 'NOT IN',
				],
			],
		]
	);

	return ! empty( $ids );
}

/**
 * Deepest existing category from a recorded chain (leaf → root) that still shows products.
 */
function wcdpr_target_for_chain( array $chain ): string {
	foreach ( array_reverse( $chain ) as $tid ) {
		$term = get_term( (int) $tid, 'product_cat' );
		if ( $term instanceof WP_Term && wcdpr_category_has_products( (int) $term->term_id ) ) {
			$link = get_term_link( $term );
			if ( ! is_wp_error( $link ) ) {
				return $link;
			}
		}
	}
	return '';
}

/**
 * Opt-in heuristic for unrecorded URLs: the whole category path must exist; only the last segment
 * (the product slug) may be unknown. Returns the category chain or [].
 */
function wcdpr_heuristic_chain( string $relative_path ): array {
	$structure = wc_get_permalink_structure();
	$base      = trim( (string) ( $structure['product_rewrite_slug'] ?? '' ), '/' );
	if ( false === strpos( $base, '%product_cat%' ) ) {
		return [];
	}
	$prefix = trim( str_replace( '%product_cat%', '', $base ), '/' );
	$path   = $relative_path;
	if ( '' !== $prefix ) {
		if ( 0 !== strpos( $path . '/', $prefix . '/' ) ) {
			return [];
		}
		$path = trim( substr( $path, strlen( $prefix ) ), '/' );
	}

	$segments = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
	if ( count( $segments ) < 2 ) {
		return [];
	}

	$chain  = [];
	$parent = 0;
	foreach ( $segments as $segment ) {
		$term = get_term_by( 'slug', sanitize_title( rawurldecode( $segment ) ), 'product_cat' );
		if ( ! $term instanceof WP_Term || (int) $term->parent !== $parent ) {
			break;
		}
		$chain[] = (int) $term->term_id;
		$parent  = (int) $term->term_id;
	}

	return ( ! empty( $chain ) && count( $chain ) >= count( $segments ) - 1 ) ? $chain : [];
}

add_action(
	'template_redirect',
	static function (): void {
		global $wpdb;

		if ( ! is_404() || ! function_exists( 'wc_get_permalink_structure' ) ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return;
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : '';
		$relative    = wcdpr_relative_path( $request_uri );
		if ( '' === $relative ) {
			return;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . wcdpr_table() . ' WHERE path_hash = %s', md5( wcdpr_normalize( $relative ) ) )
		);

		if ( $row ) {
			$chain  = array_filter( array_map( 'intval', explode( ',', (string) $row->term_ids ) ) );
			$status = 'deleted' === $row->state ? 301 : 302;
		} elseif ( apply_filters( 'wc_deleted_product_redirect_heuristic', false ) ) {
			$chain  = wcdpr_heuristic_chain( wcdpr_normalize( $relative ) );
			$status = 301;
			if ( empty( $chain ) ) {
				return;
			}
			$row = (object) [ 'state' => 'heuristic', 'term_ids' => implode( ',', $chain ), 'path' => $relative ];
		} else {
			return; // Unknown URL: honest 404.
		}

		$target = (string) apply_filters( 'wc_deleted_product_redirect_target', wcdpr_target_for_chain( $chain ), $row );

		if ( '' === $target ) {
			if ( 'deleted' === $row->state ) {
				status_header( 410 ); // Gone for good, nothing related left: the 404 template is shown with 410.
			}
			return;
		}

		// Carry over marketing parameters only (never add-to-cart or other actions).
		$keep = [];
		foreach ( $_GET as $key => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( is_scalar( $value ) && preg_match( '/^(utm_[a-z0-9_]+|gclid|gbraid|wbraid|gad_source|gad_campaignid|fbclid|msclkid|ttclid|_gl)$/i', (string) $key ) ) {
				$keep[ (string) $key ] = rawurlencode( wp_unslash( (string) $value ) );
			}
		}
		if ( $keep ) {
			$target = add_query_arg( $keep, $target );
		}

		if ( wp_safe_redirect( $target, $status, 'WC Deleted Product Redirect' ) ) {
			// 302: never cached. 301: browsers re-check after an hour; shared caches (CDN) do not store it.
			header( 301 === $status ? 'Cache-Control: private, max-age=3600' : 'Cache-Control: no-store' );
			exit;
		}
	},
	20 // After WordPress' redirect_canonical (priority 10).
);

/*
 * Read-only overview: WooCommerce → Törölt termék-URL-ek.
 */
add_action(
	'admin_menu',
	static function (): void {
		add_submenu_page(
			'woocommerce',
			'Törölt termék-URL-ek',
			'Törölt termék-URL-ek',
			'manage_woocommerce',
			'wc-deleted-product-urls',
			static function (): void {
				global $wpdb;

				$counts = $wpdb->get_results( 'SELECT state, COUNT(*) AS n FROM ' . wcdpr_table() . ' GROUP BY state', OBJECT_K );
				$rows   = $wpdb->get_results( 'SELECT path, product_id, term_ids, state, updated FROM ' . wcdpr_table() . ' ORDER BY updated DESC LIMIT 200' );
				$labels = [
					'trashed'     => 'Lomtárban (302)',
					'unpublished' => 'Nem közzétett (302)',
					'deleted'     => 'Véglegesen törölt (301 / 410)',
				];
				?>
				<div class="wrap">
					<h1>Törölt termék-URL-ek</h1>
					<p>
						A megszűnt termékek címei és az, hogy most hová irányítanak. Ismeretlen címek 404-et
						kapnak. Ha egy terméket visszaállítasz vagy újra közzéteszel, a bejegyzése eltűnik.
					</p>
					<table class="widefat striped" style="max-width:600px;margin:16px 0;">
						<tbody>
							<?php foreach ( $labels as $state => $label ) : ?>
								<tr><td><?php echo esc_html( $label ); ?></td><td><?php echo (int) ( $counts[ $state ]->n ?? 0 ); ?></td></tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<h2>Legutóbbi 200 bejegyzés</h2>
					<table class="widefat striped">
						<thead><tr><th>URL</th><th>Állapot</th><th>Most ide visz</th><th>Rögzítve (UTC)</th></tr></thead>
						<tbody>
							<?php foreach ( (array) $rows as $r ) : ?>
								<?php
								$target = wcdpr_target_for_chain( array_filter( array_map( 'intval', explode( ',', (string) $r->term_ids ) ) ) );
								$answer = '' !== $target ? $target : ( 'deleted' === $r->state ? '410 – megszűnt' : '404' );
								?>
								<tr>
									<td><code>/<?php echo esc_html( rawurldecode( (string) $r->path ) ); ?>/</code></td>
									<td><?php echo esc_html( $labels[ $r->state ] ?? $r->state ); ?></td>
									<td><?php echo esc_html( $answer ); ?></td>
									<td><?php echo esc_html( (string) $r->updated ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php
			}
		);
	}
);
