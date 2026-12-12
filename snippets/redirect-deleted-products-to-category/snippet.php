<?php
/**
 * Snippet Name: Redirect Deleted WooCommerce Products to Their Category (Registry + Historical URLs)
 * Repository:   https://github.com/lugosidomotor/woocommerce-code-snippets
 * Path:         snippets/redirect-deleted-products-to-category/snippet.php
 * License:      GPL-2.0-or-later
 *
 * Recovers visitors who land on product URLs that no longer exist, by sending them to the most relevant
 * category that still has products they can buy. Resolution order for a front-end 404 (GET / HEAD):
 *
 *   1. Administrator redirect (manual entry: target URL / category, or 410).
 *   2. Registry: product URLs recorded when a published product was trashed, unpublished or deleted
 *      (plus back-filled and imported historical URLs), with the product's category chain.
 *        trashed / unpublished → 302,  permanently deleted / imported → 301,  nothing related left → 410
 *   3. Historical URL heuristic (on by default): for UNRECORDED URLs under the product permalink base
 *      (e.g. /shop/%product_cat%/…), the longest existing category prefix is resolved parent by parent,
 *      and the deepest category (at least the configured depth) with purchasable products is chosen.
 *      Status 302 by default (configurable 301).
 *   4. Otherwise the original 404 stays.
 *
 * Destinations are always internal; never the home page or the generic Shop page. Only allow-listed
 * marketing parameters (gclid, fbclid, utm_* …) are carried over; responses are never publicly cached.
 * Behaviour is identical for every client (no user-agent checks). A small, dismissible notice can be
 * shown on the destination category page (URL fragment based: no cookies, no cache fragmentation).
 *
 * Admin: WooCommerce → Törölt termék-URL-ek (overview, redirects, import, settings).
 * Usage: paste into WPCode / Code Snippets (PHP Snippet, Run Everywhere), activate, keep it active.
 *
 * Filters:
 *   wc_deleted_product_redirect_heuristic (bool)   enable / disable the historical heuristic
 *   wc_deleted_product_redirect_target (string, object) change a destination; '' keeps 404 / 410
 *   wcdpr_allowed_params (array)                   marketing parameter allowlist (`utm_*` wildcards)
 *   wcdpr_notice_texts (array)                     notice texts ('gone' / 'moved')
 *   wcdpr_stats_sample_rate (int)                  1 = count every hit (default 10 = sample 1 in 10)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WCDPR_DB_VERSION' ) ) {
	define( 'WCDPR_DB_VERSION', '2' );
}

/* =================================================================================================
 * Settings
 * ============================================================================================== */

function wcdpr_defaults(): array {
	return [
		'heuristic'             => 1,
		'heuristic_status'      => 302,
		'heuristic_min_depth'   => 2,
		'heuristic_max_unknown' => 3,
		'notice'                => 1,
		'stats'                 => 1,
		'retention_days'        => 30,
		'params'                => 'gclid,gbraid,wbraid,dclid,gclsrc,fbclid,msclkid,ttclid,_gl,utm_*',
	];
}

function wcdpr_settings(): array {
	$saved = get_option( 'wcdpr_settings', [] );
	$s     = array_merge( wcdpr_defaults(), is_array( $saved ) ? $saved : [] );

	$s['heuristic']             = (bool) apply_filters( 'wc_deleted_product_redirect_heuristic', (bool) $s['heuristic'] );
	$s['heuristic_status']      = 301 === (int) $s['heuristic_status'] ? 301 : 302;
	$s['heuristic_min_depth']   = max( 1, min( 5, (int) $s['heuristic_min_depth'] ) );
	$s['heuristic_max_unknown'] = max( 1, min( 5, (int) $s['heuristic_max_unknown'] ) );
	$s['notice']                = (bool) $s['notice'];
	$s['stats']                 = (bool) $s['stats'];
	$s['retention_days']        = max( 1, min( 365, (int) $s['retention_days'] ) );

	return $s;
}

/* =================================================================================================
 * Registry table (installed and migrated automatically, verified before the version is stored)
 * ============================================================================================== */

function wcdpr_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'wc_deleted_product_urls';
}

function wcdpr_ready(): bool {
	return get_option( 'wcdpr_db_version' ) === WCDPR_DB_VERSION;
}

function wcdpr_install(): bool {
	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$quiet = $wpdb->suppress_errors( true );
	dbDelta(
		'CREATE TABLE ' . wcdpr_table() . " (
			path_hash char(32) NOT NULL,
			path varchar(1024) NOT NULL,
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			slug varchar(200) NOT NULL DEFAULT '',
			term_ids varchar(255) NOT NULL DEFAULT '',
			state varchar(12) NOT NULL DEFAULT 'trashed',
			method varchar(10) NOT NULL DEFAULT 'registry',
			target varchar(1024) NOT NULL DEFAULT '',
			status smallint(5) unsigned NOT NULL DEFAULT 0,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			hits int(10) unsigned NOT NULL DEFAULT 0,
			last_hit datetime NULL DEFAULT NULL,
			created datetime NULL DEFAULT NULL,
			updated datetime NOT NULL,
			PRIMARY KEY  (path_hash),
			KEY product_id (product_id),
			KEY method_state (method,state)
		) " . $wpdb->get_charset_collate() . ';'
	);
	$wpdb->suppress_errors( $quiet );

	$prev = $wpdb->suppress_errors( true );
	$cols = $wpdb->get_col( 'SHOW COLUMNS FROM ' . wcdpr_table() );
	$err  = (string) $wpdb->last_error;
	$wpdb->suppress_errors( $prev );

	$need    = [ 'path_hash', 'path', 'product_id', 'slug', 'term_ids', 'state', 'method', 'target', 'status', 'enabled', 'hits', 'last_hit', 'created', 'updated' ];
	$missing = array_diff( $need, (array) $cols );

	if ( '' !== $err || $missing ) {
		update_option( 'wcdpr_install_error', [ 'time' => time(), 'error' => '' !== $err ? $err : 'Hiányzó oszlopok: ' . implode( ', ', $missing ) ], false );
		return false;
	}

	update_option( 'wcdpr_db_version', WCDPR_DB_VERSION, false );
	delete_option( 'wcdpr_install_error' );
	return true;
}

add_action(
	'init',
	static function (): void {
		if ( wcdpr_ready() ) {
			return;
		}
		// After a failure retry at most hourly on the front end (every admin page retries).
		$error = get_option( 'wcdpr_install_error' );
		if ( is_array( $error ) && ! is_admin() && (int) $error['time'] > time() - HOUR_IN_SECONDS ) {
			return;
		}
		wcdpr_install();
	},
	5
);

/* =================================================================================================
 * Paths
 * ============================================================================================== */

/**
 * Matching form: no leading/trailing slashes, decoded, lowercase.
 */
function wcdpr_normalize( string $path ): string {
	$path = trim( (string) wp_parse_url( $path, PHP_URL_PATH ), '/' );
	$path = rawurldecode( $path );
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $path, 'UTF-8' ) : strtolower( $path );
}

/**
 * Path relative to the site home (supports WordPress in a subdirectory).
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
 * Builds the product path and category chain exactly like WooCommerce's permalink filter
 * (wc_product_post_type_link), for any status and a chosen slug.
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
 * Splits a normalized path into the product-base prefix and the rest. Null if the permalink
 * structure has no category path or the URL is not under the product base.
 */
function wcdpr_split_product_path( array $segments ): ?array {
	$structure = wc_get_permalink_structure();
	$base      = trim( (string) ( $structure['product_rewrite_slug'] ?? '' ), '/' );
	if ( false === strpos( $base, '%product_cat%' ) ) {
		return null;
	}

	$prefix      = trim( str_replace( '%product_cat%', '', $base ), '/' );
	$prefix_segs = '' === $prefix ? [] : explode( '/', wcdpr_normalize( $prefix ) );
	if ( array_slice( $segments, 0, count( $prefix_segs ) ) !== $prefix_segs ) {
		return null;
	}

	$rest = array_slice( $segments, count( $prefix_segs ) );
	return count( $rest ) >= 2 ? $rest : null;
}

/**
 * Longest existing category prefix of the path, validated parent by parent from the root.
 */
function wcdpr_prefix_chain( array $category_segments ): array {
	$chain  = [];
	$parent = 0;
	foreach ( $category_segments as $segment ) {
		$term = get_term_by( 'slug', sanitize_title( $segment ), 'product_cat' );
		if ( ! $term instanceof WP_Term || (int) $term->parent !== $parent ) {
			break;
		}
		$chain[] = (int) $term->term_id;
		$parent  = (int) $term->term_id;
	}
	return $chain;
}

/* =================================================================================================
 * Destinations (cached; invalidated by a version counter, never per-URL keys for random slugs)
 * ============================================================================================== */

function wcdpr_cache_version(): int {
	return (int) get_option( 'wcdpr_cache_version', 1 );
}

function wcdpr_bump_cache(): void {
	static $bumped = false;
	if ( ! $bumped ) {
		$bumped = true;
		update_option( 'wcdpr_cache_version', wcdpr_cache_version() + 1, true );
	}
}

/**
 * True if the category (with its subcategories) has a published, catalog-visible product that can
 * be bought: in stock or on backorder. Out-of-stock and hidden products never qualify.
 */
function wcdpr_category_has_products( int $term_id ): bool {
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
					'terms'    => [ 'exclude-from-catalog', 'outofstock' ],
					'operator' => 'NOT IN',
				],
			],
		]
	);
	return ! empty( $ids );
}

/**
 * Deepest category of a root→leaf chain that still exists and has purchasable products, at least at
 * $min_depth (1 = top level). Deleted levels are skipped. Returns the category URL or ''.
 */
function wcdpr_target_for_chain( array $chain, int $min_depth = 1 ): string {
	$chain = array_values( array_filter( array_map( 'intval', $chain ) ) );
	if ( ! $chain ) {
		return '';
	}

	$key    = 'c' . md5( implode( ',', $chain ) . '|' . $min_depth ) . '_' . wcdpr_cache_version();
	$cached = wp_cache_get( $key, 'wcdpr', false, $found );
	if ( $found ) {
		return (string) $cached;
	}

	$target = '';
	for ( $i = count( $chain ) - 1; $i >= 0 && $i + 1 >= $min_depth; $i-- ) {
		$term = get_term( $chain[ $i ], 'product_cat' );
		if ( $term instanceof WP_Term && wcdpr_category_has_products( (int) $term->term_id ) ) {
			$link = get_term_link( $term );
			if ( ! is_wp_error( $link ) ) {
				$target = $link;
				break;
			}
		}
	}

	wp_cache_set( $key, $target, 'wcdpr', HOUR_IN_SECONDS );
	return $target;
}

/**
 * Historical heuristic for an unrecorded URL. Returns ['target' => url|'', 'product_like' => bool].
 * The result is cached per category prefix (the product slug is not part of the key).
 */
function wcdpr_heuristic_resolve( array $segments, array $settings ): array {
	$rest = wcdpr_split_product_path( $segments );
	if ( null === $rest ) {
		return [ 'target' => '', 'product_like' => false ];
	}

	$slug = (string) end( $rest );
	if ( strlen( $slug ) > 200 || ! preg_match( '/\p{L}/u', $slug ) ) {
		return [ 'target' => '', 'product_like' => false ]; // e.g. "/1600": not a product slug.
	}

	$category_segments = array_slice( $rest, 0, -1 );
	$key               = 'h' . md5( implode( '/', $category_segments ) . '|' . $settings['heuristic_min_depth'] . '|' . $settings['heuristic_max_unknown'] ) . '_' . wcdpr_cache_version();
	$cached            = wp_cache_get( $key, 'wcdpr', false, $found );
	if ( $found ) {
		return [ 'target' => (string) $cached, 'product_like' => true ];
	}

	$chain   = wcdpr_prefix_chain( $category_segments );
	$unknown = count( $rest ) - count( $chain ); // Includes the product slug itself.
	$target  = '';
	if ( $unknown <= $settings['heuristic_max_unknown'] && count( $chain ) >= $settings['heuristic_min_depth'] ) {
		$target = wcdpr_target_for_chain( $chain, $settings['heuristic_min_depth'] );
	}

	wp_cache_set( $key, $target, 'wcdpr', HOUR_IN_SECONDS );
	return [ 'target' => $target, 'product_like' => true ];
}

/**
 * Validates an administrator target: "term:ID", an internal URL or a site-relative path.
 * Returns an absolute internal URL or ''.
 */
function wcdpr_validate_target( string $target, string $source_norm = '' ): string {
	$target = trim( $target );
	if ( '' === $target || strlen( $target ) > 1024 || preg_match( '/[\x00-\x1F\x7F]/', $target ) ) {
		return '';
	}

	if ( preg_match( '/^term:(\d+)$/', $target, $m ) ) {
		$term = get_term( (int) $m[1], 'product_cat' );
		$url  = $term instanceof WP_Term ? get_term_link( $term ) : '';
		$url  = is_wp_error( $url ) ? '' : (string) $url;
	} else {
		if ( '/' === $target[0] && ( ! isset( $target[1] ) || '/' !== $target[1] ) ) {
			$target = home_url( $target );
		}
		$url = (string) wp_validate_redirect( $target, '' );
	}

	if ( '' === $url || ( '' !== $source_norm && wcdpr_normalize( wcdpr_relative_path( $url ) ) === $source_norm ) ) {
		return '';
	}
	return esc_url_raw( $url );
}

/* =================================================================================================
 * Registry writes and lifecycle (captured before, finalized after a successful WordPress mutation)
 * ============================================================================================== */

/**
 * Idempotent upsert of an automatic entry. Never overwrites an administrator (manual) entry.
 */
function wcdpr_upsert( string $path, int $product_id, string $slug, array $chain, string $state ): bool {
	global $wpdb;

	if ( ! wcdpr_ready() || '' === $path ) {
		return false;
	}

	$now  = current_time( 'mysql', true );
	$prev = $wpdb->suppress_errors( true );
	$res  = $wpdb->query(
		$wpdb->prepare(
			'INSERT INTO ' . wcdpr_table() . " (path_hash, path, product_id, slug, term_ids, state, method, created, updated)
			VALUES (%s, %s, %d, %s, %s, %s, 'registry', %s, %s)
			ON DUPLICATE KEY UPDATE
				product_id = IF(method = 'manual', product_id, VALUES(product_id)),
				slug = IF(method = 'manual', slug, VALUES(slug)),
				term_ids = IF(method = 'manual', term_ids, VALUES(term_ids)),
				state = IF(method = 'manual', state, VALUES(state)),
				method = IF(method = 'manual', method, 'registry'),
				updated = VALUES(updated)",
			md5( wcdpr_normalize( $path ) ),
			$path,
			$product_id,
			$slug,
			implode( ',', $chain ),
			$state,
			$now,
			$now
		)
	);
	$ok = false !== $res && '' === (string) $wpdb->last_error;
	$wpdb->suppress_errors( $prev );

	return $ok;
}

/**
 * Records the URL(s) of a product. Returns false if a write failed.
 */
function wcdpr_record( int $product_id, string $slug, string $state, string $public_url = '' ): bool {
	if ( '' === $slug || ! function_exists( 'wc_get_permalink_structure' ) ) {
		return true; // Nothing to record.
	}

	[ $path, $chain ] = wcdpr_product_path( $product_id, $slug );
	$paths            = [ $path ];
	if ( '' !== $public_url ) {
		$paths[] = wcdpr_relative_path( $public_url );
	}

	$ok = true;
	foreach ( array_unique( array_filter( $paths ) ) as $p ) {
		$ok = wcdpr_upsert( $p, $product_id, $slug, $chain, $state ) && $ok;
	}
	return $ok;
}

$GLOBALS['wcdpr_pending'] = [];

add_action(
	'wp_trash_post',
	static function ( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( $post && 'product' === $post->post_type && 'publish' === $post->post_status ) {
			// Capture the real public permalink BEFORE the mutation…
			$GLOBALS['wcdpr_pending'][ (int) $post_id ] = [ $post->post_name, (string) get_permalink( $post ) ];
		}
	}
);

add_action(
	'trashed_post',
	static function ( $post_id ): void {
		// …and record only after the trash succeeded.
		$pending = $GLOBALS['wcdpr_pending'][ (int) $post_id ] ?? null;
		unset( $GLOBALS['wcdpr_pending'][ (int) $post_id ] );
		if ( $pending ) {
			wcdpr_record( (int) $post_id, $pending[0], 'trashed', $pending[1] );
		}
	}
);

add_action(
	'transition_post_status',
	static function ( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || $new_status === $old_status ) {
			return;
		}
		wcdpr_bump_cache();

		if ( 'publish' === $new_status && wcdpr_ready() ) {
			global $wpdb;
			// Back online: drop automatic entries (administrator entries stay).
			$prev = $wpdb->suppress_errors( true );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . wcdpr_table() . " WHERE product_id = %d AND method = 'registry'", (int) $post->ID ) );
			$wpdb->suppress_errors( $prev );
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
		$post = get_post( (int) $post_id );
		if ( ! $post || 'product' !== $post->post_type ) {
			return;
		}
		$slug = '';
		$url  = '';
		if ( 'publish' === $post->post_status ) {
			$slug = $post->post_name;
			$url  = (string) get_permalink( $post );
		} elseif ( 'trash' === $post->post_status && 'publish' === get_post_meta( (int) $post_id, '_wp_trash_meta_status', true ) ) {
			$slug = (string) get_post_meta( (int) $post_id, '_wp_desired_post_slug', true );
		}
		if ( '' !== $slug && function_exists( 'wc_get_permalink_structure' ) ) {
			// The product's categories are still assigned here; they are detached by the delete.
			[ $path, $chain ] = wcdpr_product_path( (int) $post_id, $slug );
			$GLOBALS['wcdpr_pending'][ 'd' . (int) $post_id ] = [ $slug, $path, $chain, '' !== $url ? wcdpr_relative_path( $url ) : '' ];
		}
	}
);

add_action(
	'deleted_post',
	static function ( $post_id ): void {
		global $wpdb;

		$pending = $GLOBALS['wcdpr_pending'][ 'd' . (int) $post_id ] ?? null;
		unset( $GLOBALS['wcdpr_pending'][ 'd' . (int) $post_id ] );
		if ( ! wcdpr_ready() ) {
			return;
		}

		$prev    = $wpdb->suppress_errors( true );
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . wcdpr_table() . " SET state = 'deleted', updated = %s WHERE product_id = %d AND method = 'registry'",
				current_time( 'mysql', true ),
				(int) $post_id
			)
		);
		$wpdb->suppress_errors( $prev );

		if ( ! $updated && $pending ) {
			// Not recorded before (deleted without trashing, or trashed before the registry existed).
			foreach ( array_unique( array_filter( [ $pending[1], $pending[3] ] ) ) as $path ) {
				wcdpr_upsert( $path, (int) $post_id, $pending[0], $pending[2], 'deleted' );
			}
		}
		wcdpr_bump_cache();
	}
);

// Destination caches depend on stock, categories and permalinks.
add_action( 'woocommerce_product_set_stock_status', 'wcdpr_bump_cache' );
add_action( 'woocommerce_variation_set_stock_status', 'wcdpr_bump_cache' );
add_action( 'created_product_cat', 'wcdpr_bump_cache' );
add_action( 'edited_product_cat', 'wcdpr_bump_cache' );
add_action( 'delete_product_cat', 'wcdpr_bump_cache' );
add_action( 'update_option_woocommerce_permalinks', 'wcdpr_bump_cache' );
add_action(
	'set_object_terms',
	static function ( $object_id, $terms, $tt_ids, $taxonomy ): void {
		if ( in_array( $taxonomy, [ 'product_cat', 'product_visibility' ], true ) ) {
			wcdpr_bump_cache();
		}
	},
	10,
	4
);

/* =================================================================================================
 * Back-fill of products that were already in the Trash (locked, resumable, time-boxed)
 * ============================================================================================== */

function wcdpr_backfill_run( float $seconds = 3.0 ): array {
	global $wpdb;

	if ( 'done' === get_option( 'wcdpr_backfill' ) ) {
		return [ 'state' => 'done' ];
	}
	if ( ! wcdpr_ready() || ! function_exists( 'wc_get_permalink_structure' ) ) {
		return [ 'state' => 'waiting' ];
	}

	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = 'wcdpr_backfill_lock' AND option_value < %d", time() ) );
	$locked = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('wcdpr_backfill_lock', %s, 'no')", (string) ( time() + 120 ) ) );
	wp_cache_delete( 'wcdpr_backfill_lock', 'options' );
	if ( 1 !== (int) $locked ) {
		return [ 'state' => 'busy' ];
	}

	$result = [ 'state' => 'partial' ];
	try {
		$deadline = microtime( true ) + (float) apply_filters( 'wcdpr_backfill_seconds', $seconds );
		$batch    = max( 1, (int) apply_filters( 'wcdpr_backfill_batch', 100 ) );
		$after    = (int) get_option( 'wcdpr_backfill', 0 );

		do {
			do_action( 'wcdpr_backfill_before_batch' );
			$prev = $wpdb->suppress_errors( true );
			$ids  = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_wp_trash_meta_status' AND s.meta_value = 'publish'
					WHERE p.post_type = 'product' AND p.post_status = 'trash' AND p.ID > %d
					ORDER BY p.ID ASC LIMIT %d",
					$after,
					$batch
				)
			);
			$error = (string) $wpdb->last_error;
			$wpdb->suppress_errors( $prev );

			if ( '' !== $error ) {
				update_option( 'wcdpr_backfill_error', $error, false );
				$result = [ 'state' => 'error', 'error' => $error ];
				break;
			}

			foreach ( (array) $ids as $id ) {
				$slug = (string) get_post_meta( (int) $id, '_wp_desired_post_slug', true );
				if ( ! wcdpr_record( (int) $id, $slug, 'trashed' ) ) {
					update_option( 'wcdpr_backfill_error', 'Írási hiba a #' . (int) $id . ' terméknél.', false );
					$result = [ 'state' => 'error', 'error' => 'write failed' ];
					break 2; // Progress stays before the failed product.
				}
				$after = (int) $id;
			}
			update_option( 'wcdpr_backfill', (string) $after, false );
			do_action( 'wcdpr_backfill_after_batch' );

			if ( count( (array) $ids ) < $batch ) {
				update_option( 'wcdpr_backfill', 'done', false );
				delete_option( 'wcdpr_backfill_error' );
				$result = [ 'state' => 'done' ];
				break;
			}
		} while ( microtime( true ) < $deadline );
	} finally {
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name = 'wcdpr_backfill_lock'" );
		wp_cache_delete( 'wcdpr_backfill_lock', 'options' );
	}

	return $result;
}

add_action(
	'admin_init',
	static function (): void {
		if ( wp_doing_ajax() || 'done' === get_option( 'wcdpr_backfill' ) ) {
			return;
		}
		wcdpr_backfill_run( 3.0 );
	}
);

/* =================================================================================================
 * Front end: request scope, resolution, redirect
 * ============================================================================================== */

/**
 * Returns the request context for a redirect candidate, or null when the request is out of scope.
 */
function wcdpr_request_context(): ?array {
	if ( ! is_404() || is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
		return null;
	}
	$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
	if ( 'GET' !== $method && 'HEAD' !== $method ) {
		return null;
	}
	if ( is_feed() || is_search() || is_embed() ) {
		return null;
	}
	foreach ( [ 's', 'wc-ajax', 'rest_route', 'wc-api', 'feed', 'sitemap', 'p', 'page_id', 'preview' ] as $q ) {
		if ( isset( $_GET[ $q ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return null;
		}
	}

	$uri = wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) );
	if ( '' === $uri || strlen( $uri ) > 2048 ) {
		return null;
	}
	$relative = wcdpr_relative_path( $uri );
	if ( '' === $relative || strlen( $relative ) > 1024 ) {
		return null;
	}

	$norm     = wcdpr_normalize( $relative );
	$segments = explode( '/', $norm );
	if ( count( $segments ) > 12 ) {
		return null;
	}

	$reserved = [ 'feed', 'rss', 'rss2', 'atom', 'rdf', 'wp-json', 'wp-admin', 'wp-content', 'wp-includes', 'embed', 'trackback', 'wc-api' ];
	foreach ( $segments as $i => $segment ) {
		if (
			'' === $segment || '.' === $segment || '..' === $segment ||
			false !== strpos( $segment, '.' ) ||                     // Files, assets, images, sitemaps.
			preg_match( '/[\x00-\x1F\x7F<>"\'\\\\]/', $segment ) ||
			in_array( $segment, $reserved, true ) ||
			( 'page' === $segment && isset( $segments[ $i + 1 ] ) && ctype_digit( $segments[ $i + 1 ] ) )
		) {
			return null;
		}
	}

	// Cart, checkout, account (and their endpoints) are never touched.
	if ( function_exists( 'wc_get_page_id' ) ) {
		foreach ( [ 'cart', 'checkout', 'myaccount' ] as $page ) {
			$pid = wc_get_page_id( $page );
			if ( $pid > 0 ) {
				$p = wcdpr_normalize( wcdpr_relative_path( (string) get_permalink( $pid ) ) );
				if ( '' !== $p && ( $norm === $p || 0 === strpos( $norm . '/', $p . '/' ) ) ) {
					return null;
				}
			}
		}
	}

	return [ 'relative' => $relative, 'norm' => $norm, 'segments' => $segments ];
}

/**
 * Registry lookup. Returns the row, null when unknown, or WP_Error when the registry is unavailable.
 */
function wcdpr_lookup( string $norm ) {
	global $wpdb;

	if ( ! wcdpr_ready() ) {
		return new WP_Error( 'wcdpr_not_ready', 'Registry not installed.' );
	}
	$prev = $wpdb->suppress_errors( true );
	$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wcdpr_table() . ' WHERE path_hash = %s', md5( $norm ) ) );
	$err  = (string) $wpdb->last_error;
	$wpdb->suppress_errors( $prev );

	return '' !== $err ? new WP_Error( 'wcdpr_db', $err ) : ( $row ?: null );
}

/**
 * Resolves a request. Returns null (leave the 404), or
 * ['kind' => manual|registry|heuristic, 'status' => int, 'target' => url|'', 'notice' => gone|moved|'', 'row' => object|null].
 */
function wcdpr_resolve( array $ctx, array $settings ): ?array {
	$row = wcdpr_lookup( $ctx['norm'] );

	// Fail safe: if the registry cannot be read, never let a guess override an administrator entry.
	if ( is_wp_error( $row ) ) {
		return null;
	}

	if ( $row ) {
		if ( ! (int) $row->enabled ) {
			return null; // Explicitly disabled: the 404 stays.
		}
		if ( 'manual' === $row->method ) {
			$status = in_array( (int) $row->status, [ 301, 302, 410 ], true ) ? (int) $row->status : 301;
			$target = 410 === $status ? '' : wcdpr_validate_target( (string) $row->target, $ctx['norm'] );
			if ( '' === $target ) {
				$chain  = array_filter( array_map( 'intval', explode( ',', (string) $row->term_ids ) ) );
				$target = 410 === $status ? '' : wcdpr_target_for_chain( $chain, 1 );
			}
			return [ 'kind' => 'manual', 'status' => $status, 'target' => $target, 'notice' => '', 'row' => $row ];
		}

		$chain      = array_filter( array_map( 'intval', explode( ',', (string) $row->term_ids ) ) );
		$restorable = in_array( $row->state, [ 'trashed', 'unpublished' ], true );
		$status     = in_array( (int) $row->status, [ 301, 302, 410 ], true ) ? (int) $row->status : ( $restorable ? 302 : 301 );
		$target     = 410 === $status ? '' : wcdpr_target_for_chain( $chain, 1 );
		if ( '' === $target && ! $restorable ) {
			$status = 410; // Confirmed gone and nothing related left.
		}
		return [ 'kind' => 'registry', 'status' => $status, 'target' => $target, 'notice' => 'gone', 'row' => $row ];
	}

	if ( ! $settings['heuristic'] ) {
		return null;
	}
	$h = wcdpr_heuristic_resolve( $ctx['segments'], $settings );
	if ( '' === $h['target'] ) {
		if ( $h['product_like'] ) {
			wcdpr_stat_unresolved( $ctx['relative'] );
		}
		return null;
	}
	return [ 'kind' => 'heuristic', 'status' => $settings['heuristic_status'], 'target' => $h['target'], 'notice' => 'moved', 'row' => null ];
}

/**
 * Allow-listed marketing parameters of the current request, validated and encoded.
 */
function wcdpr_marketing_params( array $settings ): array {
	$allowed = array_filter( array_map( 'trim', explode( ',', strtolower( (string) $settings['params'] ) ) ) );
	$allowed = (array) apply_filters( 'wcdpr_allowed_params', $allowed );
	$out     = [];

	foreach ( $_GET as $key => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key = (string) $key;
		if ( ! is_scalar( $value ) || ! preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', $key ) ) {
			continue;
		}
		$lower = strtolower( $key );
		$ok    = false;
		foreach ( $allowed as $name ) {
			if ( $name === $lower || ( '*' === substr( $name, -1 ) && strlen( $name ) > 1 && 0 === strpos( $lower, substr( $name, 0, -1 ) ) ) ) {
				$ok = true;
				break;
			}
		}
		$value = wp_unslash( (string) $value );
		if ( ! $ok || strlen( $value ) > 512 || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			continue;
		}
		$out[ $key ] = rawurlencode( $value );
		if ( count( $out ) >= 20 ) {
			break;
		}
	}
	return $out;
}

add_action(
	'template_redirect',
	static function (): void {
		if ( ! function_exists( 'wc_get_permalink_structure' ) ) {
			return;
		}
		$ctx = wcdpr_request_context();
		if ( ! $ctx ) {
			return;
		}

		$settings = wcdpr_settings();
		$res      = wcdpr_resolve( $ctx, $settings );
		if ( ! $res ) {
			return;
		}

		$row    = $res['row'] ?: (object) [ 'state' => 'heuristic', 'path' => $ctx['relative'], 'method' => 'heuristic' ];
		$target = '' !== $res['target'] ? (string) apply_filters( 'wc_deleted_product_redirect_target', $res['target'], $row ) : '';

		if ( '' === $target ) {
			if ( 410 === $res['status'] ) {
				status_header( 410 ); // The theme's 404 page is shown with "410 Gone".
				nocache_headers();
				wcdpr_stat( $res['kind'], $res['row'] );
			}
			return;
		}

		// Internal destinations only; no loops back to the requested path.
		$target = (string) wp_validate_redirect( $target, '' );
		if ( '' === $target || wcdpr_normalize( wcdpr_relative_path( $target ) ) === $ctx['norm'] ) {
			return;
		}

		$params = wcdpr_marketing_params( $settings );
		if ( $params ) {
			$target = add_query_arg( $params, $target );
		}
		if ( $res['notice'] && $settings['notice'] ) {
			$target .= '#wcdpr-' . $res['notice'];
		}

		$status = in_array( $res['status'], [ 301, 302 ], true ) ? $res['status'] : 302;
		if ( wp_safe_redirect( $target, $status, 'WC Deleted Product Redirect' ) ) {
			// Never publicly cached; responses carrying click identifiers are not stored at all.
			header( 'Cache-Control: ' . ( 301 === $status && ! $params ? 'private, max-age=3600' : 'private, no-store' ) );
			wcdpr_stat( $res['kind'], $res['row'] );
			exit;
		}
	},
	20 // After WordPress' redirect_canonical (priority 10).
);

/* =================================================================================================
 * Destination notice (fragment based: same cached HTML for everyone, no cookies)
 * ============================================================================================== */

function wcdpr_notice_texts(): array {
	$hu = 0 === strpos( (string) determine_locale(), 'hu' );
	return (array) apply_filters(
		'wcdpr_notice_texts',
		[
			'gone'  => $hu
				? 'A keresett termék már nem elérhető. Tekintse meg hasonló, jelenleg megvásárolható termékeinket!'
				: __( 'The product you were looking for is no longer available. Here are some similar products that are currently available.', 'wcdpr' ),
			'moved' => $hu
				? 'A keresett oldal nem található. Tekintse meg ebben a kategóriában jelenleg megvásárolható termékeinket!'
				: __( 'The page you were looking for could not be found. Here are products from this category that are currently available.', 'wcdpr' ),
			'close' => $hu ? 'Bezárás' : __( 'Close', 'wcdpr' ),
		]
	);
}

add_action(
	'wp_footer',
	static function (): void {
		if ( ! function_exists( 'is_product_category' ) || ! is_product_category() || ! wcdpr_settings()['notice'] ) {
			return;
		}
		$texts = wcdpr_notice_texts();
		?>
		<script id="wcdpr-notice">
		(function () {
			var texts = { '#wcdpr-gone': <?php echo wp_json_encode( (string) $texts['gone'] ); ?>, '#wcdpr-moved': <?php echo wp_json_encode( (string) $texts['moved'] ); ?> };
			var text = texts[window.location.hash];
			if (!text) { return; }
			var box = document.createElement('div');
			box.className = 'woocommerce-info wcdpr-notice';
			box.setAttribute('role', 'status');
			box.style.position = 'relative';
			box.textContent = text;
			var close = document.createElement('button');
			close.type = 'button';
			close.setAttribute('aria-label', <?php echo wp_json_encode( (string) ( $texts['close'] ?? 'Close' ) ); ?>);
			close.textContent = '×';
			close.style.cssText = 'position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:0;font-size:20px;cursor:pointer;line-height:1;';
			close.onclick = function () { box.remove(); };
			box.appendChild(close);
			var anchor = document.querySelector('.woocommerce-notices-wrapper') || document.querySelector('.products') || document.querySelector('main');
			if (anchor && anchor.classList.contains('woocommerce-notices-wrapper')) { anchor.appendChild(box); }
			else if (anchor && anchor.parentNode) { anchor.parentNode.insertBefore(box, anchor); }
			if (window.history && history.replaceState) { history.replaceState(null, '', window.location.pathname + window.location.search); }
		})();
		</script>
		<?php
	},
	99
);

/* =================================================================================================
 * Observability (sampled, bounded; no IPs, user agents or query strings are stored)
 * ============================================================================================== */

function wcdpr_sample_weight(): int {
	$rate = max( 1, (int) apply_filters( 'wcdpr_stats_sample_rate', 10 ) );
	return 1 === wp_rand( 1, $rate ) ? $rate : 0;
}

function wcdpr_stat( string $kind, $row ): void {
	global $wpdb;

	$settings = wcdpr_settings();
	$weight   = $settings['stats'] ? wcdpr_sample_weight() : 0;
	if ( ! $weight ) {
		return;
	}

	if ( $row && isset( $row->path_hash ) ) {
		$prev = $wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . wcdpr_table() . ' SET hits = hits + %d, last_hit = %s WHERE path_hash = %s', $weight, current_time( 'mysql', true ), $row->path_hash ) );
		$wpdb->suppress_errors( $prev );
	}

	$daily = get_option( 'wcdpr_daily', [] );
	$daily = is_array( $daily ) ? $daily : [];
	$day   = gmdate( 'Y-m-d' );
	$daily[ $day ][ $kind ] = (int) ( $daily[ $day ][ $kind ] ?? 0 ) + $weight;
	$limit = gmdate( 'Y-m-d', time() - $settings['retention_days'] * DAY_IN_SECONDS );
	foreach ( array_keys( $daily ) as $d ) {
		if ( $d < $limit ) {
			unset( $daily[ $d ] );
		}
	}
	update_option( 'wcdpr_daily', $daily, false );
}

function wcdpr_stat_unresolved( string $path ): void {
	$settings = wcdpr_settings();
	$weight   = $settings['stats'] ? wcdpr_sample_weight() : 0;
	if ( ! $weight ) {
		return;
	}

	$list = get_option( 'wcdpr_unresolved', [] );
	$list = is_array( $list ) ? $list : [];
	$key  = substr( $path, 0, 300 );
	$list[ $key ] = [ (int) ( $list[ $key ][0] ?? 0 ) + $weight, time() ];

	$cutoff = time() - $settings['retention_days'] * DAY_IN_SECONDS;
	$list   = array_filter( $list, static fn ( $v ) => $v[1] >= $cutoff );
	if ( count( $list ) > 200 ) {
		uasort( $list, static fn ( $a, $b ) => $b[1] <=> $a[1] );
		$list = array_slice( $list, 0, 200, true );
	}
	update_option( 'wcdpr_unresolved', $list, false );
}

/* =================================================================================================
 * Historical URL import (no remote fetches; URLs are extracted as text, so no XML parser / XXE)
 * ============================================================================================== */

function wcdpr_extract_urls( string $text ): array {
	$text = html_entity_decode( str_replace( [ '<![CDATA[', ']]>' ], ' ', $text ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
	preg_match_all( '#https?://[^\s<>"\',;|]+#i', $text, $absolute );
	preg_match_all( '#(?:^|[\s,;"\'])(/[^\s<>"\',;|]+)#m', $text, $relative );
	$urls = array_merge( $absolute[0], $relative[1] );
	return array_slice( array_values( array_unique( array_map( 'trim', $urls ) ) ), 0, 10000 );
}

/**
 * Classifies one imported URL: new | live | exists | manual | external | invalid | not_product.
 */
function wcdpr_classify_import( string $url ): array {
	$host  = wp_parse_url( $url, PHP_URL_HOST );
	$home  = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
	$hosts = (array) apply_filters( 'wcdpr_import_hosts', [ $home, 'www.' . preg_replace( '/^www\./', '', $home ), preg_replace( '/^www\./', '', $home ) ] );
	if ( null !== $host && ! in_array( strtolower( (string) $host ), array_map( 'strtolower', $hosts ), true ) ) {
		return [ 'class' => 'external' ];
	}

	$relative = wcdpr_relative_path( $url );
	$norm     = wcdpr_normalize( $relative );
	$segments = '' === $norm ? [] : explode( '/', $norm );
	if ( ! $segments || strlen( $relative ) > 1024 || count( $segments ) > 12 ) {
		return [ 'class' => 'invalid' ];
	}
	foreach ( $segments as $segment ) {
		if ( '' === $segment || '..' === $segment || false !== strpos( $segment, '.' ) || preg_match( '/[\x00-\x1F\x7F<>"\'\\\\]/', $segment ) ) {
			return [ 'class' => 'invalid' ];
		}
	}

	$rest = wcdpr_split_product_path( $segments );
	if ( null === $rest ) {
		return [ 'class' => 'not_product' ];
	}

	$slug = sanitize_title( (string) end( $rest ) );
	$live = get_page_by_path( $slug, OBJECT, 'product' );
	if ( $live && 'publish' === $live->post_status ) {
		return [ 'class' => 'live' ];
	}

	$row = wcdpr_lookup( $norm );
	if ( is_wp_error( $row ) ) {
		return [ 'class' => 'error' ];
	}
	if ( $row ) {
		return [ 'class' => 'manual' === $row->method ? 'manual' : 'exists' ];
	}

	$chain = wcdpr_prefix_chain( array_slice( $rest, 0, -1 ) );
	return [ 'class' => 'new', 'path' => $relative, 'slug' => $slug, 'chain' => $chain ];
}

function wcdpr_import_key(): string {
	return 'wcdpr_import_' . get_current_user_id();
}

/* =================================================================================================
 * Administration: WooCommerce → Törölt termék-URL-ek
 * ============================================================================================== */

function wcdpr_admin_url( array $args = [] ): string {
	return add_query_arg( array_merge( [ 'page' => 'wc-deleted-product-urls' ], $args ), admin_url( 'admin.php' ) );
}

function wcdpr_admin_guard( string $action ): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'Nincs jogosultság.', 'wcdpr' ), 403 );
	}
	check_admin_referer( $action );
}

function wcdpr_back( array $args ): void {
	wp_safe_redirect( wcdpr_admin_url( $args ) );
	exit;
}

/**
 * Current answer for a registry row, for the admin list and the export.
 */
function wcdpr_preview_row( $row ): string {
	if ( ! (int) $row->enabled ) {
		return '404 (kikapcsolva)';
	}
	$chain = array_filter( array_map( 'intval', explode( ',', (string) $row->term_ids ) ) );
	if ( 'manual' === $row->method ) {
		if ( 410 === (int) $row->status ) {
			return '410';
		}
		$target = wcdpr_validate_target( (string) $row->target ) ?: wcdpr_target_for_chain( $chain, 1 );
		return '' !== $target ? ( (int) $row->status ?: 301 ) . ' → ' . $target : '404';
	}
	$restorable = in_array( $row->state, [ 'trashed', 'unpublished' ], true );
	$status     = (int) $row->status ?: ( $restorable ? 302 : 301 );
	$target     = 410 === $status ? '' : wcdpr_target_for_chain( $chain, 1 );
	return '' !== $target ? $status . ' → ' . $target : ( $restorable ? '404' : '410' );
}

add_action(
	'admin_post_wcdpr_save_settings',
	static function (): void {
		wcdpr_admin_guard( 'wcdpr_save_settings' );
		$params = sanitize_text_field( wp_unslash( (string) ( $_POST['params'] ?? '' ) ) );
		$params = implode( ',', array_filter( array_map( static fn ( $p ) => preg_replace( '/[^a-z0-9_\-*]/', '', strtolower( trim( $p ) ) ), explode( ',', $params ) ) ) );
		update_option(
			'wcdpr_settings',
			[
				'heuristic'             => empty( $_POST['heuristic'] ) ? 0 : 1,
				'heuristic_status'      => 301 === (int) ( $_POST['heuristic_status'] ?? 302 ) ? 301 : 302,
				'heuristic_min_depth'   => max( 1, min( 5, (int) ( $_POST['heuristic_min_depth'] ?? 2 ) ) ),
				'heuristic_max_unknown' => max( 1, min( 5, (int) ( $_POST['heuristic_max_unknown'] ?? 3 ) ) ),
				'notice'                => empty( $_POST['notice'] ) ? 0 : 1,
				'stats'                 => empty( $_POST['stats'] ) ? 0 : 1,
				'retention_days'        => max( 1, min( 365, (int) ( $_POST['retention_days'] ?? 30 ) ) ),
				'params'                => '' !== $params ? $params : wcdpr_defaults()['params'],
			],
			false
		);
		wcdpr_bump_cache();
		wcdpr_back( [ 'tab' => 'settings', 'msg' => 'saved' ] );
	}
);

add_action(
	'admin_post_wcdpr_save_redirect',
	static function (): void {
		global $wpdb;
		wcdpr_admin_guard( 'wcdpr_save_redirect' );

		$source = (string) wp_unslash( $_POST['source'] ?? '' );
		$norm   = wcdpr_normalize( wcdpr_relative_path( $source ) );
		if ( '' === $norm || strlen( $norm ) > 1024 || preg_match( '/[\x00-\x1F\x7F]/', $norm ) ) {
			wcdpr_back( [ 'tab' => 'redirects', 'msg' => 'bad_source' ] );
		}

		$status = (int) ( $_POST['status'] ?? 0 );
		$status = in_array( $status, [ 0, 301, 302, 410 ], true ) ? $status : 0;
		$raw    = trim( (string) wp_unslash( $_POST['target'] ?? '' ) );
		$term   = (int) ( $_POST['target_term'] ?? 0 );
		$target = $term > 0 ? 'term:' . $term : $raw;

		if ( '' !== $target ) {
			if ( '' === wcdpr_validate_target( $target, $norm ) ) {
				wcdpr_back( [ 'tab' => 'redirects', 'msg' => 'bad_target' ] );
			}
			// No chains: the target must not itself be a redirect source.
			if ( 0 !== strpos( $target, 'term:' ) ) {
				$t_row = wcdpr_lookup( wcdpr_normalize( wcdpr_relative_path( wcdpr_validate_target( $target ) ) ) );
				if ( $t_row && ! is_wp_error( $t_row ) && (int) $t_row->enabled ) {
					wcdpr_back( [ 'tab' => 'redirects', 'msg' => 'chain' ] );
				}
			}
		}

		$existing = wcdpr_lookup( $norm );
		if ( is_wp_error( $existing ) ) {
			wcdpr_back( [ 'tab' => 'redirects', 'msg' => 'db' ] );
		}

		$rest   = wcdpr_split_product_path( explode( '/', $norm ) );
		$chain  = $rest ? wcdpr_prefix_chain( array_slice( $rest, 0, -1 ) ) : [];
		$manual = '' !== $target || 410 === $status;
		$now    = current_time( 'mysql', true );
		$data   = [
			'target'  => $target,
			'status'  => $status,
			'enabled' => empty( $_POST['disabled'] ) ? 1 : 0,
			'updated' => $now,
		];

		if ( $existing ) {
			if ( $manual ) {
				$data['method'] = 'manual';
			} elseif ( 'manual' === $existing->method ) {
				$data['method'] = 'import'; // Back to automatic resolution from the stored path.
				$data['state']  = 'historical';
			}
			$ok = false !== $wpdb->update( wcdpr_table(), $data, [ 'path_hash' => $existing->path_hash ] );
		} else {
			$ok = false !== $wpdb->insert(
				wcdpr_table(),
				array_merge(
					$data,
					[
						'path_hash' => md5( $norm ),
						'path'      => wcdpr_relative_path( $source ),
						'term_ids'  => implode( ',', $chain ),
						'state'     => 'historical',
						'method'    => $manual ? 'manual' : 'import',
						'created'   => $now,
					]
				)
			);
		}
		wcdpr_back( [ 'tab' => 'redirects', 'msg' => $ok ? 'saved' : 'db' ] );
	}
);

add_action(
	'admin_post_wcdpr_row_action',
	static function (): void {
		global $wpdb;
		wcdpr_admin_guard( 'wcdpr_row_action' );

		$hash = preg_replace( '/[^a-f0-9]/', '', (string) ( $_REQUEST['hash'] ?? '' ) );
		$do   = sanitize_key( $_REQUEST['do'] ?? '' );
		if ( 32 !== strlen( $hash ) ) {
			wcdpr_back( [ 'tab' => 'redirects', 'msg' => 'bad_source' ] );
		}
		if ( 'delete' === $do ) {
			$ok = false !== $wpdb->delete( wcdpr_table(), [ 'path_hash' => $hash ] );
		} else {
			$ok = false !== $wpdb->update( wcdpr_table(), [ 'enabled' => 'enable' === $do ? 1 : 0, 'updated' => current_time( 'mysql', true ) ], [ 'path_hash' => $hash ] );
		}
		wcdpr_back( [ 'tab' => 'redirects', 'msg' => $ok ? 'saved' : 'db' ] );
	}
);

add_action(
	'admin_post_wcdpr_export',
	static function (): void {
		global $wpdb;
		wcdpr_admin_guard( 'wcdpr_export' );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="deleted-product-redirects-' . gmdate( 'Ymd-His' ) . '.csv"' );

		$cell = static fn ( $v ) => preg_match( '/^[=+\-@\t]/', (string) $v ) ? "'" . $v : (string) $v; // CSV formula injection.
		$out  = fopen( 'php://output', 'w' );
		fputcsv( $out, [ 'path', 'method', 'state', 'enabled', 'status', 'target', 'term_ids', 'hits', 'last_hit', 'updated', 'answer_now' ] );

		$offset = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wcdpr_table() . ' ORDER BY path_hash LIMIT 500 OFFSET %d', $offset ) );
			foreach ( (array) $rows as $r ) {
				fputcsv( $out, array_map( $cell, [ '/' . $r->path . '/', $r->method, $r->state, $r->enabled, $r->status, $r->target, $r->term_ids, $r->hits, $r->last_hit, $r->updated, wcdpr_preview_row( $r ) ] ) );
			}
			$offset += 500;
		} while ( count( (array) $rows ) === 500 );

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
);

add_action(
	'admin_post_wcdpr_backfill_retry',
	static function (): void {
		wcdpr_admin_guard( 'wcdpr_backfill_retry' );
		if ( ! wcdpr_ready() ) {
			wcdpr_install();
		}
		if ( 'done' !== get_option( 'wcdpr_backfill' ) ) {
			wcdpr_backfill_run( 15.0 );
		}
		wcdpr_back( [ 'tab' => 'overview', 'msg' => 'retried' ] );
	}
);

add_action(
	'admin_post_wcdpr_import_preview',
	static function (): void {
		wcdpr_admin_guard( 'wcdpr_import_preview' );

		$text = (string) wp_unslash( $_POST['urls'] ?? '' );
		if ( ! empty( $_FILES['file']['tmp_name'] ) && is_uploaded_file( $_FILES['file']['tmp_name'] ) ) {
			$ext = strtolower( pathinfo( (string) $_FILES['file']['name'], PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, [ 'txt', 'csv', 'tsv', 'xml' ], true ) || (int) $_FILES['file']['size'] > 5 * MB_IN_BYTES ) {
				wcdpr_back( [ 'tab' => 'import', 'msg' => 'bad_file' ] );
			}
			$text .= "\n" . (string) file_get_contents( $_FILES['file']['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		if ( strlen( $text ) > 5 * MB_IN_BYTES ) {
			wcdpr_back( [ 'tab' => 'import', 'msg' => 'bad_file' ] );
		}

		$counts = [];
		$items  = [];
		$sample = [];
		foreach ( wcdpr_extract_urls( $text ) as $url ) {
			$c                         = wcdpr_classify_import( $url );
			$counts[ $c['class'] ]     = (int) ( $counts[ $c['class'] ] ?? 0 ) + 1;
			if ( 'new' === $c['class'] ) {
				$items[] = [ $c['path'], $c['slug'], $c['chain'] ];
			}
			if ( count( $sample ) < 100 ) {
				$preview  = 'new' === $c['class'] ? ( wcdpr_target_for_chain( $c['chain'], 1 ) ?: '410' ) : '';
				$sample[] = [ $url, $c['class'], $preview ];
			}
		}

		update_option(
			wcdpr_import_key(),
			[ 'created' => time(), 'items' => $items, 'pos' => 0, 'counts' => $counts, 'sample' => $sample ],
			false
		);
		wcdpr_back( [ 'tab' => 'import', 'msg' => 'previewed' ] );
	}
);

add_action(
	'wp_ajax_wcdpr_import_batch',
	static function (): void {
		global $wpdb;
		check_ajax_referer( 'wcdpr_import_batch', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Nincs jogosultság.', 403 );
		}

		$job = get_option( wcdpr_import_key() );
		if ( ! is_array( $job ) || ! wcdpr_ready() ) {
			wp_send_json_error( 'Nincs előkészített import. Futtass előbb Dry runt.' );
		}

		$deadline = microtime( true ) + 10;
		$max      = max( 1, (int) apply_filters( 'wcdpr_import_batch', 500 ) );
		$total    = count( $job['items'] );
		$pos      = (int) $job['pos'];
		$start    = $pos;
		$added    = 0;
		$error    = null;

		while ( $pos < $total && $pos - $start < $max && microtime( true ) < $deadline ) {
			[ $path, $slug, $chain ] = $job['items'][ $pos ];
			$now                     = current_time( 'mysql', true );
			$prev                    = $wpdb->suppress_errors( true );
			$res                     = $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO ' . wcdpr_table() . " (path_hash, path, product_id, slug, term_ids, state, method, created, updated)
					VALUES (%s, %s, 0, %s, %s, 'historical', 'import', %s, %s)",
					md5( wcdpr_normalize( $path ) ),
					$path,
					$slug,
					implode( ',', array_map( 'intval', (array) $chain ) ),
					$now,
					$now
				)
			);
			$err                     = (string) $wpdb->last_error;
			$wpdb->suppress_errors( $prev );

			if ( false === $res || '' !== $err ) {
				$error = 'Adatbázis-hiba: ' . $err;
				break;
			}
			$added += (int) $res; // 0 when the URL appeared in the meantime (idempotent).
			$pos++;
		}

		$job['pos'] = $pos;
		update_option( wcdpr_import_key(), $job, false );
		wp_send_json_success( [ 'processed' => $pos, 'total' => $total, 'added' => $added, 'done' => ! $error && $pos >= $total, 'error' => $error ] );
	}
);

add_action(
	'admin_menu',
	static function (): void {
		add_submenu_page( 'woocommerce', 'Törölt termék-URL-ek', 'Törölt termék-URL-ek', 'manage_woocommerce', 'wc-deleted-product-urls', 'wcdpr_admin_page' );
	}
);

function wcdpr_admin_page(): void {
	global $wpdb;

	$tab  = sanitize_key( $_GET['tab'] ?? 'overview' );
	$msgs = [
		'saved'      => [ 'success', 'Mentve.' ],
		'retried'    => [ 'success', 'Visszamenőleges feldolgozás lefuttatva.' ],
		'previewed'  => [ 'success', 'Dry run kész, semmi nem változott. Ellenőrizd az eredményt, majd indítsd az importot.' ],
		'bad_source' => [ 'error', 'Érvénytelen forrás-URL.' ],
		'bad_target' => [ 'error', 'Érvénytelen cél: csak a saját webhely címe vagy egy termékkategória adható meg.' ],
		'chain'      => [ 'error', 'A cél maga is egy átirányítás forrása; láncot nem hozunk létre.' ],
		'bad_file'   => [ 'error', 'Csak TXT, CSV, TSV vagy XML fájl, legfeljebb 5 MB.' ],
		'db'         => [ 'error', 'Adatbázis-hiba, a művelet nem történt meg.' ],
	];
	$msg  = sanitize_key( $_GET['msg'] ?? '' );
	$tabs = [ 'overview' => 'Áttekintés', 'redirects' => 'Átirányítások', 'import' => 'Import', 'settings' => 'Beállítások' ];
	echo '<div class="wrap"><h1>Törölt termék-URL-ek</h1>';
	if ( isset( $msgs[ $msg ] ) ) {
		printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $msgs[ $msg ][0] ), esc_html( $msgs[ $msg ][1] ) );
	}
	echo '<nav class="nav-tab-wrapper">';
	foreach ( $tabs as $key => $label ) {
		printf( '<a class="nav-tab%s" href="%s">%s</a>', $key === $tab ? ' nav-tab-active' : '', esc_url( wcdpr_admin_url( [ 'tab' => $key ] ) ), esc_html( $label ) );
	}
	echo '</nav>';

	$settings = wcdpr_settings();

	if ( 'settings' === $tab ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcdpr-settings">
			<input type="hidden" name="action" value="wcdpr_save_settings">
			<?php wp_nonce_field( 'wcdpr_save_settings' ); ?>
			<table class="form-table">
				<tr><th>Régi URL-ek felismerése</th><td><label><input type="checkbox" name="heuristic" value="1" <?php checked( (bool) ( ( (array) get_option( 'wcdpr_settings', [] ) )['heuristic'] ?? 1 ) ); ?>> Nem rögzített, régi termék-URL-ek átirányítása a legközelebbi kategóriára</label></td></tr>
				<tr><th>Státuszkód (felismert régi URL)</th><td><select name="heuristic_status"><option value="302" <?php selected( $settings['heuristic_status'], 302 ); ?>>302 – ideiglenes (ajánlott)</option><option value="301" <?php selected( $settings['heuristic_status'], 301 ); ?>>301 – végleges</option></select></td></tr>
				<tr><th>Legalább ilyen mély kategóriára</th><td><input type="number" min="1" max="5" name="heuristic_min_depth" value="<?php echo (int) $settings['heuristic_min_depth']; ?>"> <span class="description">2 = pl. Bútorok › Fotelek; a főkategória túl általános.</span></td></tr>
				<tr><th>Legfeljebb ennyi ismeretlen szint</th><td><input type="number" min="1" max="5" name="heuristic_max_unknown" value="<?php echo (int) $settings['heuristic_max_unknown']; ?>"> <span class="description">A termék slugja is beleszámít.</span></td></tr>
				<tr><th>Tájékoztató sáv</th><td><label><input type="checkbox" name="notice" value="1" <?php checked( $settings['notice'] ); ?>> Üzenet a célkategória oldalán (csak átirányítás után)</label></td></tr>
				<tr><th>Statisztika</th><td><label><input type="checkbox" name="stats" value="1" <?php checked( $settings['stats'] ); ?>> Mintavételes találatszámlálás</label> &nbsp; Megőrzés: <input type="number" min="1" max="365" name="retention_days" value="<?php echo (int) $settings['retention_days']; ?>"> nap</td></tr>
				<tr><th>Továbbvitt paraméterek</th><td><input type="text" class="large-text" name="params" value="<?php echo esc_attr( $settings['params'] ); ?>"><p class="description">Vesszővel elválasztva; a <code>utm_*</code> minden utm_ paramétert enged. Más paraméter (pl. add-to-cart) sosem kerül át.</p></td></tr>
			</table>
			<?php submit_button( 'Mentés' ); ?>
		</form>
		<?php
	} elseif ( 'import' === $tab ) {
		$job = get_option( wcdpr_import_key() );
		?>
		<p>Régi termék-URL-ek felvétele listából: Search Console-export, régi Google / Meta / Árukereső feed, CSV vagy egyszerű lista. A fájlból csak a saját webhely termék-URL-jei kerülnek feldolgozásra; távoli címeket nem töltünk le.</p>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcdpr-import-form">
			<input type="hidden" name="action" value="wcdpr_import_preview">
			<?php wp_nonce_field( 'wcdpr_import_preview' ); ?>
			<p><textarea name="urls" rows="6" class="large-text" placeholder="https://…/shop/kategoria/termek/"></textarea></p>
			<p><input type="file" name="file" accept=".txt,.csv,.tsv,.xml"> (TXT, CSV, TSV, XML, max. 5 MB)</p>
			<?php submit_button( 'Dry run', 'secondary' ); ?>
		</form>
		<?php if ( is_array( $job ) ) : ?>
			<h2>Utolsó Dry run</h2>
			<table class="widefat striped" style="max-width:600px;"><tbody>
				<?php
				$labels = [ 'new' => 'Új, felvehető', 'live' => 'Élő termék (kihagyva)', 'exists' => 'Már szerepel (kihagyva)', 'manual' => 'Kézi átirányítás (érintetlen)', 'external' => 'Más domain (elutasítva)', 'invalid' => 'Érvénytelen (elutasítva)', 'not_product' => 'Nem termék-URL (kihagyva)', 'error' => 'Adatbázis-hiba' ];
				foreach ( $labels as $k => $l ) {
					printf( '<tr><td>%s</td><td>%d</td></tr>', esc_html( $l ), (int) ( $job['counts'][ $k ] ?? 0 ) );
				}
				?>
			</tbody></table>
			<p><button class="button button-primary" id="wcdpr-import-run" <?php disabled( (int) $job['pos'] >= count( $job['items'] ) ); ?>>Import indítása (<?php echo (int) ( count( $job['items'] ) - (int) $job['pos'] ); ?> URL)</button> <span id="wcdpr-import-progress"><?php echo (int) $job['pos']; ?> / <?php echo (int) count( $job['items'] ); ?></span></p>
			<table class="widefat striped"><thead><tr><th>URL</th><th>Besorolás</th><th>Ide fog vinni</th></tr></thead><tbody>
				<?php foreach ( $job['sample'] as $s ) : ?>
					<tr><td><code><?php echo esc_html( $s[0] ); ?></code></td><td><?php echo esc_html( $labels[ $s[1] ] ?? $s[1] ); ?></td><td><?php echo esc_html( $s[2] ); ?></td></tr>
				<?php endforeach; ?>
			</tbody></table>
			<script>
			(() => {
				const nonce = '<?php echo esc_js( wp_create_nonce( 'wcdpr_import_batch' ) ); ?>';
				const button = document.getElementById('wcdpr-import-run');
				const progress = document.getElementById('wcdpr-import-progress');
				button.onclick = async () => {
					if (!confirm('Az új URL-ek felvétele a nyilvántartásba. Folytatod?')) return;
					button.disabled = true;
					for (let i = 0; i < 1000; i++) {
						let data;
						try {
							const response = await fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'wcdpr_import_batch', nonce: nonce }) });
							const result = await response.json();
							if (!result.success) throw new Error(result.data || 'Hiba');
							data = result.data;
						} catch (error) {
							progress.textContent += ' – HIBA: ' + error.message + ' (a folytatáshoz töltsd újra az oldalt)';
							return;
						}
						progress.textContent = data.processed + ' / ' + data.total + (data.error ? ' – HIBA: ' + data.error : '');
						if (data.error) return;
						if (data.done) { progress.textContent += ' – KÉSZ!'; return; }
					}
				};
			})();
			</script>
		<?php endif; ?>
		<?php
	} elseif ( 'redirects' === $tab ) {
		$search  = sanitize_text_field( wp_unslash( (string) ( $_GET['q'] ?? '' ) ) );
		$method  = sanitize_key( $_GET['method'] ?? '' );
		$edit    = preg_replace( '/[^a-f0-9]/', '', (string) ( $_GET['edit'] ?? '' ) );
		$paged   = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
		$where   = [ '1=1' ];
		$args    = [];
		if ( '' !== $search ) {
			$where[] = 'path LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( wcdpr_normalize( $search ) ) . '%';
		}
		if ( in_array( $method, [ 'registry', 'manual', 'import' ], true ) ) {
			$where[] = 'method = %s';
			$args[]  = $method;
		}
		if ( 'disabled' === $method ) {
			$where[] = 'enabled = 0';
		}
		$sql   = 'SELECT * FROM ' . wcdpr_table() . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY updated DESC LIMIT 50 OFFSET ' . ( ( $paged - 1 ) * 50 );
		$rows  = wcdpr_rows( $sql, $args );
		$erow  = 32 === strlen( $edit ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wcdpr_table() . ' WHERE path_hash = %s', $edit ) ) : null;
		$prefill = sanitize_text_field( wp_unslash( (string) ( $_GET['source'] ?? '' ) ) );
		?>
		<h2><?php echo $erow ? 'Átirányítás szerkesztése' : 'Új kézi átirányítás'; ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcdpr-redirect-form">
			<input type="hidden" name="action" value="wcdpr_save_redirect">
			<?php wp_nonce_field( 'wcdpr_save_redirect' ); ?>
			<table class="form-table">
				<tr><th>Forrás (régi URL)</th><td><input type="text" class="large-text" name="source" value="<?php echo esc_attr( $erow ? '/' . $erow->path . '/' : $prefill ); ?>" <?php echo $erow ? 'readonly' : ''; ?> placeholder="/shop/kategoria/regi-termek/"></td></tr>
				<tr><th>Cél URL</th><td><input type="text" class="large-text" name="target" value="<?php echo esc_attr( $erow && 0 !== strpos( (string) $erow->target, 'term:' ) ? $erow->target : '' ); ?>" placeholder="/product-category/… vagy egy csereterméke"><p class="description">Vagy válassz kategóriát (átnevezés után is működik):</p>
					<?php
					wp_dropdown_categories(
						[
							'taxonomy'         => 'product_cat',
							'name'             => 'target_term',
							'hierarchical'     => true,
							'hide_empty'       => false,
							'show_option_none' => '— automatikus —',
							'option_none_value' => 0,
							'selected'         => $erow && preg_match( '/^term:(\d+)$/', (string) $erow->target, $tm ) ? (int) $tm[1] : 0,
						]
					);
					?>
				</td></tr>
				<tr><th>Státuszkód</th><td><select name="status">
					<?php foreach ( [ 0 => 'Automatikus', 301 => '301 – végleges', 302 => '302 – ideiglenes', 410 => '410 – megszűnt' ] as $code => $label ) : ?>
						<option value="<?php echo (int) $code; ?>" <?php selected( $erow ? (int) $erow->status : 0, $code ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select></td></tr>
				<tr><th>Kikapcsolva</th><td><label><input type="checkbox" name="disabled" value="1" <?php checked( $erow && ! (int) $erow->enabled ); ?>> Ez a cím 404-et adjon</label></td></tr>
			</table>
			<?php submit_button( 'Mentés' ); ?>
		</form>

		<form method="get" style="margin:16px 0;">
			<input type="hidden" name="page" value="wc-deleted-product-urls"><input type="hidden" name="tab" value="redirects">
			<input type="search" name="q" value="<?php echo esc_attr( $search ); ?>" placeholder="Keresés az URL-ben">
			<select name="method">
				<?php foreach ( [ '' => 'Mind', 'registry' => 'Nyilvántartás', 'manual' => 'Kézi', 'import' => 'Import', 'disabled' => 'Kikapcsolt' ] as $k => $l ) : ?>
					<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $method, $k ); ?>><?php echo esc_html( $l ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( 'Szűrés', 'secondary', '', false ); ?>
			<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcdpr_export' ), 'wcdpr_export' ) ); ?>">CSV-export</a>
		</form>

		<table class="widefat striped">
			<thead><tr><th>Forrás</th><th>Módszer / állapot</th><th>Most</th><th>Találat*</th><th>Utolsó</th><th></th></tr></thead>
			<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td><code>/<?php echo esc_html( rawurldecode( (string) $r->path ) ); ?>/</code></td>
						<td><?php echo esc_html( $r->method . ' / ' . $r->state ); ?></td>
						<td><?php echo esc_html( wcdpr_preview_row( $r ) ); ?></td>
						<td><?php echo (int) $r->hits; ?></td>
						<td><?php echo esc_html( (string) $r->last_hit ); ?></td>
						<td>
							<a href="<?php echo esc_url( wcdpr_admin_url( [ 'tab' => 'redirects', 'edit' => $r->path_hash ] ) ); ?>">Szerkesztés</a> |
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcdpr_row_action&do=' . ( (int) $r->enabled ? 'disable' : 'enable' ) . '&hash=' . $r->path_hash ), 'wcdpr_row_action' ) ); ?>"><?php echo (int) $r->enabled ? 'Kikapcsolás' : 'Bekapcsolás'; ?></a> |
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcdpr_row_action&do=delete&hash=' . $r->path_hash ), 'wcdpr_row_action' ) ); ?>" onclick="return confirm('Törlöd ezt a bejegyzést?');">Törlés</a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description">* Mintavételes becslés, nem egyedi látogatók száma.
			<?php if ( 50 === count( $rows ) ) : ?>
				<a href="<?php echo esc_url( wcdpr_admin_url( [ 'tab' => 'redirects', 'q' => $search, 'method' => $method, 'paged' => $paged + 1 ] ) ); ?>">Következő oldal →</a>
			<?php endif; ?>
		</p>
		<?php
	} else {
		$prev    = $wpdb->suppress_errors( true );
		$counts  = $wpdb->get_results( 'SELECT method, state, enabled, COUNT(*) AS n, SUM(hits) AS h FROM ' . wcdpr_table() . ' GROUP BY method, state, enabled' );
		$db_err  = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $prev );
		$install = get_option( 'wcdpr_install_error' );
		$daily   = (array) get_option( 'wcdpr_daily', [] );
		$sum     = [ 'manual' => 0, 'registry' => 0, 'heuristic' => 0 ];
		foreach ( $daily as $day ) {
			foreach ( (array) $day as $k => $n ) {
				$sum[ $k ] = (int) ( $sum[ $k ] ?? 0 ) + (int) $n;
			}
		}
		$total = $enabled = 0;
		$by    = [];
		foreach ( (array) $counts as $c ) {
			$total += (int) $c->n;
			$enabled += (int) $c->enabled ? (int) $c->n : 0;
			$by[ $c->method . ' / ' . $c->state ] = (int) ( $by[ $c->method . ' / ' . $c->state ] ?? 0 ) + (int) $c->n;
		}
		$backfill = get_option( 'wcdpr_backfill', '0' );
		?>
		<h2>Állapot</h2>
		<table class="widefat striped" style="max-width:800px;" id="wcdpr-health"><tbody>
			<tr><td>Nyilvántartás</td><td><?php echo wcdpr_ready() && '' === $db_err ? 'Rendben (séma v' . esc_html( WCDPR_DB_VERSION ) . ')' : '<strong style="color:#b32d2e">HIBA</strong>: ' . esc_html( is_array( $install ) ? $install['error'] : ( '' !== $db_err ? $db_err : 'nincs telepítve' ) ); ?></td></tr>
			<tr><td>Visszamenőleges feldolgozás (lomtárban lévő termékek)</td><td><?php echo 'done' === $backfill ? 'Kész' : 'Folyamatban (#' . (int) $backfill . '-ig)'; ?><?php echo get_option( 'wcdpr_backfill_error' ) ? ' – <strong style="color:#b32d2e">' . esc_html( (string) get_option( 'wcdpr_backfill_error' ) ) . '</strong>' : ''; ?></td></tr>
			<tr><td>Régi URL-ek felismerése</td><td><?php echo $settings['heuristic'] ? 'Bekapcsolva (' . (int) $settings['heuristic_status'] . ', min. mélység ' . (int) $settings['heuristic_min_depth'] . ')' : 'Kikapcsolva'; ?></td></tr>
			<tr><td>Tartós objektum-gyorsítótár</td><td><?php echo wp_using_ext_object_cache() ? 'Igen' : 'Nem (a célok kérésenként számolódnak)'; ?></td></tr>
		</tbody></table>
		<?php if ( ! wcdpr_ready() || 'done' !== $backfill ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="wcdpr_backfill_retry"><?php wp_nonce_field( 'wcdpr_backfill_retry' ); ?><?php submit_button( 'Újrapróbálás', 'secondary', '', false ); ?></form>
		<?php endif; ?>

		<h2>Bejegyzések</h2>
		<table class="widefat striped" style="max-width:800px;"><tbody>
			<tr><td>Összesen</td><td><?php echo (int) $total; ?></td></tr>
			<tr><td>Aktív / kikapcsolt</td><td><?php echo (int) $enabled; ?> / <?php echo (int) ( $total - $enabled ); ?></td></tr>
			<?php foreach ( $by as $k => $n ) : ?>
				<tr><td><?php echo esc_html( $k ); ?></td><td><?php echo (int) $n; ?></td></tr>
			<?php endforeach; ?>
		</tbody></table>

		<h2>Átirányítások az utolsó <?php echo (int) $settings['retention_days']; ?> napban (becslés)</h2>
		<table class="widefat striped" style="max-width:800px;"><tbody>
			<tr><td>Kézi</td><td><?php echo (int) $sum['manual']; ?></td></tr>
			<tr><td>Nyilvántartás</td><td><?php echo (int) $sum['registry']; ?></td></tr>
			<tr><td>Felismert régi URL</td><td><?php echo (int) $sum['heuristic']; ?></td></tr>
		</tbody></table>

		<h2>Nem feloldható termék-URL-ek (legutóbbiak)</h2>
		<table class="widefat striped"><thead><tr><th>URL</th><th>Becsült kérés</th><th></th></tr></thead><tbody>
			<?php
			$list = (array) get_option( 'wcdpr_unresolved', [] );
			uasort( $list, static fn ( $a, $b ) => $b[0] <=> $a[0] );
			foreach ( array_slice( $list, 0, 50, true ) as $path => $v ) :
				?>
				<tr><td><code>/<?php echo esc_html( rawurldecode( (string) $path ) ); ?>/</code></td><td><?php echo (int) $v[0]; ?></td><td><a href="<?php echo esc_url( wcdpr_admin_url( [ 'tab' => 'redirects', 'source' => '/' . $path . '/' ] ) ); ?>">Átirányítás megadása</a></td></tr>
			<?php endforeach; ?>
		</tbody></table>
		<?php
	}
	echo '</div>';
}

/**
 * Reads admin list rows safely (empty on database errors).
 */
function wcdpr_rows( string $sql, array $args ): array {
	global $wpdb;
	if ( ! wcdpr_ready() ) {
		return [];
	}
	$prev = $wpdb->suppress_errors( true );
	$rows = $args ? $wpdb->get_results( $wpdb->prepare( $sql, $args ) ) : $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->suppress_errors( $prev );
	return (array) $rows;
}
