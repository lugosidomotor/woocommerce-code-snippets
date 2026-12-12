<?php
/**
 * Snippet Name: Clean Empty WooCommerce Product Categories (DB-Verified, Admin UI)
 * Repository:   https://github.com/lugosidomotor/woocommerce-code-snippets
 * Path:         snippets/clean-empty-product-categories/snippet.php
 * License:      GPL-2.0-or-later
 *
 * Adds an "Üres kategóriák" page under the WooCommerce admin menu that finds and deletes ONLY
 * 100% empty `product_cat` terms. Emptiness is read directly from `wp_term_relationships` +
 * `wp_posts` (avoiding WooCommerce's filtered `$term->count` trap).
 *
 * A category is deletable only if ALL of these hold:
 *   - no product in any status except auto-draft (published, draft, private, pending, scheduled AND
 *     trashed products all protect it) and WooCommerce's `product_count_product_cat` meta is 0;
 *   - nothing links to it: navigation menus (category items and custom links), post / page / product
 *     content, reusable and navigation blocks, Elementor data, widgets, theme mods, term descriptions,
 *     WooCommerce / Flatsome category shortcodes and blocks;
 *   - it is not protected by hand (checkbox on the category edit screen, term meta
 *     `_wc_cleanup_protected` = `yes`, or the `wcec_protected_term_ids` filter);
 *   - it is not the default product category, and none of its descendants is protected.
 *
 * Safety model:
 *   - The Dry run stores an approval snapshot (category IDs, deepest first) for the current user;
 *     deletion only ever touches categories from that snapshot, each re-checked right before deletion.
 *   - Fail-closed: a failed database query stops the run; nothing is deleted unless safety is proven.
 *   - A shared, owner-token maintenance lock (also used by the product cleanup snippet) guarantees
 *     that no two cleanup batches ever run at the same time. Progress is kept on the server.
 *
 * Usage:
 *   1. Back up your database.
 *   2. Paste into WPCode / Code Snippets (PHP Snippet, admin area / Run Everywhere) and Activate.
 *   3. Open WooCommerce → Üres kategóriák, click "Dry run" and review the list.
 *   4. Click "Üres kategóriák törlése" and confirm.
 *   5. Deactivate / remove this snippet after cleanup (the protection checkbox disappears with it,
 *      the stored protections stay).
 *
 * Note: the admin UI labels are in Hungarian.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Shared maintenance lock (identical in the product cleanup snippet, guarded so both can be active).
 */
if ( ! function_exists( 'wc_maint_lock_acquire' ) ) {
	function wc_maint_lock_acquire( int $ttl = 300 ) {
		global $wpdb;

		$name = 'wc_maintenance_lock';
		$now  = time();

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) < %d",
				$name,
				$now
			)
		);

		$token    = wp_generate_uuid4();
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$name,
				( $now + $ttl ) . '|' . $token
			)
		);
		wp_cache_delete( $name, 'options' );

		return 1 === (int) $inserted ? $token : false;
	}

	function wc_maint_lock_release( string $token ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
				'wc_maintenance_lock',
				'%|' . $wpdb->esc_like( $token )
			)
		);
		wp_cache_delete( 'wc_maintenance_lock', 'options' );
	}
}

/**
 * Throws if the last $wpdb query failed, so callers fail closed.
 */
function wcec_assert_db_ok( string $context ): void {
	global $wpdb;

	if ( '' !== (string) $wpdb->last_error ) {
		throw new RuntimeException( $context . ': ' . $wpdb->last_error );
	}
}

/**
 * All product categories as slug => term_id (slugs are unique within a taxonomy).
 */
function wcec_slug_map(): array {
	global $wpdb;

	$rows = $wpdb->get_results(
		"SELECT t.term_id, t.slug FROM {$wpdb->terms} t
		INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
		WHERE tt.taxonomy = 'product_cat'"
	);
	wcec_assert_db_ok( 'Category list failed' );

	$map = [];
	foreach ( (array) $rows as $r ) {
		$map[ strtolower( rawurldecode( (string) $r->slug ) ) ] = (int) $r->term_id;
	}
	return $map;
}

/**
 * Finds category references in a piece of text: category URLs, ?product_cat= links,
 * WooCommerce / Flatsome shortcodes and block attributes.
 */
function wcec_refs_in_text( string $text, array $slug_map, string $base ): array {
	$ids  = [];
	$text = str_replace( '\\/', '/', $text ); // Elementor / JSON-escaped URLs.

	$add_slug = static function ( string $slug ) use ( &$ids, $slug_map ): void {
		$key = strtolower( rawurldecode( trim( $slug ) ) );
		if ( '' !== $key && isset( $slug_map[ $key ] ) ) {
			$ids[] = $slug_map[ $key ];
		}
	};

	// /product-category/parent/child/ points to "child" (its ancestors are protected by the descendant rule).
	if ( '' !== $base && preg_match_all( '#/' . preg_quote( $base, '#' ) . '/([^"\'\s<>?\#\]\)\\\\]+)#i', $text, $m ) ) {
		foreach ( $m[1] as $path ) {
			$segments = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
			// Strip pagination and feed suffixes: /product-category/x/page/2/, /product-category/x/feed/.
			if ( count( $segments ) >= 2 && 'page' === $segments[ count( $segments ) - 2 ] && ctype_digit( end( $segments ) ) ) {
				array_splice( $segments, -2 );
			}
			if ( $segments && 'feed' === end( $segments ) ) {
				array_pop( $segments );
			}
			if ( $segments ) {
				$add_slug( (string) end( $segments ) );
			}
		}
	}

	// ?product_cat=slug
	if ( preg_match_all( '#[?&](?:amp;)?product_cat=([^&"\'\s<>]+)#i', $text, $m ) ) {
		foreach ( $m[1] as $slug ) {
			$add_slug( $slug );
		}
	}

	// [product_category category="x"], [products category="a,b"], [ux_product_categories ids="12,13"], [ux_products cat="12"] …
	if ( preg_match_all( '#\[(?:product_category|product_categories|products|ux_product_categories|ux_products|ux_product_flip)\b[^\]]*\]#i', $text, $m ) ) {
		foreach ( $m[0] as $shortcode ) {
			if ( preg_match_all( '#\b(?:category|categories|cat|ids|parent)\s*=\s*["\']([^"\']+)["\']#i', $shortcode, $a ) ) {
				foreach ( $a[1] as $list ) {
					foreach ( explode( ',', $list ) as $item ) {
						$item = trim( $item );
						if ( ctype_digit( $item ) ) {
							$ids[] = (int) $item;
						} else {
							$add_slug( $item );
						}
					}
				}
			}
		}
	}

	// Block attributes such as "categories":[12,34] or "categoryId":12 inside <!-- wp:... --> comments.
	if ( preg_match_all( '#<!--\s*wp:[^>]*-->#', $text, $m ) ) {
		foreach ( $m[0] as $block ) {
			if ( preg_match_all( '#"(?:categories|category|categoryId|categoryIds|catIds|product_cat)"\s*:\s*\[?\s*([0-9][0-9,\s]*)#i', $block, $a ) ) {
				foreach ( $a[1] as $list ) {
					foreach ( preg_split( '#[\s,]+#', trim( $list ) ) as $item ) {
						if ( ctype_digit( $item ) ) {
							$ids[] = (int) $item;
						}
					}
				}
			}
		}
	}

	return $ids;
}

/**
 * Category IDs referenced anywhere on the site: menus (category items + custom links), content of
 * all post types (pages, posts, products, blocks, navigation, templates, Flatsome blocks …),
 * Elementor data, widgets, theme mods and term descriptions. Throws on database errors.
 */
function wcec_referenced_term_ids(): array {
	global $wpdb;

	$structure = function_exists( 'wc_get_permalink_structure' ) ? wc_get_permalink_structure() : [];
	$base      = trim( (string) ( $structure['category_rewrite_slug'] ?? 'product-category' ), '/' );
	$slug_map  = wcec_slug_map();
	$ids       = [];

	// Menu items pointing to a product category.
	$menu = $wpdb->get_col(
		"SELECT pm2.meta_value
		FROM {$wpdb->postmeta} pm
		INNER JOIN {$wpdb->postmeta} pm2 ON pm2.post_id = pm.post_id AND pm2.meta_key = '_menu_item_object_id'
		INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'nav_menu_item' AND p.post_status = 'publish'
		WHERE pm.meta_key = '_menu_item_object' AND pm.meta_value = 'product_cat'"
	);
	wcec_assert_db_ok( 'Menu lookup failed' );
	$ids = array_merge( $ids, array_map( 'intval', (array) $menu ) );

	$like_base = '%' . $wpdb->esc_like( $base . '/' ) . '%';
	$patterns  = [ $like_base, '%product_cat=%', '%[product_categor%', '%[products %', '%[ux_product%', '%wp:woocommerce/%' ];
	$where     = implode( ' OR ', array_fill( 0, count( $patterns ), 'post_content LIKE %s' ) );

	// Post content of every real post type (menus' custom links are checked below).
	$posts = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT post_content FROM {$wpdb->posts}
			WHERE post_status IN ('publish', 'private', 'draft', 'pending', 'future')
			  AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'attachment')
			  AND ( {$where} )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$patterns
		)
	);
	wcec_assert_db_ok( 'Content lookup failed' );

	// Menu custom links and Elementor data.
	$meta = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->postmeta}
			WHERE meta_key IN ('_menu_item_url', '_elementor_data') AND ( meta_value LIKE %s OR meta_value LIKE %s )",
			$like_base,
			'%' . $wpdb->esc_like( str_replace( '/', '\\/', $base . '/' ) ) . '%'
		)
	);
	wcec_assert_db_ok( 'Meta lookup failed' );

	// Widgets and theme mods (e.g. Flatsome header / footer HTML).
	$options = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options}
			WHERE ( option_name LIKE 'widget\\_%' OR option_name LIKE 'theme\\_mods\\_%' ) AND option_value LIKE %s",
			$like_base
		)
	);
	wcec_assert_db_ok( 'Widget lookup failed' );

	// Term descriptions (categories linking to other categories).
	$descriptions = $wpdb->get_col(
		$wpdb->prepare( "SELECT description FROM {$wpdb->term_taxonomy} WHERE description LIKE %s", $like_base )
	);
	wcec_assert_db_ok( 'Term description lookup failed' );

	foreach ( array_merge( (array) $posts, (array) $meta, (array) $options, (array) $descriptions ) as $text ) {
		$ids = array_merge( $ids, wcec_refs_in_text( (string) $text, $slug_map, $base ) );
	}

	return array_fill_keys( array_filter( array_map( 'intval', $ids ) ), true );
}

/**
 * Hand-protected categories (term meta checkbox + filter). Throws on database errors.
 */
function wcec_manual_term_ids(): array {
	global $wpdb;

	$ids = $wpdb->get_col(
		"SELECT tm.term_id FROM {$wpdb->termmeta} tm
		INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = 'product_cat'
		WHERE tm.meta_key = '_wc_cleanup_protected' AND tm.meta_value = 'yes'"
	);
	wcec_assert_db_ok( 'Protection lookup failed' );

	$ids = array_merge( array_map( 'intval', (array) $ids ), array_map( 'intval', (array) apply_filters( 'wcec_protected_term_ids', [] ) ) );

	return array_fill_keys( array_filter( $ids ), true );
}

/**
 * WooCommerce's cached product counts per category, read directly so a failure is detectable.
 */
function wcec_meta_counts(): array {
	global $wpdb;

	$rows = $wpdb->get_results(
		"SELECT term_id, meta_value FROM {$wpdb->termmeta} WHERE meta_key = 'product_count_product_cat'"
	);
	wcec_assert_db_ok( 'Count lookup failed' );

	$counts = [];
	foreach ( (array) $rows as $r ) {
		$counts[ (int) $r->term_id ] = (int) $r->meta_value;
	}
	return $counts;
}

/**
 * Reads every product category with its real usage and classifies it. Returns deletable terms
 * deepest-first. Throws on any database error.
 */
function wcec_scan(): array {
	global $wpdb;

	$default_cat = (int) get_option( 'default_product_cat', 0 );

	$rows = $wpdb->get_results(
		"SELECT t.term_id, t.name, t.slug, tt.term_taxonomy_id, tt.parent,
			(
				SELECT COUNT(DISTINCT tr.object_id)
				FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				WHERE tr.term_taxonomy_id = tt.term_taxonomy_id
				  AND p.post_type = 'product'
				  AND p.post_status NOT IN ('trash', 'auto-draft')
			) AS live_products,
			(
				SELECT COUNT(DISTINCT tr2.object_id)
				FROM {$wpdb->term_relationships} tr2
				INNER JOIN {$wpdb->posts} p2 ON p2.ID = tr2.object_id
				WHERE tr2.term_taxonomy_id = tt.term_taxonomy_id
				  AND p2.post_type = 'product'
				  AND p2.post_status = 'publish'
			) AS published_products,
			(
				SELECT COUNT(DISTINCT tr3.object_id)
				FROM {$wpdb->term_relationships} tr3
				INNER JOIN {$wpdb->posts} p3 ON p3.ID = tr3.object_id
				WHERE tr3.term_taxonomy_id = tt.term_taxonomy_id
				  AND p3.post_type = 'product'
				  AND p3.post_status = 'trash'
			) AS trashed_products
		FROM {$wpdb->terms} t
		INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
		WHERE tt.taxonomy = 'product_cat'"
	);
	wcec_assert_db_ok( 'Category scan failed' );
	if ( ! is_array( $rows ) ) {
		throw new RuntimeException( 'Category scan returned no result.' );
	}

	$meta_counts = wcec_meta_counts();
	$referenced  = wcec_referenced_term_ids();
	$manual      = wcec_manual_term_ids();

	$by_id    = [];
	$children = [];
	foreach ( $rows as $r ) {
		$tid           = (int) $r->term_id;
		$r->meta_count = $meta_counts[ $tid ] ?? 0;
		$by_id[ $tid ] = $r;
		$children[ (int) $r->parent ][] = $tid;
	}

	$is_protected_itself = static function ( int $tid ) use ( $by_id, $referenced, $manual, $default_cat ): bool {
		$r = $by_id[ $tid ];
		return $tid === $default_cat ||
			isset( $referenced[ $tid ] ) ||
			isset( $manual[ $tid ] ) ||
			(int) $r->live_products > 0 ||
			(int) $r->trashed_products > 0 ||
			(int) $r->meta_count > 0;
	};

	// A protected descendant protects all of its ancestors. Memoized; a hierarchy loop fails closed.
	$memo                     = [];
	$has_protected_descendant = static function ( int $tid, array $path = [] ) use ( &$has_protected_descendant, &$memo, $by_id, $children, $is_protected_itself ): bool {
		if ( isset( $memo[ $tid ] ) ) {
			return $memo[ $tid ];
		}
		if ( isset( $path[ $tid ] ) ) {
			return true;
		}
		$path[ $tid ] = true;

		foreach ( $children[ $tid ] ?? [] as $cid ) {
			if ( isset( $by_id[ $cid ] ) && ( $is_protected_itself( $cid ) || $has_protected_descendant( $cid, $path ) ) ) {
				return $memo[ $tid ] = true;
			}
		}

		return $memo[ $tid ] = false;
	};

	$path_of = static function ( int $tid ) use ( $by_id ): array {
		$names = [];
		$seen  = [];
		while ( $tid && isset( $by_id[ $tid ] ) && ! isset( $seen[ $tid ] ) ) {
			$seen[ $tid ] = true;
			array_unshift( $names, html_entity_decode( (string) $by_id[ $tid ]->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$tid = (int) $by_id[ $tid ]->parent;
		}
		return $names;
	};

	$stats = [
		'total'         => count( $rows ),
		'deletable'     => 0,
		'with_products' => 0,
		'draft_only'    => 0,
		'trash_only'    => 0,
		'referenced'    => 0,
		'protected'     => 0,
		'parents'       => 0,
		'stale'         => 0,
		'default'       => isset( $by_id[ $default_cat ] ) ? 1 : 0,
	];
	$deletable = [];

	foreach ( $rows as $r ) {
		$tid = (int) $r->term_id;

		if ( $tid === $default_cat ) {
			continue;
		}
		if ( (int) $r->live_products > 0 ) {
			if ( 0 === (int) $r->published_products ) {
				$stats['draft_only']++;
			} else {
				$stats['with_products']++;
			}
			continue;
		}
		if ( (int) $r->trashed_products > 0 ) {
			$stats['trash_only']++;
			continue;
		}
		if ( isset( $manual[ $tid ] ) ) {
			$stats['protected']++;
			continue;
		}
		if ( isset( $referenced[ $tid ] ) ) {
			$stats['referenced']++;
			continue;
		}
		// Checked before the meta count: WooCommerce's count includes products of subcategories.
		if ( $has_protected_descendant( $tid ) ) {
			$stats['parents']++;
			continue;
		}
		if ( (int) $r->meta_count > 0 ) {
			$stats['stale']++;
			continue;
		}

		$path        = $path_of( $tid );
		$deletable[] = [
			'id'    => $tid,
			'slug'  => (string) $r->slug,
			'path'  => implode( ' › ', $path ),
			'depth' => count( $path ),
		];
	}

	// Deepest first, so children are always deleted before their parents.
	usort(
		$deletable,
		static function ( array $a, array $b ): int {
			return [ $b['depth'], $a['path'] ] <=> [ $a['depth'], $b['path'] ];
		}
	);

	$stats['deletable'] = count( $deletable );

	return [ 'stats' => $stats, 'deletable' => $deletable ];
}

/**
 * Fresh, per-term check right before deletion. $context carries the referenced / manual sets of the
 * current batch. Throws on database errors.
 */
function wcec_term_is_still_empty( int $term_id, array $context ): bool {
	global $wpdb;

	$term = get_term( $term_id, 'product_cat' );
	if ( ! $term instanceof WP_Term ) {
		return false;
	}
	if (
		$term_id === (int) get_option( 'default_product_cat', 0 ) ||
		isset( $context['referenced'][ $term_id ] ) ||
		isset( $context['manual'][ $term_id ] )
	) {
		return false;
	}

	$meta = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->termmeta} WHERE term_id = %d AND meta_key = 'product_count_product_cat' LIMIT 1",
			$term_id
		)
	);
	wcec_assert_db_ok( 'Count check failed for category #' . $term_id );
	if ( (int) $meta > 0 ) {
		return false;
	}

	$children = $wpdb->get_var(
		$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'product_cat' AND parent = %d", $term_id )
	);
	wcec_assert_db_ok( 'Child check failed for category #' . $term_id );
	if ( null === $children || (int) $children > 0 ) {
		return false; // Never re-parent anything.
	}

	$used = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*)
			FROM {$wpdb->term_relationships} tr
			INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
			WHERE tr.term_taxonomy_id = %d
			  AND p.post_type = 'product'
			  AND p.post_status <> 'auto-draft'",
			(int) $term->term_taxonomy_id
		)
	);
	wcec_assert_db_ok( 'Usage check failed for category #' . $term_id );
	if ( null === $used ) {
		throw new RuntimeException( 'Usage check returned no result for category #' . $term_id );
	}

	return 0 === (int) $used;
}

function wcec_snapshot_key(): string {
	return 'wcec_snapshot_' . get_current_user_id();
}

function wcec_get_snapshot(): ?array {
	$snapshot = get_option( wcec_snapshot_key(), null );
	if ( ! is_array( $snapshot ) || (int) ( $snapshot['expires'] ?? 0 ) < time() ) {
		return null;
	}
	return $snapshot;
}

function wcec_snapshot_state(): ?array {
	$snapshot = wcec_get_snapshot();
	return $snapshot ? [
		'created' => (int) $snapshot['created'],
		'total'   => count( $snapshot['ids'] ),
		'pos'     => (int) $snapshot['pos'],
	] : null;
}

/**
 * Dry run: scan + store the approval snapshot (deletable IDs, deepest first) for 24 hours.
 */
function wcec_create_snapshot(): array {
	$scan = wcec_scan();

	update_option(
		wcec_snapshot_key(),
		[
			'created' => time(),
			'expires' => time() + DAY_IN_SECONDS,
			'ids'     => array_map( 'intval', wp_list_pluck( $scan['deletable'], 'id' ) ),
			'paths'   => wp_list_pluck( $scan['deletable'], 'path', 'id' ),
			'pos'     => 0,
		],
		false
	);

	$scan['snapshot'] = wcec_snapshot_state();
	return $scan;
}

/**
 * Deletes the next categories of the approved snapshot (max 25, ~20 s per request).
 */
function wcec_delete_batch(): array {
	if ( ! wcec_get_snapshot() ) {
		return [ 'error' => 'Nincs érvényes jóváhagyás. Futtass előbb Dry runt.', 'fatal' => true ];
	}

	$token = wc_maint_lock_acquire();
	if ( false === $token ) {
		return [ 'busy' => true ];
	}

	ignore_user_abort( true );
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	$deadline = microtime( true ) + (float) apply_filters( 'wcec_batch_seconds', 20 );
	$changed  = 0;
	$skipped  = 0;
	$error    = null;

	try {
		$snapshot = wcec_get_snapshot();
		$ids      = $snapshot['ids'];
		$pos      = (int) $snapshot['pos'];
		$context  = [
			'referenced' => wcec_referenced_term_ids(),
			'manual'     => wcec_manual_term_ids(),
		];

		for ( $n = 0; $pos < count( $ids ) && $n < 25 && microtime( true ) < $deadline; $n++ ) {
			$tid = (int) $ids[ $pos ];

			// Ismételt ellenőrzés közvetlenül a törlés előtt.
			if ( ! wcec_term_is_still_empty( $tid, $context ) ) {
				$pos++;
				$skipped++;
				continue;
			}

			$result = wp_delete_term( $tid, 'product_cat' );
			if ( true !== $result ) {
				$error = 'Nem törölhető kategória: #' . $tid . ' (' . ( $snapshot['paths'][ $tid ] ?? '' ) . ')';
				break;
			}

			$pos++;
			$changed++;
		}
	} catch ( Throwable $e ) {
		$error = sprintf( 'A feldolgozás leállt. Ebben a lépésben %d kategória törlődött, a többi érintetlen. Hiba: %s', $changed, $e->getMessage() );
	} finally {
		try {
			if ( isset( $snapshot, $pos ) ) {
				$snapshot['pos'] = $pos;
				update_option( wcec_snapshot_key(), $snapshot, false );
			}
		} finally {
			wc_maint_lock_release( $token );
		}
	}

	$total = isset( $ids ) ? count( $ids ) : 0;
	$pos   = $pos ?? 0;

	return [
		'busy'      => false,
		'changed'   => $changed,
		'skipped'   => $skipped,
		'processed' => $pos,
		'total'     => $total,
		'done'      => ! $error && $pos >= $total,
		'error'     => $error,
	];
}

/**
 * Recount WooCommerce term counts under the shared lock.
 */
function wcec_recount(): bool {
	$token = wc_maint_lock_acquire();
	if ( false === $token ) {
		return false;
	}
	try {
		if ( function_exists( 'wc_recount_all_terms' ) ) {
			wc_recount_all_terms();
		}
	} finally {
		wc_maint_lock_release( $token );
	}
	return true;
}

/*
 * "Protect from automatic cleanup" checkbox on the product category add / edit screens.
 */
add_action(
	'product_cat_add_form_fields',
	static function (): void {
		wp_nonce_field( 'wcec_protect', 'wcec_protect_nonce' );
		?>
		<div class="form-field">
			<label><input type="checkbox" name="wcec_protected" value="yes"> Védelem az automatikus kategóriatörléstől</label>
			<p>A kategória akkor is megmarad, ha nem tartalmaz termékeket.</p>
		</div>
		<?php
	}
);

add_action(
	'product_cat_edit_form_fields',
	static function ( $term ): void {
		$checked = 'yes' === get_term_meta( $term->term_id, '_wc_cleanup_protected', true );
		?>
		<tr class="form-field">
			<th scope="row">Védelem az automatikus kategóriatörléstől</th>
			<td>
				<?php wp_nonce_field( 'wcec_protect', 'wcec_protect_nonce' ); ?>
				<label><input type="checkbox" name="wcec_protected" value="yes" <?php checked( $checked ); ?>> Védett</label>
				<p class="description">A kategória akkor is megmarad, ha nem tartalmaz termékeket.</p>
			</td>
		</tr>
		<?php
	}
);

$wcec_save_protection = static function ( int $term_id ): void {
	if (
		! isset( $_POST['wcec_protect_nonce'] ) ||
		! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['wcec_protect_nonce'] ) ), 'wcec_protect' ) ||
		! current_user_can( 'manage_product_terms' )
	) {
		return;
	}

	if ( isset( $_POST['wcec_protected'] ) && 'yes' === $_POST['wcec_protected'] ) {
		update_term_meta( $term_id, '_wc_cleanup_protected', 'yes' );
	} else {
		delete_term_meta( $term_id, '_wc_cleanup_protected' );
	}
};
add_action( 'created_product_cat', $wcec_save_protection );
add_action( 'edited_product_cat', $wcec_save_protection );

add_action(
	'admin_menu',
	static function (): void {
		add_submenu_page(
			'woocommerce',
			'Üres kategóriák',
			'Üres kategóriák',
			'manage_product_terms',
			'wc-empty-categories',
			static function (): void {
				?>
				<div class="wrap">
					<h1>Üres termékkategóriák takarítása</h1>

					<p>
						Csak a teljesen üres termékkategóriákat törli. A számolás közvetlenül az adatbázisból
						történik, és a törlés csak a legutóbbi Dry run által jóváhagyott kategóriákra vonatkozik.
					</p>

					<p>
						Védett marad minden kategória, amelyben bármilyen termék van (közzétett, vázlat, privát
						vagy lomtárban lévő), amelyre bárhol hivatkozás mutat (menü, oldal, termékleírás, blokk,
						widget, Elementor), amelyet kézzel védetté tettél (a kategória szerkesztőoldalán),
						amelynek védett alkategóriája van, és az alapértelmezett kategória.
					</p>

					<table class="widefat striped" style="max-width:750px;margin:20px 0;">
						<thead>
							<tr>
								<th>Kategóriák</th>
								<th>Darabszám</th>
							</tr>
						</thead>
						<tbody>
							<tr><td>Összes kategória</td><td id="wcec-total">-</td></tr>
							<tr>
								<td><strong>Törölhető (teljesen üres)</strong></td>
								<td id="wcec-deletable" style="color:#b32d2e;font-weight:bold;">-</td>
							</tr>
							<tr><td>Védett: közzétett termék van benne</td><td id="wcec-with_products">-</td></tr>
							<tr><td>Védett: csak vázlat / privát termék van benne</td><td id="wcec-draft_only">-</td></tr>
							<tr><td>Védett: csak lomtárban lévő termék van benne (a termék-lomtár ürítése után törölhető)</td><td id="wcec-trash_only">-</td></tr>
							<tr><td>Védett: hivatkozás mutat rá (menü, oldal, blokk, widget, Elementor)</td><td id="wcec-referenced">-</td></tr>
							<tr><td>Védett: kézzel védett</td><td id="wcec-protected">-</td></tr>
							<tr><td>Védett: védett alkategóriája van</td><td id="wcec-parents">-</td></tr>
							<tr><td>Védett: elavult WooCommerce-számláló (újraszámolás után nézd meg újra)</td><td id="wcec-stale">-</td></tr>
							<tr><td>Alapértelmezett kategória (sosem törlődik)</td><td id="wcec-default">-</td></tr>
						</tbody>
					</table>

					<p id="wcec-snapshot-info" style="color:#50575e;">Még nincs jóváhagyott Dry run.</p>

					<p>
						<button id="wcec-dry-run" class="button button-secondary">Dry run</button>
						<button id="wcec-recount" class="button button-secondary" disabled>Számlálók újraszámolása</button>
						<button id="wcec-delete" class="button button-primary" style="background:#b32d2e;border-color:#b32d2e;" disabled>
							Üres kategóriák törlése
						</button>
					</p>

					<h2 id="wcec-progress">Első lépés: Dry run</h2>

					<div id="wcec-list-wrap" style="display:none;max-width:1000px;">
						<h2 id="wcec-list-title">Jóváhagyott, törölhető kategóriák</h2>
						<table class="widefat striped">
							<thead>
								<tr><th>Kategória</th><th>Slug</th><th>ID</th></tr>
							</thead>
							<tbody id="wcec-list"></tbody>
						</table>
					</div>

					<script>
					(() => {
						const nonce = '<?php echo esc_js( wp_create_nonce( 'wcec_cleanup' ) ); ?>';
						const LIST_LIMIT = 1000;
						const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
						const fmt = n => Number(n).toLocaleString('hu-HU');

						const dry = document.getElementById('wcec-dry-run');
						const recount = document.getElementById('wcec-recount');
						const del = document.getElementById('wcec-delete');
						const progress = document.getElementById('wcec-progress');
						const snapInfo = document.getElementById('wcec-snapshot-info');
						const listWrap = document.getElementById('wcec-list-wrap');
						const listTitle = document.getElementById('wcec-list-title');
						const listBody = document.getElementById('wcec-list');

						let stats = null;
						let snapshot = null;

						function retryError(message, waitSeconds) {
							const error = new Error(message);
							error.retryable = true;
							error.wait = waitSeconds || 0;
							return error;
						}

						// Retries only server/CDN/network failures; auth problems and unexpected pages stop.
						async function request(mode) {
							let response;
							let text;

							try {
								response = await fetch(ajaxurl, {
									method: 'POST',
									credentials: 'same-origin',
									body: new URLSearchParams({ action: 'wcec_empty_categories', nonce: nonce, mode: mode })
								});
								text = await response.text();
							} catch (networkError) {
								throw retryError('Hálózati hiba: ' + networkError.message);
							}

							let result = null;
							try {
								result = JSON.parse(text);
							} catch (parseError) {
								result = null;
							}

							if (result === null || typeof result !== 'object') {
								const body = text.trim();
								if (response.status === 401 || response.status === 403 || body === '-1' || body === '0') {
									throw new Error('Lejárt munkamenet vagy nincs jogosultság (HTTP ' + response.status + '). Töltsd újra az oldalt.');
								}
								if (response.status >= 500 || response.status === 429 || response.status === 408) {
									const retryAfter = parseInt(response.headers.get('Retry-After') || '0', 10);
									throw retryError('A szerver nem JSON választ adott (HTTP ' + response.status + ').', retryAfter);
								}
								throw new Error('Váratlan válasz (HTTP ' + response.status + ').');
							}

							if (!result.success) {
								throw new Error(result.data || 'Ismeretlen hiba');
							}

							const data = result.data;
							if (!data || typeof data !== 'object') {
								throw new Error('Érvénytelen válaszformátum.');
							}
							if (data.busy) {
								const error = new Error('Egy előző karbantartási köteg még fut a szerveren.');
								error.busy = true;
								throw error;
							}
							if (mode === 'delete' && (typeof data.processed !== 'number' || typeof data.total !== 'number')) {
								throw new Error(data.error || 'Érvénytelen válaszformátum.');
							}
							return data;
						}

						function esc(value) {
							const div = document.createElement('div');
							div.textContent = String(value);
							return div.innerHTML;
						}

						function render(data, showList) {
							stats = data.stats;
							snapshot = data.snapshot || null;

							Object.keys(stats).forEach(key => {
								const el = document.getElementById('wcec-' + key);
								if (el) el.textContent = fmt(stats[key]);
							});

							snapInfo.textContent = snapshot
								? 'Jóváhagyva: ' + new Date(snapshot.created * 1000).toLocaleString('hu-HU') +
									' · feldolgozva: ' + fmt(snapshot.pos) + ' / ' + fmt(snapshot.total)
								: 'Még nincs jóváhagyott Dry run.';

							if (showList) {
								const items = data.deletable || [];
								listBody.innerHTML = items.slice(0, LIST_LIMIT).map(item =>
									'<tr><td>' + esc(item.path) + '</td><td><code>' + esc(item.slug) +
									'</code></td><td>' + Number(item.id) + '</td></tr>'
								).join('');
								listTitle.textContent = 'Jóváhagyott, törölhető kategóriák (' + fmt(items.length) + ' db' +
									(items.length > LIST_LIMIT ? ', az első ' + LIST_LIMIT + ' látszik' : '') + ')';
								listWrap.style.display = items.length ? '' : 'none';
							}
						}

						function lock() {
							dry.disabled = recount.disabled = del.disabled = true;
						}

						function unlock() {
							dry.disabled = false;
							recount.disabled = !stats;
							del.disabled = !snapshot || snapshot.pos >= snapshot.total;
						}

						dry.onclick = async () => {
							lock();
							progress.textContent = 'Kategóriák és hivatkozások ellenőrzése, jóváhagyási pillanatkép készítése...';
							try {
								render(await request('dry'), true);
								progress.textContent = 'Dry run kész. Nem történt módosítás; a lenti kategóriák jóváhagyva.';
							} catch (error) {
								progress.textContent = 'Hiba: ' + error.message;
							} finally {
								unlock();
							}
						};

						recount.onclick = async () => {
							lock();
							progress.textContent = 'WooCommerce-számlálók újraszámolása...';
							try {
								render(await request('recount'), false);
								progress.textContent = 'Számlálók frissítve. Ha változott a törölhetők száma, futtass új Dry runt.';
							} catch (error) {
								progress.textContent = 'Hiba: ' + error.message;
							} finally {
								unlock();
							}
						};

						del.onclick = async () => {
							if (!snapshot) return;
							const left = snapshot.total - snapshot.pos;
							if (!confirm(fmt(left) + ' jóváhagyott üres kategóriát törölsz véglegesen. Van friss adatbázis-mentésed? Folytatod?')) return;

							lock();
							let last = null;
							let failure = null;
							let retries = 0;
							let busyWaits = 0;
							const show = suffix => {
								progress.textContent = 'Törlés: ' + (last ? fmt(last.processed) + ' / ' + fmt(last.total) : '0') +
									' feldolgozva' + (suffix || '');
							};

							try {
								while (true) {
									try {
										last = await request('delete');
									} catch (error) {
										if (error.busy) {
											if (++busyWaits > 72) {
												throw new Error('Egy előző köteg több mint 6 perce fut. Próbáld újra később.');
											}
											show(' – egy előző köteg még fut a szerveren, várakozás...');
											await sleep(5000);
											continue;
										}
										if (!error.retryable || retries >= 3) {
											throw error;
										}
										retries++;
										const base = error.wait > 0 ? error.wait * 1000 : 10000 * Math.pow(2, retries - 1);
										const wait = Math.round(base * (1 + Math.random() * 0.3));
										show(' – ' + error.message + ' Újrapróbálás ' + retries + '/3 (' + Math.round(wait / 1000) + ' mp múlva)...');
										await sleep(wait);
										continue;
									}

									retries = 0;
									busyWaits = 0;
									show();
									if (last.error) {
										throw new Error(last.error);
									}
									if (last.done) {
										break;
									}
									await sleep(300);
								}
							} catch (error) {
								failure = error.message;
							}

							try {
								show(' – számlálók újraszámolása...');
								render(await request('recount'), false);
							} catch (error) {
								failure = failure || error.message;
							}

							show(failure ? ' – HIBA: ' + failure + ' (a folytatáshoz kattints újra; a haladás a szerveren megmaradt)' : ' – KÉSZ!');
							unlock();
						};

						request('stats').then(data => { render(data, false); unlock(); }).catch(() => {});
					})();
					</script>
				</div>
				<?php
			}
		);
	}
);

add_action(
	'wp_ajax_wcec_empty_categories',
	static function (): void {
		check_ajax_referer( 'wcec_cleanup', 'nonce' );

		if ( ! current_user_can( 'manage_product_terms' ) || ! current_user_can( 'delete_product_terms' ) ) {
			wp_send_json_error( 'Nincs megfelelő jogosultság.', 403 );
		}

		$mode = sanitize_key( $_POST['mode'] ?? '' );

		try {
			switch ( $mode ) {
				case 'delete':
					$result = wcec_delete_batch();
					break;
				case 'dry':
					$result = wcec_create_snapshot();
					break;
				case 'recount':
					if ( ! wcec_recount() ) {
						$result = [ 'busy' => true ];
						break;
					}
					// Fall through to fresh stats.
				case 'stats':
					$result             = wcec_scan();
					$result['snapshot'] = wcec_snapshot_state();
					unset( $result['deletable'] );
					break;
				default:
					wp_send_json_error( 'Érvénytelen művelet.' );
			}
		} catch ( Throwable $e ) {
			wp_send_json_error( 'Leállítva: ' . $e->getMessage() );
		}

		wp_send_json_success( $result );
	}
);
