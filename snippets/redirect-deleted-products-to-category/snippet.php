<?php
/**
 * Snippet Name: Redirect Deleted WooCommerce Products to Their Category (Registry + Historical URLs)
 * Repository:   https://github.com/lugosidomotor/woocommerce-code-snippets
 * Path:         snippets/redirect-deleted-products-to-category/snippet.php
 * License:      GPL-2.0-or-later
 *
 * Recovers visitors who land on product (and product category) URLs that no longer exist, by sending them to
 * the most relevant category that still has products they can buy. Resolution order for a front-end 404
 * (GET / HEAD):
 *
 *   1. Administrator redirect (manual entry: target URL / category, or 410).
 *   2. Registry: product URLs recorded when a published product was trashed, unpublished or deleted
 *      (plus back-filled and imported historical URLs), with the product's category chain.
 *        trashed / unpublished → 302,  deleted / imported from a confirmed source → 301,
 *        nothing related left → 410;  imported from an uncertain source → 302 (never 410)
 *   3a. Deleted categories (on by default): for 404 URLs under the product category base
 *      (e.g. /product-category/…/deleted-subcategory/), the longest existing category prefix → its deepest
 *      category with purchasable products. Status 301 by default (configurable 302). Self-healing: the
 *      redirect only exists while the URL is a 404, so a re-created category is served again at once.
 *   3b. Historical URL heuristic (on by default): for UNRECORDED URLs under the product permalink base
 *      (e.g. /shop/%product_cat%/…), the longest existing category prefix is resolved parent by parent,
 *      and the deepest category (at least the configured depth) with purchasable products is chosen.
 *      Status 302 by default (configurable 301).
 *   4. Otherwise the original 404 stays. Database errors also leave the 404 (never a guessed 301 / 410).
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
 *   wc_deleted_product_redirect_categories (bool)  enable / disable the deleted-category redirects
 *   wc_deleted_product_redirect_target (string, object) change a destination; '' keeps 404 / 410
 *   wcdpr_allowed_params (array)                   marketing parameter allowlist (`utm_*` wildcards);
 *                                                  cart, nonce, auth and redirect parameters are always denied
 *   wcdpr_notice_texts (array)                     notice texts ('gone' / 'moved')
 *   wcdpr_purchasable_candidates (int)             products checked per category (default 10)
 *   wcdpr_stats_sample_rate (int)                  1 = count every hit (default 10 = sample 1 in 10)
 *   wcdpr_stats_max_urls (int)                     per-URL statistic rows kept (default 2000)
 *   wcdpr_import_batch (int)                       URLs per import step (default 200)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WCDPR_DB_VERSION' ) ) {
	define( 'WCDPR_DB_VERSION', '3' );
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
		'category'              => 1,
		'category_status'       => 301,
		'category_min_depth'    => 1,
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
	$s['category']              = (bool) apply_filters( 'wc_deleted_product_redirect_categories', (bool) $s['category'] );
	$s['category_status']       = 302 === (int) $s['category_status'] ? 302 : 301;
	$s['category_min_depth']    = max( 1, min( 5, (int) $s['category_min_depth'] ) );
	$s['notice']                = (bool) $s['notice'];
	$s['stats']                 = (bool) $s['stats'];
	$s['retention_days']        = max( 1, min( 365, (int) $s['retention_days'] ) );

	return $s;
}

/**
 * Parameters that are never forwarded, whatever the allowlist says: cart and order actions, nonces,
 * sessions, credentials, redirects and WordPress / WooCommerce internals.
 */
function wcdpr_param_denied( string $lower ): bool {
	static $deny = [
		'add-to-cart', 'add_to_cart', 'remove_item', 'undo_item', 'removed_item', 'quantity', 'variation_id',
		'coupon', 'coupon_code', 'apply_coupon', 'remove_coupon', '_wpnonce', '_wp_http_referer', 'nonce', 'security',
		'redirect', 'redirect_to', 'redirect_url', 'return', 'return_to', 'return_url', 'returnurl', 'next', 'url', 'continue',
		'session', 'session_id', 'sessionid', 'sid', 'phpsessid', 'token', 'access_token', 'auth', 'key', 'api_key',
		'password', 'pass', 'pwd', 'email', 'order', 'order_id', 'order-received', 'order-pay', 'pay_for_order',
		'action', 'wc-ajax', 'wc-api', 's', 'p', 'page_id', 'preview', 'customize_changeset_uuid', 'doing_wp_cron', 'loggedout', 'reauth',
	];
	return in_array( $lower, $deny, true ) || (bool) preg_match( '/^(wp|wc|_wp|wordpress)[_-]/', $lower );
}

/* =================================================================================================
 * Tables (installed and migrated automatically; columns and indexes verified before the version is stored)
 * ============================================================================================== */

function wcdpr_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'wc_deleted_product_urls';
}

function wcdpr_stats_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'wc_deleted_product_url_stats';
}

function wcdpr_ready(): bool {
	return get_option( 'wcdpr_db_version' ) === WCDPR_DB_VERSION;
}

/**
 * Problems of an existing table: unreadable, missing columns, missing or different indexes.
 */
function wcdpr_schema_problems( string $table, array $columns, array $indexes ): array {
	global $wpdb;

	$prev = $wpdb->suppress_errors( true );
	$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$err  = (string) $wpdb->last_error;
	$keys = '' === $err ? $wpdb->get_results( "SHOW INDEX FROM {$table}" ) : []; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$err  = '' !== $err ? $err : (string) $wpdb->last_error;
	$wpdb->suppress_errors( $prev );

	if ( '' !== $err ) {
		return [ $table . ': ' . $err ];
	}

	$problems = [];
	$missing  = array_diff( $columns, (array) $cols );
	if ( $missing ) {
		$problems[] = $table . ': hiányzó oszlopok: ' . implode( ', ', $missing );
	}
	$have = [];
	foreach ( (array) $keys as $k ) {
		$have[ $k->Key_name ][ (int) $k->Seq_in_index ] = $k->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	}
	foreach ( $indexes as $name => $expected ) {
		$got = $have[ $name ] ?? [];
		ksort( $got );
		if ( array_values( $got ) !== $expected ) {
			$problems[] = $table . ': hiányzó vagy eltérő index: ' . $name;
		}
	}
	return $problems;
}

function wcdpr_install(): bool {
	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$collate = $wpdb->get_charset_collate();
	$quiet   = $wpdb->suppress_errors( true );
	dbDelta(
		[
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
			) {$collate};",
			'CREATE TABLE ' . wcdpr_stats_table() . " (
				stat_key char(32) NOT NULL,
				kind varchar(16) NOT NULL,
				path varchar(300) NOT NULL DEFAULT '',
				hits int(10) unsigned NOT NULL DEFAULT 0,
				last_hit datetime NOT NULL,
				PRIMARY KEY  (stat_key),
				KEY kind_hits (kind,hits),
				KEY last_hit (last_hit)
			) {$collate};",
		]
	);
	$wpdb->suppress_errors( $quiet );

	$problems = array_merge(
		wcdpr_schema_problems(
			wcdpr_table(),
			[ 'path_hash', 'path', 'product_id', 'slug', 'term_ids', 'state', 'method', 'target', 'status', 'enabled', 'hits', 'last_hit', 'created', 'updated' ],
			[ 'PRIMARY' => [ 'path_hash' ], 'product_id' => [ 'product_id' ], 'method_state' => [ 'method', 'state' ] ]
		),
		wcdpr_schema_problems(
			wcdpr_stats_table(),
			[ 'stat_key', 'kind', 'path', 'hits', 'last_hit' ],
			[ 'PRIMARY' => [ 'stat_key' ], 'kind_hits' => [ 'kind', 'hits' ], 'last_hit' => [ 'last_hit' ] ]
		)
	);

	if ( $problems ) {
		update_option( 'wcdpr_install_error', [ 'time' => time(), 'error' => implode( '; ', $problems ) ], false );
		return false;
	}

	update_option( 'wcdpr_db_version', WCDPR_DB_VERSION, false );
	delete_option( 'wcdpr_install_error' );
	delete_option( 'wcdpr_daily' );      // Version 2 statistics (now in the statistics table).
	delete_option( 'wcdpr_unresolved' );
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
 * Locks (atomic option row with an owner token: only the owner can release it; expires after a crash)
 * ============================================================================================== */

function wcdpr_lock_acquire( string $name, int $ttl ) {
	global $wpdb;

	$now = time();
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) < %d", $name, $now ) );
	$token    = wp_generate_uuid4();
	$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, ( $now + $ttl ) . '|' . $token ) );
	wp_cache_delete( $name, 'options' );

	return 1 === (int) $inserted ? $token : false;
}

function wcdpr_lock_release( string $name, string $token ): void {
	global $wpdb;

	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s", $name, '%|' . $wpdb->esc_like( $token ) ) );
	wp_cache_delete( $name, 'options' );
}

/* =================================================================================================
 * Diagnostics: failed registry writes are kept (last 20) and shown on the overview page
 * ============================================================================================== */

function wcdpr_log_error( string $context, string $error, int $product_id = 0 ): void {
	$log   = get_option( 'wcdpr_errors', [] );
	$log   = is_array( $log ) ? $log : [];
	$error = substr( '' !== $error ? $error : 'ismeretlen hiba', 0, 500 );

	if ( isset( $log[0] ) && $log[0][1] === $context && $log[0][2] === $error ) {
		$log[0][0] = time();
		$log[0][3] = (int) $log[0][3] + 1;
		$log[0][4] = $product_id;
	} else {
		array_unshift( $log, [ time(), $context, $error, 1, $product_id ] );
	}
	update_option( 'wcdpr_errors', array_slice( $log, 0, 20 ), false );
	error_log( '[wc-deleted-product-redirect] ' . $context . ( $product_id ? ' #' . $product_id : '' ) . ': ' . $error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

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
 * Category segments of a normalized path under the product category base (e.g. "product-category"),
 * or null when the URL is not under it (or is the bare base itself).
 */
function wcdpr_split_category_path( array $segments ): ?array {
	$structure = wc_get_permalink_structure();
	$base      = trim( (string) ( $structure['category_rewrite_slug'] ?? '' ), '/' );
	if ( '' === $base ) {
		return null;
	}

	$base_segs = explode( '/', wcdpr_normalize( $base ) );
	if ( array_slice( $segments, 0, count( $base_segs ) ) !== $base_segs ) {
		return null;
	}

	$rest = array_slice( $segments, count( $base_segs ) );
	return $rest ? $rest : null;
}

/* =================================================================================================
 * Destination cache: bounded keys (the category map and real category chains only, never raw URLs),
 * unique generation tokens for invalidation, errors never cached, stale value served while recomputing
 * ============================================================================================== */

function wcdpr_cache_gen(): string {
	return (string) get_option( 'wcdpr_cache_version', '1' );
}

/**
 * Invalidates the destination cache. Each bump writes a unique token, so parallel bumps can never
 * produce the same generation; a request that changes several things bumps again when it finishes.
 */
function wcdpr_bump_cache(): void {
	static $calls = 0;
	if ( 0 === $calls++ ) {
		update_option( 'wcdpr_cache_version', wp_generate_uuid4(), true );
	} elseif ( 2 === $calls ) {
		add_action( 'shutdown', static fn () => update_option( 'wcdpr_cache_version', wp_generate_uuid4(), true ) );
	}
}

function wcdpr_cached( string $key, callable $compute ) {
	$gen   = wcdpr_cache_gen();
	$entry = wp_cache_get( $key, 'wcdpr', false, $found );
	$valid = $found && is_array( $entry ) && 2 === count( $entry );
	if ( $valid && $entry[0] === $gen ) {
		return $entry[1];
	}

	$locked = wp_cache_add( $key . '~lock', 1, 'wcdpr', 15 );
	if ( $valid && ! $locked ) {
		return $entry[1]; // Another request is recomputing this entry: briefly keep the previous value.
	}

	$value = $compute();
	if ( ! is_wp_error( $value ) ) {
		wp_cache_set( $key, [ $gen, $value ], 'wcdpr', HOUR_IN_SECONDS );
	}
	if ( $locked ) {
		wp_cache_delete( $key . '~lock', 'wcdpr' );
	}
	return $value;
}

/**
 * All product categories as [parent_id][slug] => term_id (one cached entry). WP_Error on database errors.
 */
function wcdpr_category_map() {
	return wcdpr_cached(
		'map',
		static function () {
			global $wpdb;
			$prev = $wpdb->suppress_errors( true );
			$rows = $wpdb->get_results( "SELECT t.term_id, t.slug, tt.parent FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = 'product_cat'" );
			$err  = (string) $wpdb->last_error;
			$wpdb->suppress_errors( $prev );
			if ( '' !== $err ) {
				return new WP_Error( 'wcdpr_db', $err );
			}
			$map = [];
			foreach ( (array) $rows as $r ) {
				$map[ (int) $r->parent ][ (string) $r->slug ] = (int) $r->term_id;
			}
			return $map;
		}
	);
}

/**
 * Longest existing category prefix of the path, validated parent by parent from the root.
 * Returns term IDs, or WP_Error when the categories cannot be read.
 */
function wcdpr_prefix_chain( array $category_segments ) {
	$map = wcdpr_category_map();
	if ( is_wp_error( $map ) ) {
		return $map;
	}
	$chain  = [];
	$parent = 0;
	foreach ( $category_segments as $segment ) {
		$id = (int) ( $map[ $parent ][ sanitize_title( (string) $segment ) ] ?? 0 );
		if ( ! $id ) {
			break;
		}
		$chain[] = $id;
		$parent  = $id;
	}
	return $chain;
}

/**
 * True if the category (with its subcategories) has a published, catalog-visible product that
 * WooCommerce considers purchasable (has a price, not blocked by woocommerce_is_purchasable) and in
 * stock or on backorder. False if proven otherwise; WP_Error when the database cannot answer.
 */
function wcdpr_category_has_products( int $term_id ) {
	global $wpdb;

	$vis     = function_exists( 'wc_get_product_visibility_term_ids' ) ? wc_get_product_visibility_term_ids() : [];
	$exclude = array_values( array_filter( [ (int) ( $vis['exclude-from-catalog'] ?? 0 ), (int) ( $vis['outofstock'] ?? 0 ) ] ) );
	$tax     = [
		'relation' => 'AND',
		[
			'taxonomy'         => 'product_cat',
			'field'            => 'term_id',
			'terms'            => [ $term_id ],
			'include_children' => true,
		],
	];
	if ( $exclude ) {
		$tax[] = [
			'taxonomy' => 'product_visibility',
			'field'    => 'term_taxonomy_id',
			'terms'    => $exclude,
			'operator' => 'NOT IN',
		];
	}

	$prev  = $wpdb->suppress_errors( true );
	$query = new WP_Query(
		[
			'post_type'              => 'product',
			'post_status'            => 'publish',
			'fields'                 => 'ids',
			'posts_per_page'         => max( 1, (int) apply_filters( 'wcdpr_purchasable_candidates', 10 ) ),
			'orderby'                => 'none',
			'no_found_rows'          => true,
			'ignore_sticky_posts'    => true,
			'suppress_filters'       => true,
			'cache_results'          => false,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'tax_query'              => $tax, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			'meta_query'             => [ [ 'key' => '_price', 'value' => '', 'compare' => '!=' ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		]
	);
	$err = (string) $wpdb->last_error;
	$wpdb->suppress_errors( $prev );

	if ( '' !== $err ) {
		return new WP_Error( 'wcdpr_db', $err );
	}
	foreach ( (array) $query->posts as $id ) {
		$product = wc_get_product( (int) $id );
		if ( $product && $product->is_purchasable() && $product->is_in_stock() ) {
			return true;
		}
	}
	return false;
}

/**
 * Deepest category of a root→leaf chain that still exists and has purchasable products, at least at
 * $min_depth (1 = top level). Deleted levels are skipped. Returns the category URL, '' when there is
 * none, or WP_Error when it cannot be determined (never cached).
 */
function wcdpr_target_for_chain( array $chain, int $min_depth = 1 ) {
	$chain = array_values( array_filter( array_map( 'intval', $chain ) ) );
	if ( ! $chain ) {
		return '';
	}

	return wcdpr_cached(
		't' . md5( implode( ',', $chain ) . '|' . $min_depth ),
		static function () use ( $chain, $min_depth ) {
			for ( $i = count( $chain ) - 1; $i >= 0 && $i + 1 >= $min_depth; $i-- ) {
				$term = get_term( $chain[ $i ], 'product_cat' );
				if ( ! $term instanceof WP_Term ) {
					continue;
				}
				$has = wcdpr_category_has_products( (int) $term->term_id );
				if ( is_wp_error( $has ) ) {
					return $has;
				}
				if ( $has ) {
					$link = get_term_link( $term );
					if ( ! is_wp_error( $link ) ) {
						return (string) $link;
					}
				}
			}
			return '';
		}
	);
}

/**
 * Historical heuristic for an unrecorded URL.
 * Returns ['target' => url|'', 'product_like' => bool, 'error' => bool].
 */
function wcdpr_heuristic_resolve( array $segments, array $settings ): array {
	$rest = wcdpr_split_product_path( $segments );
	if ( null === $rest ) {
		return [ 'target' => '', 'product_like' => false, 'error' => false ];
	}

	$slug = (string) end( $rest );
	if ( strlen( $slug ) > 200 || ! preg_match( '/\p{L}/u', $slug ) ) {
		return [ 'target' => '', 'product_like' => false, 'error' => false ]; // e.g. "/1600": not a product slug.
	}

	$chain = wcdpr_prefix_chain( array_slice( $rest, 0, -1 ) );
	if ( is_wp_error( $chain ) ) {
		return [ 'target' => '', 'product_like' => true, 'error' => true ];
	}
	$unknown = count( $rest ) - count( $chain ); // Includes the product slug itself.
	if ( $unknown > $settings['heuristic_max_unknown'] || count( $chain ) < $settings['heuristic_min_depth'] ) {
		return [ 'target' => '', 'product_like' => true, 'error' => false ];
	}

	$target = wcdpr_target_for_chain( $chain, $settings['heuristic_min_depth'] );
	if ( is_wp_error( $target ) ) {
		return [ 'target' => '', 'product_like' => true, 'error' => true ];
	}
	return [ 'target' => $target, 'product_like' => true, 'error' => false ];
}

/**
 * Deleted category URL: a 404 under the product category base (e.g. /product-category/a/b/deleted/).
 * The longest existing category prefix is resolved parent by parent, and the deepest category of it
 * (at least the configured depth) with purchasable products is chosen, exactly like for product URLs.
 * The redirect exists only while the URL is a 404: once the category exists again (even empty),
 * WordPress serves it and nothing here runs.
 * Returns ['target' => url|'', 'category_like' => bool, 'error' => bool].
 */
function wcdpr_category_resolve( array $segments, array $settings ): array {
	$rest = wcdpr_split_category_path( $segments );
	if ( null === $rest ) {
		return [ 'target' => '', 'category_like' => false, 'error' => false ];
	}

	$chain = wcdpr_prefix_chain( $rest );
	if ( is_wp_error( $chain ) ) {
		return [ 'target' => '', 'category_like' => true, 'error' => true ];
	}
	$unknown = count( $rest ) - count( $chain );
	if ( ! $unknown ) {
		return [ 'target' => '', 'category_like' => false, 'error' => false ]; // Every level exists: not a deleted category.
	}
	if ( $unknown > $settings['heuristic_max_unknown'] || count( $chain ) < $settings['category_min_depth'] ) {
		return [ 'target' => '', 'category_like' => true, 'error' => false ];
	}

	$target = wcdpr_target_for_chain( $chain, $settings['category_min_depth'] );
	if ( is_wp_error( $target ) ) {
		return [ 'target' => '', 'category_like' => true, 'error' => true ];
	}
	return [ 'target' => $target, 'category_like' => true, 'error' => false ];
}

/* =================================================================================================
 * Administrator targets and the redirect graph (no chains, no loops)
 * ============================================================================================== */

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

/**
 * Normalized path of an administrator URL target ('' for category targets and invalid ones).
 */
function wcdpr_target_norm( string $target ): string {
	if ( '' === $target || 0 === strpos( $target, 'term:' ) ) {
		return '';
	}
	$url = wcdpr_validate_target( $target );
	return '' === $url ? '' : wcdpr_normalize( wcdpr_relative_path( $url ) );
}

/**
 * Checks an ACTIVE entry $source_norm → $target against the redirect graph, in both directions:
 * the target must not be an active source, and the source must not be the target of another active
 * administrator entry. Returns '' (fine), 'chain' or 'db'.
 */
function wcdpr_graph_conflict( string $source_norm, string $target ): string {
	global $wpdb;

	$tnorm = wcdpr_target_norm( $target );
	if ( '' !== $tnorm ) {
		$t_row = wcdpr_lookup( $tnorm );
		if ( is_wp_error( $t_row ) ) {
			return 'db';
		}
		if ( $t_row && (int) $t_row->enabled ) {
			return 'chain';
		}
	}

	$prev = $wpdb->suppress_errors( true );
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT target FROM ' . wcdpr_table() . " WHERE method = 'manual' AND enabled = 1 AND target <> '' AND target NOT LIKE 'term:%%' AND path_hash <> %s LIMIT 20000", md5( $source_norm ) ) );
	$err  = (string) $wpdb->last_error;
	$wpdb->suppress_errors( $prev );
	if ( '' !== $err ) {
		return 'db';
	}
	foreach ( (array) $rows as $r ) {
		if ( wcdpr_target_norm( (string) $r->target ) === $source_norm ) {
			return 'chain';
		}
	}
	return '';
}

/* =================================================================================================
 * Registry writes and lifecycle (captured before, finalized after a successful WordPress mutation)
 * ============================================================================================== */

/**
 * Idempotent upsert of an automatic entry. Never overwrites an administrator (manual) entry.
 * Failures are logged for the overview page.
 */
function wcdpr_upsert( string $path, int $product_id, string $slug, array $chain, string $state ): bool {
	global $wpdb;

	if ( '' === $path ) {
		return true;
	}
	if ( ! wcdpr_ready() ) {
		wcdpr_log_error( 'Nyilvántartás írása', 'A nyilvántartás nincs telepítve.', $product_id );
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
	$err = (string) $wpdb->last_error;
	$wpdb->suppress_errors( $prev );

	if ( false === $res || '' !== $err ) {
		wcdpr_log_error( 'Nyilvántartás írása (' . $state . ')', $err, $product_id );
		return false;
	}
	return true;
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
	'pre_post_update',
	static function ( $post_id, $data ): void {
		// Unpublishing: a draft has no pretty permalink afterwards, so capture the public one now.
		$post = get_post( (int) $post_id );
		if ( $post && 'product' === $post->post_type && 'publish' === $post->post_status && 'publish' !== ( $data['post_status'] ?? 'publish' ) ) {
			$GLOBALS['wcdpr_pending'][ 'u' . (int) $post_id ] = (string) get_permalink( $post );
		}
	},
	10,
	2
);

add_action(
	'transition_post_status',
	static function ( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || $new_status === $old_status ) {
			return;
		}
		$public = (string) ( $GLOBALS['wcdpr_pending'][ 'u' . $post->ID ] ?? '' );
		unset( $GLOBALS['wcdpr_pending'][ 'u' . $post->ID ] );
		wcdpr_bump_cache();

		if ( 'publish' === $new_status && wcdpr_ready() ) {
			global $wpdb;
			// Back online: drop automatic entries (administrator entries stay).
			$prev = $wpdb->suppress_errors( true );
			$res  = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . wcdpr_table() . " WHERE product_id = %d AND method = 'registry'", (int) $post->ID ) );
			$err  = (string) $wpdb->last_error;
			$wpdb->suppress_errors( $prev );
			if ( false === $res || '' !== $err ) {
				wcdpr_log_error( 'Visszaállított termék bejegyzésének törlése', $err, (int) $post->ID );
			}
			return;
		}
		if ( 'publish' === $old_status && in_array( $new_status, [ 'draft', 'pending', 'private', 'future' ], true ) ) {
			wcdpr_record( (int) $post->ID, $post->post_name, 'unpublished', $public );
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
			if ( $pending ) {
				wcdpr_log_error( 'Nyilvántartás írása (deleted)', 'A nyilvántartás nincs telepítve.', (int) $post_id );
			}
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
		$err     = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $prev );

		if ( false === $updated || '' !== $err ) {
			wcdpr_log_error( 'Nyilvántartás írása (deleted)', $err, (int) $post_id );
		} elseif ( ! $updated && $pending ) {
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
 * Back-fill of products that were already in the Trash (owner-token lock, resumable, time-boxed)
 * ============================================================================================== */

function wcdpr_backfill_run( float $seconds = 3.0 ): array {
	global $wpdb;

	if ( 'done' === get_option( 'wcdpr_backfill' ) ) {
		return [ 'state' => 'done' ];
	}
	if ( ! wcdpr_ready() || ! function_exists( 'wc_get_permalink_structure' ) ) {
		return [ 'state' => 'waiting' ];
	}

	$token = wcdpr_lock_acquire( 'wcdpr_backfill_lock', 120 );
	if ( false === $token ) {
		return [ 'state' => 'busy' ];
	}

	$result = [ 'state' => 'partial' ];
	try {
		$deadline = microtime( true ) + (float) apply_filters( 'wcdpr_backfill_seconds', $seconds );
		$batch    = max( 1, (int) apply_filters( 'wcdpr_backfill_batch', 100 ) );
		$after    = (int) get_option( 'wcdpr_backfill', 0 );
		$progress = false;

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
				do_action( 'wcdpr_backfill_after_batch' );
				break;
			}

			$stopped = false;
			$failed  = false;
			foreach ( (array) $ids as $id ) {
				// The time limit applies per product (at least one product per run, so it always progresses).
				if ( $progress && microtime( true ) >= $deadline ) {
					$stopped = true;
					break;
				}
				$slug = (string) get_post_meta( (int) $id, '_wp_desired_post_slug', true );
				if ( ! wcdpr_record( (int) $id, $slug, 'trashed' ) ) {
					update_option( 'wcdpr_backfill_error', 'Írási hiba a #' . (int) $id . ' terméknél.', false );
					$result = [ 'state' => 'error', 'error' => 'write failed' ];
					$failed = true;
					break; // Progress stays before the failed product.
				}
				$after    = (int) $id;
				$progress = true;
			}
			update_option( 'wcdpr_backfill', (string) $after, false );
			do_action( 'wcdpr_backfill_after_batch' );

			if ( $failed || $stopped ) {
				break;
			}
			if ( count( (array) $ids ) < $batch ) {
				update_option( 'wcdpr_backfill', 'done', false );
				delete_option( 'wcdpr_backfill_error' );
				$result = [ 'state' => 'done' ];
				break;
			}
		} while ( microtime( true ) < $deadline );
	} finally {
		wcdpr_lock_release( 'wcdpr_backfill_lock', $token );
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
 * Answer for one registry row (chains not followed). Null leaves the 404: disabled entries, nothing to
 * redirect to, and any database error (a guess must never become a 301 / 410).
 * ['kind' => manual|registry, 'status' => int, 'target' => url|'', 'notice' => gone|moved|'', 'row' => object]
 */
function wcdpr_resolve_row( $row, array $settings, string $norm ): ?array {
	if ( ! (int) $row->enabled ) {
		return null;
	}
	$chain = array_filter( array_map( 'intval', explode( ',', (string) $row->term_ids ) ) );

	if ( 'manual' === $row->method ) {
		$status = in_array( (int) $row->status, [ 301, 302, 410 ], true ) ? (int) $row->status : 301;
		if ( 410 === $status ) {
			return [ 'kind' => 'manual', 'status' => 410, 'target' => '', 'notice' => '', 'row' => $row ];
		}
		$target = wcdpr_validate_target( (string) $row->target, $norm );
		if ( '' === $target ) {
			$target = wcdpr_target_for_chain( $chain, 1 );
		}
		if ( is_wp_error( $target ) || '' === $target ) {
			return null;
		}
		return [ 'kind' => 'manual', 'status' => $status, 'target' => $target, 'notice' => '', 'row' => $row ];
	}

	if ( 'uncertain' === $row->state ) {
		// Imported from an uncertain source (Search Console, logs): like a recognised historical URL.
		$target = wcdpr_target_for_chain( $chain, $settings['heuristic_min_depth'] );
		if ( is_wp_error( $target ) || '' === $target ) {
			return null;
		}
		$status = in_array( (int) $row->status, [ 301, 302 ], true ) ? (int) $row->status : 302;
		return [ 'kind' => 'registry', 'status' => $status, 'target' => $target, 'notice' => 'moved', 'row' => $row ];
	}

	$restorable = in_array( $row->state, [ 'trashed', 'unpublished' ], true );
	$status     = in_array( (int) $row->status, [ 301, 302, 410 ], true ) ? (int) $row->status : ( $restorable ? 302 : 301 );
	$target     = 410 === $status ? '' : wcdpr_target_for_chain( $chain, 1 );
	if ( is_wp_error( $target ) ) {
		return null;
	}
	if ( '' === $target ) {
		if ( $restorable ) {
			return null;
		}
		$status = 410; // Confirmed gone and nothing related left.
	}
	return [ 'kind' => 'registry', 'status' => $status, 'target' => $target, 'notice' => 'gone', 'row' => $row ];
}

/**
 * If a destination is itself an active source (e.g. a replacement product deleted later), follow it
 * (max. 5 hops) and redirect once to the final URL. Loops, dead ends and database errors leave the 404.
 */
function wcdpr_follow_chain( array $res, string $norm, array $settings ): ?array {
	$seen = [ $norm => true ];
	for ( $hop = 0; $hop < 5; $hop++ ) {
		if ( '' === $res['target'] ) {
			return $res;
		}
		$tnorm = wcdpr_normalize( wcdpr_relative_path( $res['target'] ) );
		if ( isset( $seen[ $tnorm ] ) ) {
			return null;
		}
		$seen[ $tnorm ] = true;

		$next = wcdpr_lookup( $tnorm );
		if ( is_wp_error( $next ) ) {
			return null;
		}
		if ( ! $next || ! (int) $next->enabled ) {
			return $res;
		}
		$step = wcdpr_resolve_row( $next, $settings, $tnorm );
		if ( ! $step ) {
			return null;
		}
		$res['target'] = $step['target'];
		if ( '' === $step['target'] ) {
			$res['status'] = 410;
		}
	}
	return null;
}

/**
 * Resolves a request. Returns null (leave the 404), or
 * ['kind' => manual|registry|category|heuristic, 'status' => int, 'target' => url|'', 'notice' => gone|moved|'', 'row' => object|null].
 */
function wcdpr_resolve( array $ctx, array $settings ): ?array {
	$row = wcdpr_lookup( $ctx['norm'] );

	// Fail safe: if the registry cannot be read, never let a guess override an administrator entry.
	if ( is_wp_error( $row ) ) {
		return null;
	}
	if ( $row ) {
		$res = wcdpr_resolve_row( $row, $settings, $ctx['norm'] );
		return $res ? wcdpr_follow_chain( $res, $ctx['norm'], $settings ) : null;
	}

	$unresolved = false;

	// Deleted category URLs (only URLs under the product category base).
	if ( $settings['category'] ) {
		$c = wcdpr_category_resolve( $ctx['segments'], $settings );
		if ( '' !== $c['target'] ) {
			return [ 'kind' => 'category', 'status' => $settings['category_status'], 'target' => $c['target'], 'notice' => 'moved', 'row' => null ];
		}
		if ( $c['error'] ) {
			return null;
		}
		$unresolved = $c['category_like'];
	}

	// Historical product URLs (only URLs under the product base).
	if ( $settings['heuristic'] ) {
		$h = wcdpr_heuristic_resolve( $ctx['segments'], $settings );
		if ( '' !== $h['target'] ) {
			return [ 'kind' => 'heuristic', 'status' => $settings['heuristic_status'], 'target' => $h['target'], 'notice' => 'moved', 'row' => null ];
		}
		if ( $h['error'] ) {
			return null;
		}
		$unresolved = $unresolved || $h['product_like'];
	}

	if ( $unresolved ) {
		wcdpr_stat_unresolved( $ctx['relative'] );
	}
	return null;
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
		if ( wcdpr_param_denied( $lower ) ) {
			continue;
		}
		$ok = false;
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

		$row    = $res['row'] ?: (object) [ 'state' => $res['kind'], 'path' => $ctx['relative'], 'method' => $res['kind'] ];
		$target = '' !== $res['target'] ? (string) apply_filters( 'wc_deleted_product_redirect_target', $res['target'], $row ) : '';

		if ( '' === $target ) {
			if ( 410 === $res['status'] ) {
				status_header( 410 ); // The theme's 404 page is shown with "410 Gone".
				nocache_headers();
				wcdpr_stat( $res['kind'], $res['row'], $ctx['relative'], false );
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
			wcdpr_stat( $res['kind'], $res['row'], $ctx['relative'], true );
			exit;
		}
	},
	20 // After WordPress' redirect_canonical (priority 10).
);

/* =================================================================================================
 * Destination notice (fragment based: same cached HTML for everyone, no cookies, no history changes)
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
		// The fragment is left in place on purpose: changing the history (replaceState) can fire extra
		// page views through "History Change" triggers in tag managers.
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
		})();
		</script>
		<?php
	},
	99
);

/* =================================================================================================
 * Statistics (sampled, atomic increments in their own table, bounded; no IPs, user agents or query strings)
 * ============================================================================================== */

function wcdpr_sample_weight(): int {
	$rate = max( 1, (int) apply_filters( 'wcdpr_stats_sample_rate', 10 ) );
	return 1 === wp_rand( 1, $rate ) ? $rate : 0;
}

/**
 * Atomic counter: daily totals (kind day_*, path = date) and per-URL counters (redirected / unresolved).
 */
function wcdpr_stat_add( string $key, string $kind, string $path, int $weight ): void {
	global $wpdb;

	$now  = current_time( 'mysql', true );
	$prev = $wpdb->suppress_errors( true );
	$wpdb->query(
		$wpdb->prepare(
			'INSERT INTO ' . wcdpr_stats_table() . ' (stat_key, kind, path, hits, last_hit) VALUES (%s, %s, %s, %d, %s)
			ON DUPLICATE KEY UPDATE hits = hits + %d, last_hit = %s',
			md5( $key ),
			$kind,
			substr( $path, 0, 300 ),
			$weight,
			$now,
			$weight,
			$now
		)
	);
	$wpdb->suppress_errors( $prev );
}

/**
 * Occasional cleanup: rows older than the retention period, and the least requested per-URL rows
 * above the limit.
 */
function wcdpr_stat_prune( array $settings ): void {
	global $wpdb;

	if ( 1 !== wp_rand( 1, max( 1, (int) apply_filters( 'wcdpr_stats_prune_rate', 50 ) ) ) ) {
		return;
	}
	$table = wcdpr_stats_table();
	$prev  = $wpdb->suppress_errors( true );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE last_hit < %s", gmdate( 'Y-m-d H:i:s', time() - $settings['retention_days'] * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$max = max( 10, (int) apply_filters( 'wcdpr_stats_max_urls', 2000 ) );
	$n   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE kind IN ('redirected', 'unresolved')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( $n > $max ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE kind IN ('redirected', 'unresolved') ORDER BY hits ASC, last_hit ASC LIMIT %d", $n - $max ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	$wpdb->suppress_errors( $prev );
}

function wcdpr_stat( string $kind, $row, string $path, bool $redirected ): void {
	global $wpdb;

	$settings = wcdpr_settings();
	$weight   = $settings['stats'] ? wcdpr_sample_weight() : 0;
	if ( ! $weight || ! wcdpr_ready() ) {
		return;
	}

	if ( $row && isset( $row->path_hash ) ) {
		$prev = $wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . wcdpr_table() . ' SET hits = hits + %d, last_hit = %s WHERE path_hash = %s', $weight, current_time( 'mysql', true ), $row->path_hash ) );
		$wpdb->suppress_errors( $prev );
	}

	$day = gmdate( 'Y-m-d' );
	wcdpr_stat_add( 'day|' . $day . '|' . $kind, 'day_' . $kind, $day, $weight );
	if ( $redirected ) {
		wcdpr_stat_add( 'redirected|' . wcdpr_normalize( $path ), 'redirected', $path, $weight );
	}
	wcdpr_stat_prune( $settings );
}

function wcdpr_stat_unresolved( string $path ): void {
	$settings = wcdpr_settings();
	$weight   = $settings['stats'] ? wcdpr_sample_weight() : 0;
	if ( ! $weight || ! wcdpr_ready() ) {
		return;
	}
	wcdpr_stat_add( 'unresolved|' . wcdpr_normalize( $path ), 'unresolved', $path, $weight );
	wcdpr_stat_prune( $settings );
}

/* =================================================================================================
 * Historical URL import: jobs with a unique ID and an owner-token lock; the Dry run and the import both
 * run in resumable, time-boxed steps. No remote fetches; URLs are extracted as text (no XML parser, no XXE).
 * ============================================================================================== */

function wcdpr_extract_urls( string $text ): array {
	$text = html_entity_decode( str_replace( [ '<![CDATA[', ']]>' ], ' ', $text ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
	preg_match_all( '#https?://[^\s<>"\',;|]+#i', $text, $absolute );
	preg_match_all( '#(?:^|[\s,;"\'])(/[^\s<>"\',;|]+)#m', $text, $relative );

	$out = [];
	foreach ( array_merge( $absolute[0], $relative[1] ) as $url ) {
		$url = trim( $url );
		$key = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) . '|' . wcdpr_normalize( $url );
		if ( ! isset( $out[ $key ] ) ) {
			$out[ $key ] = $url; // Same page with another query string or trailing slash: once.
		}
		if ( count( $out ) >= 10000 ) {
			break;
		}
	}
	return array_values( $out );
}

/**
 * Classifies one imported URL: new | upgrade | live | exists | manual | external | invalid | not_product | error.
 */
function wcdpr_classify_import( string $url, string $confidence ): array {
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
		return [ 'class' => 'error', 'error' => $row->get_error_message() ];
	}
	if ( $row ) {
		if ( 'manual' === $row->method ) {
			return [ 'class' => 'manual' ];
		}
		if ( 'confirmed' === $confidence && 'import' === $row->method && 'uncertain' === $row->state ) {
			return [ 'class' => 'upgrade', 'hash' => $row->path_hash, 'chain' => array_filter( array_map( 'intval', explode( ',', (string) $row->term_ids ) ) ) ];
		}
		return [ 'class' => 'exists' ];
	}

	$chain = wcdpr_prefix_chain( array_slice( $rest, 0, -1 ) );
	if ( is_wp_error( $chain ) ) {
		return [ 'class' => 'error', 'error' => $chain->get_error_message() ];
	}
	return [ 'class' => 'new', 'path' => $relative, 'slug' => $slug, 'chain' => $chain ];
}

function wcdpr_import_id_ok( string $id ): bool {
	return (bool) preg_match( '/^\d{10}-[a-f0-9]{8}$/', $id );
}

function wcdpr_import_load( string $id ): ?array {
	if ( ! wcdpr_import_id_ok( $id ) ) {
		return null;
	}
	wp_cache_delete( 'wcdpr_import_' . $id, 'options' );
	$job = get_option( 'wcdpr_import_' . $id );
	return is_array( $job ) ? $job : null;
}

/**
 * Removes import jobs older than two days (the creation time is part of the job ID).
 */
function wcdpr_import_cleanup(): void {
	global $wpdb;
	$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'wcdpr_import_' ) . '%' ) );
	foreach ( (array) $names as $name ) {
		if ( preg_match( '/^wcdpr_import_(\d{10})-/', (string) $name, $m ) && (int) $m[1] < time() - 2 * DAY_IN_SECONDS ) {
			delete_option( (string) $name );
		}
	}
}

/**
 * The newest import job of the current user (for the Import tab without a job ID).
 */
function wcdpr_import_latest_id(): string {
	global $wpdb;
	$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name DESC LIMIT 20", $wpdb->esc_like( 'wcdpr_import_' ) . '%' ) );
	foreach ( (array) $names as $name ) {
		if ( preg_match( '/^wcdpr_import_(\d{10}-[a-f0-9]{8})$/', (string) $name, $m ) ) {
			$job = wcdpr_import_load( $m[1] );
			if ( $job && (int) $job['user'] === get_current_user_id() ) {
				return $m[1];
			}
		}
	}
	return '';
}

/**
 * One Dry-run step: classifies the next URLs (no registry writes) and keeps counts and a sample.
 */
function wcdpr_import_classify_step( array &$job, array $urls ): array {
	$deadline = microtime( true ) + 8;
	$max      = max( 1, (int) apply_filters( 'wcdpr_import_batch', 200 ) );
	$total    = count( $urls );
	$pos      = (int) $job['cpos'];
	$start    = $pos;
	$error    = '';
	$depth    = 'confirmed' === $job['confidence'] ? 1 : wcdpr_settings()['heuristic_min_depth'];

	while ( $pos < $total && $pos - $start < $max && microtime( true ) < $deadline ) {
		$url = (string) $urls[ $pos ];
		$c   = wcdpr_classify_import( $url, $job['confidence'] );
		if ( 'error' === $c['class'] ) {
			$error = 'Adatbázis-hiba: ' . $c['error'];
			break;
		}
		if ( count( $job['sample'] ) < 100 ) {
			$preview = '';
			if ( in_array( $c['class'], [ 'new', 'upgrade' ], true ) ) {
				$t = wcdpr_target_for_chain( $c['chain'], $depth );
				if ( is_wp_error( $t ) ) {
					$error = 'Adatbázis-hiba: ' . $t->get_error_message();
					break;
				}
				$preview = '' !== $t ? $t : ( 'confirmed' === $job['confidence'] ? '410' : '404' );
			}
			$job['sample'][] = [ $url, $c['class'], $preview ];
		}
		$job['counts'][ $c['class'] ] = (int) ( $job['counts'][ $c['class'] ] ?? 0 ) + 1;
		$pos++;
	}

	$job['cpos'] = $pos;
	return [ 'phase' => 'classify', 'processed' => $pos, 'total' => $total, 'done' => '' === $error && $pos >= $total, 'error' => '' !== $error ? $error : null ];
}

/**
 * One import step: re-checks each URL (anything that changed since the Dry run is skipped) and adds
 * new entries / confirms uncertain ones. Idempotent; stops at the first database error.
 */
function wcdpr_import_run_step( array &$job, array $urls ): array {
	global $wpdb;

	$total = count( $urls );
	if ( (int) $job['cpos'] < $total ) {
		return [ 'phase' => 'import', 'processed' => (int) $job['pos'], 'total' => $total, 'done' => false, 'error' => 'A Dry run még nem fejeződött be.' ];
	}

	$deadline = microtime( true ) + 8;
	$max      = max( 1, (int) apply_filters( 'wcdpr_import_batch', 200 ) );
	$pos      = (int) $job['pos'];
	$start    = $pos;
	$error    = '';
	$state    = 'confirmed' === $job['confidence'] ? 'historical' : 'uncertain';

	while ( $pos < $total && $pos - $start < $max && microtime( true ) < $deadline ) {
		$c = wcdpr_classify_import( (string) $urls[ $pos ], $job['confidence'] );
		if ( 'error' === $c['class'] ) {
			$error = 'Adatbázis-hiba: ' . $c['error'];
			break;
		}

		$res  = 0;
		$now  = current_time( 'mysql', true );
		$prev = $wpdb->suppress_errors( true );
		if ( 'new' === $c['class'] ) {
			$res = $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO ' . wcdpr_table() . " (path_hash, path, product_id, slug, term_ids, state, method, created, updated)
					VALUES (%s, %s, 0, %s, %s, %s, 'import', %s, %s)",
					md5( wcdpr_normalize( $c['path'] ) ),
					$c['path'],
					$c['slug'],
					implode( ',', array_map( 'intval', $c['chain'] ) ),
					$state,
					$now,
					$now
				)
			);
		} elseif ( 'upgrade' === $c['class'] ) {
			$res = $wpdb->query( $wpdb->prepare( 'UPDATE ' . wcdpr_table() . " SET state = 'historical', updated = %s WHERE path_hash = %s AND method = 'import' AND state = 'uncertain'", $now, $c['hash'] ) );
		}
		$err = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $prev );

		if ( false === $res || '' !== $err ) {
			$error = 'Adatbázis-hiba: ' . $err;
			break;
		}
		if ( 'new' === $c['class'] ) {
			$job['added'] = (int) $job['added'] + (int) $res; // 0 when the URL appeared in the meantime.
		} elseif ( 'upgrade' === $c['class'] ) {
			$job['upgraded'] = (int) $job['upgraded'] + (int) $res;
		}
		$pos++;
	}

	$job['pos'] = $pos;
	return [ 'phase' => 'import', 'processed' => $pos, 'total' => $total, 'added' => (int) $job['added'], 'upgraded' => (int) $job['upgraded'], 'done' => '' === $error && $pos >= $total, 'error' => '' !== $error ? $error : null ];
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
	$res = wcdpr_resolve_row( $row, wcdpr_settings(), wcdpr_normalize( (string) $row->path ) );
	if ( ! $res ) {
		return '404';
	}
	return '' !== $res['target'] ? $res['status'] . ' → ' . $res['target'] : (string) $res['status'];
}

add_action(
	'admin_post_wcdpr_save_settings',
	static function (): void {
		wcdpr_admin_guard( 'wcdpr_save_settings' );
		$params = sanitize_text_field( wp_unslash( (string) ( $_POST['params'] ?? '' ) ) );
		$params = array_map( static fn ( $p ) => preg_replace( '/[^a-z0-9_\-*]/', '', strtolower( trim( $p ) ) ), explode( ',', $params ) );
		$params = implode( ',', array_filter( $params, static fn ( $p ) => '' !== $p && '*' !== $p && ! wcdpr_param_denied( rtrim( $p, '*' ) ) ) );
		update_option(
			'wcdpr_settings',
			[
				'heuristic'             => empty( $_POST['heuristic'] ) ? 0 : 1,
				'heuristic_status'      => 301 === (int) ( $_POST['heuristic_status'] ?? 302 ) ? 301 : 302,
				'heuristic_min_depth'   => max( 1, min( 5, (int) ( $_POST['heuristic_min_depth'] ?? 2 ) ) ),
				'heuristic_max_unknown' => max( 1, min( 5, (int) ( $_POST['heuristic_max_unknown'] ?? 3 ) ) ),
				'category'              => empty( $_POST['category'] ) ? 0 : 1,
				'category_status'       => 302 === (int) ( $_POST['category_status'] ?? 301 ) ? 302 : 301,
				'category_min_depth'    => max( 1, min( 5, (int) ( $_POST['category_min_depth'] ?? 1 ) ) ),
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

		$status  = (int) ( $_POST['status'] ?? 0 );
		$status  = in_array( $status, [ 0, 301, 302, 410 ], true ) ? $status : 0;
		$raw     = trim( (string) wp_unslash( $_POST['target'] ?? '' ) );
		$term    = (int) ( $_POST['target_term'] ?? 0 );
		$target  = $term > 0 ? 'term:' . $term : $raw;
		$enabled = empty( $_POST['disabled'] );

		if ( '' !== $target && '' === wcdpr_validate_target( $target, $norm ) ) {
			wcdpr_back( [ 'tab' => 'redirects', 'msg' => 'bad_target' ] );
		}
		// No chains in either direction (only active entries take part in the redirect graph).
		if ( $enabled ) {
			$conflict = wcdpr_graph_conflict( $norm, 410 === $status ? '' : $target );
			if ( '' !== $conflict ) {
				wcdpr_back( [ 'tab' => 'redirects', 'msg' => $conflict ] );
			}
		}

		$existing = wcdpr_lookup( $norm );
		if ( is_wp_error( $existing ) ) {
			wcdpr_back( [ 'tab' => 'redirects', 'msg' => 'db' ] );
		}

		$rest   = wcdpr_split_product_path( explode( '/', $norm ) );
		$chain  = $rest ? wcdpr_prefix_chain( array_slice( $rest, 0, -1 ) ) : [];
		$chain  = is_wp_error( $chain ) ? [] : $chain;
		$manual = '' !== $target || 410 === $status;
		$now    = current_time( 'mysql', true );
		$data   = [
			'target'  => $target,
			'status'  => $status,
			'enabled' => $enabled ? 1 : 0,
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
			if ( 'enable' === $do ) {
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wcdpr_table() . ' WHERE path_hash = %s', $hash ) );
				if ( ! $row ) {
					wcdpr_back( [ 'tab' => 'redirects', 'msg' => 'bad_source' ] );
				}
				$conflict = wcdpr_graph_conflict( wcdpr_normalize( (string) $row->path ), 'manual' === $row->method && 410 !== (int) $row->status ? (string) $row->target : '' );
				if ( '' !== $conflict ) {
					wcdpr_back( [ 'tab' => 'redirects', 'msg' => $conflict ] );
				}
			}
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
	'admin_post_wcdpr_clear_errors',
	static function (): void {
		wcdpr_admin_guard( 'wcdpr_clear_errors' );
		delete_option( 'wcdpr_errors' );
		wcdpr_back( [ 'tab' => 'overview', 'msg' => 'saved' ] );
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

		$urls = wcdpr_extract_urls( $text );
		if ( ! $urls ) {
			wcdpr_back( [ 'tab' => 'import', 'msg' => 'no_urls' ] );
		}

		wcdpr_import_cleanup();
		$id  = time() . '-' . substr( md5( wp_generate_uuid4() ), 0, 8 );
		$job = [
			'user'       => get_current_user_id(),
			'created'    => time(),
			'confidence' => 'confirmed' === ( $_POST['confidence'] ?? '' ) ? 'confirmed' : 'uncertain',
			'total'      => count( $urls ),
			'cpos'       => 0,
			'counts'     => [],
			'sample'     => [],
			'pos'        => 0,
			'added'      => 0,
			'upgraded'   => 0,
		];
		$ok  = add_option( 'wcdpr_import_' . $id . '_urls', $urls, '', 'no' ) && add_option( 'wcdpr_import_' . $id, $job, '', 'no' );
		wcdpr_back( [ 'tab' => 'import', 'job' => $id, 'msg' => $ok ? 'previewing' : 'db' ] );
	}
);

add_action(
	'wp_ajax_wcdpr_import_step',
	static function (): void {
		check_ajax_referer( 'wcdpr_import', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Nincs jogosultság.', 403 );
		}
		$id    = (string) ( $_POST['job'] ?? '' );
		$phase = 'import' === ( $_POST['phase'] ?? '' ) ? 'import' : 'classify';
		if ( ! wcdpr_import_id_ok( $id ) || ! wcdpr_ready() ) {
			wp_send_json_error( 'Ismeretlen import.' );
		}

		$token = wcdpr_lock_acquire( 'wcdpr_lock_import_' . $id, 60 );
		if ( false === $token ) {
			wp_send_json_success( [ 'busy' => true ] );
		}

		$response = null;
		$failure  = '';
		try {
			$job  = wcdpr_import_load( $id );
			$urls = get_option( 'wcdpr_import_' . $id . '_urls' );
			if ( ! $job || ! is_array( $urls ) ) {
				$failure = 'Az import nem található (két nap után törlődik). Futtass új Dry runt.';
			} else {
				$response = 'import' === $phase ? wcdpr_import_run_step( $job, $urls ) : wcdpr_import_classify_step( $job, $urls );
				update_option( 'wcdpr_import_' . $id, $job, false );
			}
		} finally {
			wcdpr_lock_release( 'wcdpr_lock_import_' . $id, $token );
		}

		if ( '' !== $failure ) {
			wp_send_json_error( $failure );
		}
		wp_send_json_success( $response );
	}
);

add_action(
	'admin_menu',
	static function (): void {
		add_submenu_page( 'woocommerce', 'Törölt termék-URL-ek', 'Törölt termék-URL-ek', 'manage_woocommerce', 'wc-deleted-product-urls', 'wcdpr_admin_page' );
	}
);

function wcdpr_admin_import_tab(): void {
	$id  = (string) ( $_GET['job'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$id  = wcdpr_import_id_ok( $id ) ? $id : wcdpr_import_latest_id();
	$job = '' !== $id ? wcdpr_import_load( $id ) : null;
	?>
	<p>Régi termék-URL-ek felvétele listából: Search Console-export, régi Google / Meta / Árukereső feed, CSV vagy egyszerű lista. A fájlból csak a saját webhely termék-URL-jei kerülnek feldolgozásra; távoli címeket nem töltünk le.</p>
	<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="wcdpr-import-form">
		<input type="hidden" name="action" value="wcdpr_import_preview">
		<?php wp_nonce_field( 'wcdpr_import_preview' ); ?>
		<p><textarea name="urls" rows="6" class="large-text" placeholder="https://…/shop/kategoria/termek/"></textarea></p>
		<p><input type="file" name="file" accept=".txt,.csv,.tsv,.xml"> (TXT, CSV, TSV, XML, max. 5 MB, max. 10 000 URL)</p>
		<fieldset><legend><strong>A lista forrása</strong></legend>
			<p><label><input type="radio" name="confidence" value="uncertain" checked> <strong>Bizonytalan</strong> (Search Console 404-lista, szervernapló, kézi lista): a cím nem biztos, hogy valódi termék volt. 302 a legközelebbi, legalább <?php echo (int) wcdpr_settings()['heuristic_min_depth']; ?>. szintű kategóriára; ha nincs ilyen, 404 marad.</label></p>
			<p><label><input type="radio" name="confidence" value="confirmed"> <strong>Megerősített termék-URL-ek</strong> (régi termékfeed, Merchant Center- vagy Meta-katalógus-export): 301 a kategóriára; ha nem maradt kapcsolódó kategória, 410.</label></p>
		</fieldset>
		<?php submit_button( 'Dry run', 'secondary' ); ?>
	</form>
	<?php
	if ( ! $job ) {
		return;
	}
	$labels = [
		'new'         => 'Új, felvehető',
		'upgrade'     => 'Megerősítendő (bizonytalan → megerősített)',
		'live'        => 'Élő termék (kihagyva)',
		'exists'      => 'Már szerepel (kihagyva)',
		'manual'      => 'Kézi átirányítás (érintetlen)',
		'external'    => 'Más domain (elutasítva)',
		'invalid'     => 'Érvénytelen (elutasítva)',
		'not_product' => 'Nem termék-URL (kihagyva)',
	];
	$total      = (int) $job['total'];
	$classified = (int) $job['cpos'] >= $total;
	$importable = (int) ( $job['counts']['new'] ?? 0 ) + (int) ( $job['counts']['upgrade'] ?? 0 );
	?>
	<h2>Dry run (<?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $job['created'] ) ); ?>, <?php echo 'confirmed' === $job['confidence'] ? 'megerősített forrás' : 'bizonytalan forrás'; ?>, <?php echo (int) $total; ?> URL)</h2>
	<div id="wcdpr-import" data-job="<?php echo esc_attr( $id ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wcdpr_import' ) ); ?>">
	<?php if ( ! $classified ) : ?>
		<p id="wcdpr-classify-running">Dry run folyamatban, semmi nem változik: <span id="wcdpr-import-progress"><?php echo (int) $job['cpos']; ?> / <?php echo (int) $total; ?></span></p>
	<?php else : ?>
		<table class="widefat striped" style="max-width:600px;"><tbody>
			<?php foreach ( $labels as $k => $l ) : ?>
				<tr><td><?php echo esc_html( $l ); ?></td><td><?php echo (int) ( $job['counts'][ $k ] ?? 0 ); ?></td></tr>
			<?php endforeach; ?>
		</tbody></table>
		<p><button class="button button-primary" id="wcdpr-import-run" <?php disabled( (int) $job['pos'] >= $total || ! $importable ); ?>>Import indítása (<?php echo (int) $importable; ?> URL)</button>
			<span id="wcdpr-import-progress"><?php echo (int) $job['pos'] >= $total ? 'Kész: ' . (int) $job['added'] . ' új, ' . (int) $job['upgraded'] . ' megerősítve.' : ''; ?></span></p>
		<table class="widefat striped"><thead><tr><th>URL (első 100)</th><th>Besorolás</th><th>Ide fog vinni</th></tr></thead><tbody>
			<?php foreach ( (array) $job['sample'] as $s ) : ?>
				<tr><td><code><?php echo esc_html( $s[0] ); ?></code></td><td><?php echo esc_html( $labels[ $s[1] ] ?? $s[1] ); ?></td><td><?php echo esc_html( $s[2] ); ?></td></tr>
			<?php endforeach; ?>
		</tbody></table>
	<?php endif; ?>
	</div>
	<script>
	(() => {
		const root = document.getElementById('wcdpr-import');
		const progress = document.getElementById('wcdpr-import-progress');
		const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
		const run = async (phase) => {
			for (let i = 0; i < 5000; i++) {
				let data;
				try {
					const response = await fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'wcdpr_import_step', nonce: root.dataset.nonce, job: root.dataset.job, phase: phase }) });
					const result = await response.json();
					if (!result.success) throw new Error(result.data || 'Hiba');
					data = result.data;
				} catch (error) {
					progress.textContent += ' – HIBA: ' + error.message + ' (a folytatáshoz töltsd újra az oldalt)';
					return false;
				}
				if (data.busy) { await sleep(1500); continue; }
				progress.textContent = data.processed + ' / ' + data.total + (data.error ? ' – HIBA: ' + data.error + ' (a folytatáshoz töltsd újra az oldalt)' : '');
				if (data.error) return false;
				if (data.done) {
					if (phase === 'import') progress.textContent += ' – KÉSZ: ' + data.added + ' új, ' + data.upgraded + ' megerősítve.';
					return true;
				}
			}
			return false;
		};
		if (document.getElementById('wcdpr-classify-running')) {
			run('classify').then((ok) => { if (ok) window.location.reload(); });
		}
		const button = document.getElementById('wcdpr-import-run');
		if (button) {
			button.onclick = async () => {
				if (!confirm('A Dry run szerinti URL-ek felvétele a nyilvántartásba. Folytatod?')) return;
				button.disabled = true;
				await run('import');
			};
		}
	})();
	</script>
	<?php
}

function wcdpr_admin_page(): void {
	global $wpdb;

	$tab  = sanitize_key( $_GET['tab'] ?? 'overview' );
	$msgs = [
		'saved'      => [ 'success', 'Mentve.' ],
		'retried'    => [ 'success', 'Visszamenőleges feldolgozás lefuttatva.' ],
		'previewing' => [ 'success', 'Dry run indul; semmi nem változik, amíg el nem indítod az importot.' ],
		'bad_source' => [ 'error', 'Érvénytelen forrás-URL.' ],
		'bad_target' => [ 'error', 'Érvénytelen cél: csak a saját webhely címe vagy egy termékkategória adható meg.' ],
		'chain'      => [ 'error', 'Átirányítási láncot nem hozunk létre: a cél maga is egy aktív átirányítás forrása, vagy erre a címre már egy másik kézi átirányítás mutat.' ],
		'bad_file'   => [ 'error', 'Csak TXT, CSV, TSV vagy XML fájl, legfeljebb 5 MB.' ],
		'no_urls'    => [ 'error', 'Nem találtunk URL-t a megadott szövegben vagy fájlban.' ],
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
				<tr><th>Legfeljebb ennyi ismeretlen szint</th><td><input type="number" min="1" max="5" name="heuristic_max_unknown" value="<?php echo (int) $settings['heuristic_max_unknown']; ?>"> <span class="description">Termék-URL-nél a termék slugja is beleszámít; kategória-URL-nél a hiányzó kategóriaszintek száma.</span></td></tr>
				<tr><th>Törölt kategóriák</th><td><label><input type="checkbox" name="category" value="1" <?php checked( (bool) ( ( (array) get_option( 'wcdpr_settings', [] ) )['category'] ?? 1 ) ); ?>> Nem létező kategória-URL-ek (pl. törölt alkategória) átirányítása a legközelebbi élő szülőkategóriára</label><p class="description">Csak 404-es címeken fut: ha a kategória újra létrejön, az oldala azonnal újra elérhető, átirányítás nélkül.</p></td></tr>
				<tr><th>Státuszkód (törölt kategória)</th><td><select name="category_status"><option value="301" <?php selected( $settings['category_status'], 301 ); ?>>301 – végleges (ajánlott)</option><option value="302" <?php selected( $settings['category_status'], 302 ); ?>>302 – ideiglenes</option></select></td></tr>
				<tr><th>Legalább ilyen mély kategóriára (törölt kategória)</th><td><input type="number" min="1" max="5" name="category_min_depth" value="<?php echo (int) $settings['category_min_depth']; ?>"> <span class="description">1 = egy törölt második szintű kategória a főkategóriára mehet.</span></td></tr>
				<tr><th>Tájékoztató sáv</th><td><label><input type="checkbox" name="notice" value="1" <?php checked( $settings['notice'] ); ?>> Üzenet a célkategória oldalán (csak átirányítás után)</label></td></tr>
				<tr><th>Statisztika</th><td><label><input type="checkbox" name="stats" value="1" <?php checked( $settings['stats'] ); ?>> Mintavételes találatszámlálás</label> &nbsp; Megőrzés: <input type="number" min="1" max="365" name="retention_days" value="<?php echo (int) $settings['retention_days']; ?>"> nap</td></tr>
				<tr><th>Továbbvitt paraméterek</th><td><input type="text" class="large-text" name="params" value="<?php echo esc_attr( $settings['params'] ); ?>"><p class="description">Vesszővel elválasztva; a <code>utm_*</code> minden utm_ paramétert enged. Kosár-, rendelés-, nonce-, munkamenet-, belépési és átirányítási paraméter (pl. add-to-cart, redirect_to, token) itt sem engedélyezhető.</p></td></tr>
			</table>
			<?php submit_button( 'Mentés' ); ?>
		</form>
		<?php
	} elseif ( 'import' === $tab ) {
		wcdpr_admin_import_tab();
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
		$sql     = 'SELECT * FROM ' . wcdpr_table() . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY updated DESC LIMIT 50 OFFSET ' . ( ( $paged - 1 ) * 50 );
		$rows    = wcdpr_rows( $sql, $args );
		$erow    = 32 === strlen( $edit ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wcdpr_table() . ' WHERE path_hash = %s', $edit ) ) : null;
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
							'taxonomy'          => 'product_cat',
							'name'              => 'target_term',
							'hierarchical'      => true,
							'hide_empty'        => false,
							'show_option_none'  => '— automatikus —',
							'option_none_value' => 0,
							'selected'          => $erow && preg_match( '/^term:(\d+)$/', (string) $erow->target, $tm ) ? (int) $tm[1] : 0,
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
		wcdpr_admin_overview( $settings );
	}
	echo '</div>';
}

function wcdpr_admin_overview( array $settings ): void {
	global $wpdb;

	$prev   = $wpdb->suppress_errors( true );
	$counts = $wpdb->get_results( 'SELECT method, state, enabled, COUNT(*) AS n FROM ' . wcdpr_table() . ' GROUP BY method, state, enabled' );
	$db_err = (string) $wpdb->last_error;
	$wpdb->suppress_errors( $prev );

	$cutoff  = gmdate( 'Y-m-d H:i:s', time() - $settings['retention_days'] * DAY_IN_SECONDS );
	$stats   = wcdpr_ready() ? wcdpr_rows( 'SELECT kind, SUM(hits) AS n FROM ' . wcdpr_stats_table() . " WHERE kind LIKE 'day\\_%%' AND last_hit >= %s GROUP BY kind", [ $cutoff ] ) : [];
	$sum     = [ 'manual' => 0, 'registry' => 0, 'category' => 0, 'heuristic' => 0 ];
	foreach ( $stats as $s ) {
		$sum[ substr( (string) $s->kind, 4 ) ] = (int) $s->n;
	}
	$install  = get_option( 'wcdpr_install_error' );
	$errors   = (array) get_option( 'wcdpr_errors', [] );
	$backfill = get_option( 'wcdpr_backfill', '0' );
	$total    = 0;
	$enabled  = 0;
	$by       = [];
	foreach ( (array) $counts as $c ) {
		$total   += (int) $c->n;
		$enabled += (int) $c->enabled ? (int) $c->n : 0;
		$by[ $c->method . ' / ' . $c->state ] = (int) ( $by[ $c->method . ' / ' . $c->state ] ?? 0 ) + (int) $c->n;
	}
	?>
	<h2>Állapot</h2>
	<table class="widefat striped" style="max-width:900px;" id="wcdpr-health"><tbody>
		<tr><td>Nyilvántartás</td><td><?php echo wcdpr_ready() && '' === $db_err ? 'Rendben (séma v' . esc_html( WCDPR_DB_VERSION ) . ')' : '<strong style="color:#b32d2e">HIBA</strong>: ' . esc_html( is_array( $install ) ? $install['error'] : ( '' !== $db_err ? $db_err : 'nincs telepítve' ) ); ?></td></tr>
		<tr><td>Visszamenőleges feldolgozás (lomtárban lévő termékek)</td><td><?php echo 'done' === $backfill ? 'Kész' : 'Folyamatban (#' . (int) $backfill . '-ig)'; ?><?php echo get_option( 'wcdpr_backfill_error' ) ? ' – <strong style="color:#b32d2e">' . esc_html( (string) get_option( 'wcdpr_backfill_error' ) ) . '</strong>' : ''; ?></td></tr>
		<tr><td>Írási hibák</td><td id="wcdpr-errors">
			<?php if ( ! $errors ) : ?>
				Nincs
			<?php else : ?>
				<strong style="color:#b32d2e">HIBA</strong> – a legutóbbiak:
				<ul style="margin:4px 0 0 16px;list-style:disc;">
					<?php foreach ( array_slice( $errors, 0, 5 ) as $e ) : ?>
						<li><?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $e[0] ) . ' – ' . $e[1] . ( ! empty( $e[4] ) ? ' (#' . (int) $e[4] . ')' : '' ) . ': ' . $e[2] . ( (int) $e[3] > 1 ? ' (' . (int) $e[3] . '×)' : '' ) ); ?></li>
					<?php endforeach; ?>
				</ul>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="wcdpr_clear_errors"><?php wp_nonce_field( 'wcdpr_clear_errors' ); ?><?php submit_button( 'Hibalista törlése', 'secondary small', '', false ); ?></form>
			<?php endif; ?>
		</td></tr>
		<tr><td>Régi URL-ek felismerése</td><td><?php echo $settings['heuristic'] ? 'Bekapcsolva (' . (int) $settings['heuristic_status'] . ', min. mélység ' . (int) $settings['heuristic_min_depth'] . ')' : 'Kikapcsolva'; ?></td></tr>
		<tr><td>Törölt kategóriák</td><td><?php echo $settings['category'] ? 'Bekapcsolva (' . (int) $settings['category_status'] . ', min. mélység ' . (int) $settings['category_min_depth'] . ')' : 'Kikapcsolva'; ?></td></tr>
		<tr><td>Tartós objektum-gyorsítótár</td><td><?php echo wp_using_ext_object_cache() ? 'Igen' : 'Nem (a célok kérésenként számolódnak)'; ?></td></tr>
	</tbody></table>
	<?php if ( ! wcdpr_ready() || 'done' !== $backfill ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="wcdpr_backfill_retry"><?php wp_nonce_field( 'wcdpr_backfill_retry' ); ?><?php submit_button( 'Újrapróbálás', 'secondary', '', false ); ?></form>
	<?php endif; ?>

	<h2>Bejegyzések</h2>
	<table class="widefat striped" style="max-width:900px;"><tbody>
		<tr><td>Összesen</td><td><?php echo (int) $total; ?></td></tr>
		<tr><td>Aktív / kikapcsolt</td><td><?php echo (int) $enabled; ?> / <?php echo (int) ( $total - $enabled ); ?></td></tr>
		<?php foreach ( $by as $k => $n ) : ?>
			<tr><td><?php echo esc_html( $k ); ?></td><td><?php echo (int) $n; ?></td></tr>
		<?php endforeach; ?>
	</tbody></table>

	<h2>Átirányítások az utolsó <?php echo (int) $settings['retention_days']; ?> napban (becslés)</h2>
	<table class="widefat striped" style="max-width:900px;" id="wcdpr-daily"><tbody>
		<tr><td>Kézi</td><td><?php echo (int) $sum['manual']; ?></td></tr>
		<tr><td>Nyilvántartás / import</td><td><?php echo (int) $sum['registry']; ?></td></tr>
		<tr><td>Törölt kategória</td><td><?php echo (int) $sum['category']; ?></td></tr>
		<tr><td>Felismert régi URL</td><td><?php echo (int) $sum['heuristic']; ?></td></tr>
	</tbody></table>

	<?php
	$lists = [
		'redirected' => [ 'Leggyakrabban kért régi termék- és kategória-URL-ek (átirányítva)', 'Ezekre a megszűnt termékekre és kategóriákra van a legnagyobb kereslet: érdemes lehet visszahozni vagy cseretermékre / más kategóriára irányítani őket.', 'Cseretermék / cél megadása' ],
		'unresolved' => [ 'Nem feloldható termék- és kategória-URL-ek', 'Termék- vagy kategóriaszerű címek, amelyekhez nem találtunk megfelelő kategóriát (404 maradt).', 'Átirányítás megadása' ],
	];
	foreach ( $lists as $kind => $meta ) :
		$rows = wcdpr_ready() ? wcdpr_rows( 'SELECT path, hits, last_hit FROM ' . wcdpr_stats_table() . ' WHERE kind = %s AND last_hit >= %s ORDER BY hits DESC, last_hit DESC LIMIT 30', [ $kind, $cutoff ] ) : [];
		?>
		<h2><?php echo esc_html( $meta[0] ); ?></h2>
		<p class="description"><?php echo esc_html( $meta[1] ); ?> Becsült kérések, nem egyedi látogatók.</p>
		<table class="widefat striped" id="wcdpr-<?php echo esc_attr( $kind ); ?>"><thead><tr><th>URL</th><th>Becsült kérés</th><th>Utolsó</th><th></th></tr></thead><tbody>
			<?php foreach ( $rows as $r ) : ?>
				<tr><td><code>/<?php echo esc_html( rawurldecode( (string) $r->path ) ); ?>/</code></td><td><?php echo (int) $r->hits; ?></td><td><?php echo esc_html( (string) $r->last_hit ); ?></td><td><a href="<?php echo esc_url( wcdpr_admin_url( [ 'tab' => 'redirects', 'source' => '/' . $r->path . '/' ] ) ); ?>"><?php echo esc_html( $meta[2] ); ?></a></td></tr>
			<?php endforeach; ?>
		</tbody></table>
		<?php
	endforeach;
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
