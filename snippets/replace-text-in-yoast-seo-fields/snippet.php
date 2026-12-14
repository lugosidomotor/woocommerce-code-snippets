<?php
/**
 * Snippet Name: Find & Replace Text in Yoast SEO Fields (Dry-Run → Replace)
 * Repository:   https://github.com/lugosidomotor/woocommerce-code-snippets
 * Path:         snippets/replace-text-in-yoast-seo-fields/snippet.php
 * License:      GPL-2.0-or-later
 *
 * Finds a text in the hand-written Yoast SEO fields and replaces it after approval:
 *   - posts, pages, products and other content: SEO title, meta description, Facebook / X title and
 *     description, breadcrumb title (post meta _yoast_wpseo_*), drafts included, the Trash excluded;
 *   - categories, tags and other terms: the same fields (Yoast keeps them in the wpseo_taxonomy_meta option);
 *   - Yoast's title / description templates, site name and organization name (wpseo_titles option).
 * Typical use: unify how a brand name is written in titles written by hand ("AcmeShop" → "Acme Shop").
 *
 * Admin: Eszközök → Yoast szövegcsere.  Dry run (read-only: one database query for the post fields, the two
 * Yoast options for the rest) lists every field that would change with its current and new text, plus a CSV
 * export → Csere.
 * Matching is case-sensitive and whole-word by default, so "AcmeShop" never matches inside "AcmeShopHungary"
 * or "acmeshop.com".
 *
 * Safety: approval snapshot per user (24 h) with the exact old values; every field is re-read right before it
 * is written and skipped if it changed since the Dry run (compare-and-swap); Yoast's indexables are rebuilt for
 * every changed post / term, so the front end shows the new text at once; at most 50 fields and ~20 seconds
 * per request; shared owner-token maintenance lock (wc_maintenance_lock); server-side progress. No page-cache
 * purge per changed page (WP Rocket / Cloudflare / LiteSpeed purges are detached during a batch; on a real store
 * they cost about a second per page and pushed a batch past the CDN timeout): purge the whole cache once at
 * the end. Filter wcyr_skip_cache_purge (false keeps the per-page purges).
 * Usage: paste into WPCode / Code Snippets (PHP Snippet, Run Everywhere), run it, then deactivate it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Shared maintenance lock (same implementation as the other maintenance snippets in this repository).
 * Stored as "expires|owner-token" under one option name; INSERT IGNORE on the unique option_name makes
 * acquisition atomic, and only the owner can release it.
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

/** Yoast post meta keys searched, with their labels. */
function wcyr_post_fields(): array {
	return [
		'_yoast_wpseo_title'                 => 'SEO-cím',
		'_yoast_wpseo_metadesc'              => 'Meta leírás',
		'_yoast_wpseo_opengraph-title'       => 'Facebook-cím',
		'_yoast_wpseo_opengraph-description' => 'Facebook-leírás',
		'_yoast_wpseo_twitter-title'         => 'X-cím',
		'_yoast_wpseo_twitter-description'   => 'X-leírás',
		'_yoast_wpseo_bctitle'               => 'Morzsamenü-cím',
	];
}

/** Yoast term fields (wpseo_taxonomy_meta option) searched, with their labels. */
function wcyr_term_fields(): array {
	return [
		'wpseo_title'                 => 'SEO-cím',
		'wpseo_desc'                  => 'Meta leírás',
		'wpseo_opengraph-title'       => 'Facebook-cím',
		'wpseo_opengraph-description' => 'Facebook-leírás',
		'wpseo_twitter-title'         => 'X-cím',
		'wpseo_twitter-description'   => 'X-leírás',
		'wpseo_bctitle'               => 'Morzsamenü-cím',
	];
}

/** Text settings of the wpseo_titles option that are searched: templates, site and organization names. */
function wcyr_is_setting_key( string $key ): bool {
	return in_array( $key, [ 'website_name', 'alternate_website_name', 'company_name', 'company_alternate_name' ], true )
		|| (bool) preg_match( '/^(title|metadesc|social-title|social-description|bctitle)-/', $key );
}

/**
 * The matching rule. Whole word: the match may not continue a letter, digit or underscore on either side.
 */
function wcyr_rule( string $search, string $replace, bool $whole, bool $case ): array {
	$pattern = preg_quote( $search, '/' );
	if ( $whole ) {
		$pattern = '(?<![\p{L}\p{N}_])' . $pattern . '(?![\p{L}\p{N}_])';
	}
	return [
		'search'      => $search,
		'replace'     => $replace,
		'whole'       => $whole,
		'case'        => $case,
		'pattern'     => '/' . $pattern . '/u' . ( $case ? '' : 'i' ),
		'replacement' => str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $replace ),
	];
}

/** The text with the rule applied, or null when nothing matches. */
function wcyr_apply_rule( string $text, array $rule ): ?string {
	$count = 0;
	$out   = preg_replace( $rule['pattern'], $rule['replacement'], $text, -1, $count );
	return ( null === $out || 0 === $count || $out === $text ) ? null : $out;
}

/**
 * Every field the rule would change: [kind, id, sub (post type / taxonomy / option), key, old, new, name, status].
 * Throws on a database error (fail closed: no partial list is ever approved).
 */
function wcyr_find( array $rule ): array {
	global $wpdb;

	$items = [];
	$keys  = array_keys( wcyr_post_fields() );
	$in    = implode( ',', array_fill( 0, count( $keys ), '%s' ) );

	// One query over the Yoast post meta: LIKE narrows the rows, the PHP pattern decides.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT pm.post_id, pm.meta_key, pm.meta_value, p.post_type, p.post_status, p.post_title
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key IN ($in) AND LOWER(pm.meta_value) LIKE LOWER(%s)
			   AND p.post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache')
			   AND p.post_status NOT IN ('trash', 'auto-draft', 'inherit')
			 ORDER BY p.post_type, pm.post_id, pm.meta_key", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- $in is a list of %s placeholders
			array_merge( $keys, [ '%' . $wpdb->esc_like( $rule['search'] ) . '%' ] )
		)
	);
	if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
		throw new RuntimeException( 'Adatbázis-hiba a bejegyzések keresésekor: ' . $wpdb->last_error );
	}
	foreach ( $rows as $row ) {
		$new = wcyr_apply_rule( (string) $row->meta_value, $rule );
		if ( null !== $new ) {
			$items[] = [ 'post', (int) $row->post_id, (string) $row->post_type, (string) $row->meta_key, (string) $row->meta_value, $new, (string) $row->post_title, (string) $row->post_status ];
		}
	}

	// Terms: Yoast keeps their SEO fields in the wpseo_taxonomy_meta option.
	foreach ( (array) get_option( 'wpseo_taxonomy_meta', [] ) as $taxonomy => $terms ) {
		if ( ! is_array( $terms ) || ! taxonomy_exists( (string) $taxonomy ) ) {
			continue;
		}
		foreach ( $terms as $term_id => $meta ) {
			if ( ! is_array( $meta ) ) {
				continue;
			}
			foreach ( array_keys( wcyr_term_fields() ) as $key ) {
				if ( ! isset( $meta[ $key ] ) || ! is_string( $meta[ $key ] ) ) {
					continue;
				}
				$new = wcyr_apply_rule( $meta[ $key ], $rule );
				if ( null === $new ) {
					continue;
				}
				$term = get_term( (int) $term_id, (string) $taxonomy );
				if ( $term instanceof WP_Term ) { // leftovers of deleted terms are skipped
					$items[] = [ 'term', (int) $term_id, (string) $taxonomy, $key, $meta[ $key ], $new, $term->name, '' ];
				}
			}
		}
	}

	// Templates, site and organization names.
	foreach ( (array) get_option( 'wpseo_titles', [] ) as $key => $value ) {
		if ( is_string( $value ) && wcyr_is_setting_key( (string) $key ) ) {
			$new = wcyr_apply_rule( $value, $rule );
			if ( null !== $new ) {
				$items[] = [ 'setting', 0, 'wpseo_titles', (string) $key, $value, $new, (string) $key, '' ];
			}
		}
	}

	return $items;
}

/** One item for the admin table / CSV: labels and links. */
function wcyr_describe( array $item ): array {
	[ $kind, $id, $sub, $key, $old, $new, $name, $status ] = $item;

	if ( 'post' === $kind ) {
		$type  = get_post_type_object( $sub );
		$label = $type ? $type->labels->singular_name : $sub;
		$field = wcyr_post_fields()[ $key ] ?? $key;
		$edit  = (string) get_edit_post_link( $id, 'raw' );
		$view  = 'publish' === $status ? (string) get_permalink( $id ) : '';
		if ( 'publish' !== $status ) {
			$label .= ' (' . $status . ')';
		}
	} elseif ( 'term' === $kind ) {
		$tax   = get_taxonomy( $sub );
		$label = $tax ? $tax->labels->singular_name : $sub;
		$field = wcyr_term_fields()[ $key ] ?? $key;
		$edit  = (string) get_edit_term_link( $id, $sub );
		$link  = get_term_link( $id, $sub );
		$view  = is_wp_error( $link ) ? '' : (string) $link;
	} else {
		$label = 'Yoast-beállítás';
		$field = $key;
		$edit  = admin_url( 'admin.php?page=wpseo_page_settings' );
		$view  = '';
	}

	return [
		'kind'  => $kind,
		'id'    => $id,
		'type'  => $label,
		'name'  => wp_strip_all_tags( $name ),
		'field' => $field,
		'old'   => $old,
		'new'   => $new,
		'edit'  => $edit,
		'view'  => $view,
	];
}

function wcyr_snapshot_key(): string {
	return 'wcyr_snapshot_' . get_current_user_id();
}

function wcyr_get_snapshot(): ?array {
	$snapshot = get_option( wcyr_snapshot_key(), null );
	if ( ! is_array( $snapshot ) || (int) ( $snapshot['expires'] ?? 0 ) < time() ) {
		return null;
	}
	return $snapshot;
}

function wcyr_snapshot_summary(): ?array {
	$s = wcyr_get_snapshot();
	return $s ? [
		'created' => (int) $s['created'],
		'search'  => $s['rule']['search'],
		'replace' => $s['rule']['replace'],
		'whole'   => (bool) $s['rule']['whole'],
		'case'    => (bool) $s['rule']['case'],
		'total'   => count( $s['items'] ),
		'pos'     => (int) $s['pos'],
		'changed' => (int) $s['changed'],
		'skipped' => (int) $s['skipped'],
	] : null;
}

/**
 * Dry run: finds the fields, stores the approval snapshot for the current user (24 hours) and returns them all.
 */
function wcyr_create_snapshot( array $rule ): array {
	$items = wcyr_find( $rule );
	$limit = (int) apply_filters( 'wcyr_max_items', 5000 );
	if ( count( $items ) > $limit ) {
		throw new RuntimeException( count( $items ) . ' találat – ez több, mint ' . $limit . '. Szűkítsd a keresett szöveget.' );
	}

	update_option(
		wcyr_snapshot_key(),
		[
			'created' => time(),
			'expires' => time() + DAY_IN_SECONDS,
			'rule'    => $rule,
			'items'   => $items,
			'pos'     => 0,
			'changed' => 0,
			'skipped' => 0,
		],
		false
	);

	$counts = [ 'post' => 0, 'term' => 0, 'setting' => 0 ];
	foreach ( $items as $item ) {
		$counts[ $item[0] ]++;
	}

	return [
		'snapshot' => wcyr_snapshot_summary(),
		'counts'   => $counts,
		'items'    => array_map( 'wcyr_describe', $items ),
	];
}

/**
 * Is this callback a page-cache purge of WP Rocket, the Cloudflare plugin or LiteSpeed Cache?
 */
function wcyr_is_purge_callback( $callback ): bool {
	if ( is_string( $callback ) ) {
		return in_array( $callback, [ 'rocket_clean_post', 'rocket_clean_term' ], true );
	}
	if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && is_string( $callback[1] ) ) {
		$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
		foreach ( [ 'WP_Rocket\\', 'CF\\', 'LiteSpeed\\' ] as $prefix ) {
			if ( 0 === strpos( $class, $prefix ) && preg_match( '/purge|clean/i', $callback[1] ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Detaches the page-cache purge callbacks from the hooks a field update can fire, for the rest of this request
 * (filter wcyr_skip_cache_purge: false keeps them). Returns them for wcyr_reattach_purges().
 */
function wcyr_detach_purges(): array {
	global $wp_filter;

	if ( ! apply_filters( 'wcyr_skip_cache_purge', true ) ) {
		return [];
	}

	$hooks = [
		'clean_post_cache', 'save_post', 'edit_post', 'transition_post_status', 'added_post_meta', 'updated_post_meta',
		'clean_term_cache', 'edit_term', 'edited_term', 'update_option_wpseo_taxonomy_meta', 'update_option_wpseo_titles',
	];

	$removed = [];
	foreach ( $hooks as $hook ) {
		if ( empty( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof WP_Hook ) {
			continue;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( wcyr_is_purge_callback( $callback['function'] ) ) {
					$removed[] = [ $hook, $callback['function'], (int) $priority, (int) $callback['accepted_args'] ];
				}
			}
		}
	}
	foreach ( $removed as [ $hook, $function, $priority ] ) {
		remove_filter( $hook, $function, $priority );
	}
	return $removed;
}

function wcyr_reattach_purges( array $removed ): void {
	foreach ( $removed as [ $hook, $function, $priority, $accepted_args ] ) {
		add_filter( $hook, $function, $priority, $accepted_args );
	}
}

/** Rebuilds Yoast's indexable of a post or term, so its cached SEO data matches the changed field. */
function wcyr_rebuild_indexable( int $id, string $type ): void {
	if ( ! function_exists( 'YoastSEO' ) ) {
		return;
	}
	try {
		$repository = YoastSEO()->classes->get( \Yoast\WP\SEO\Repositories\Indexable_Repository::class );
		$builder    = YoastSEO()->classes->get( \Yoast\WP\SEO\Builders\Indexable_Builder::class );
		$builder->build_for_id_and_type( $id, $type, $repository->find_by_id_and_type( $id, $type, false ) );
	} catch ( Throwable $e ) {
		// The field itself is changed; Yoast rebuilds the indexable at the next save of the object.
		unset( $e );
	}
}

/**
 * Writes one approved item. Returns "changed", "skipped" (the field changed since the Dry run) or an error text.
 */
function wcyr_write_item( array $item ): string {
	global $wpdb;

	[ $kind, $id, $sub, $key, $old, $new ] = $item;

	if ( 'post' === $kind ) {
		if ( ! isset( wcyr_post_fields()[ $key ] ) ) {
			return 'skipped';
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return 'Nincs jogosultság a tartalom szerkesztéséhez: #' . $id;
		}
		wp_cache_delete( $id, 'post_meta' );
		if ( get_post_meta( $id, $key, true ) !== $old || 'trash' === get_post_status( $id ) ) {
			return 'skipped';
		}
		// Compare-and-swap: only a row that still holds the approved old value is updated. Success is decided by
		// reading the value back, not by $wpdb->last_error: other plugins' hooks run queries during the update.
		$updated = update_post_meta( $id, $key, wp_slash( $new ), $old );
		wp_cache_delete( $id, 'post_meta' );
		$after = get_post_meta( $id, $key, true );
		if ( $updated && $after !== $old ) {
			return 'changed';
		}
		if ( $after === $old ) {
			$db = (string) $wpdb->last_error;
			return 'Nem sikerült menteni: #' . $id . ', ' . $key . ( '' !== $db ? ' (' . $db . ')' : '' );
		}
		return 'skipped'; // changed by someone else in the meantime
	}

	if ( 'term' === $kind ) {
		if ( ! isset( wcyr_term_fields()[ $key ] ) ) {
			return 'skipped';
		}
		if ( ! current_user_can( 'edit_term', $id ) ) {
			return 'Nincs jogosultság a kategória szerkesztéséhez: #' . $id;
		}
		wp_cache_delete( 'wpseo_taxonomy_meta', 'options' );
		$all = get_option( 'wpseo_taxonomy_meta', [] );
		if ( ! is_array( $all ) || ( $all[ $sub ][ $id ][ $key ] ?? null ) !== $old ) {
			return 'skipped';
		}
		$all[ $sub ][ $id ][ $key ] = $new;
		update_option( 'wpseo_taxonomy_meta', $all );
		wp_cache_delete( 'wpseo_taxonomy_meta', 'options' );
		$after = get_option( 'wpseo_taxonomy_meta', [] );
		return ( $after[ $sub ][ $id ][ $key ] ?? null ) === $old ? 'Nem sikerült menteni: ' . $sub . ' #' . $id . ', ' . $key : 'changed';
	}

	if ( 'setting' === $kind ) {
		if ( ! wcyr_is_setting_key( $key ) ) {
			return 'skipped';
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return 'Nincs jogosultság a Yoast-beállítások módosításához.';
		}
		wp_cache_delete( 'wpseo_titles', 'options' );
		$titles = get_option( 'wpseo_titles', [] );
		if ( ! is_array( $titles ) || ( $titles[ $key ] ?? null ) !== $old ) {
			return 'skipped';
		}
		if ( class_exists( 'WPSEO_Options' ) && method_exists( 'WPSEO_Options', 'set' ) ) {
			WPSEO_Options::set( $key, $new );
		} else {
			$titles[ $key ] = $new;
			update_option( 'wpseo_titles', $titles );
		}
		wp_cache_delete( 'wpseo_titles', 'options' );
		$after = get_option( 'wpseo_titles', [] );
		return ( $after[ $key ] ?? null ) === $old ? 'Nem sikerült menteni: ' . $key : 'changed';
	}

	return 'skipped';
}

/**
 * Writes the next part of the approved snapshot.
 */
function wcyr_process_batch(): array {
	$snapshot = wcyr_get_snapshot();
	if ( ! $snapshot ) {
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

	$deadline = microtime( true ) + (float) apply_filters( 'wcyr_batch_seconds', 20 );
	$max      = (int) apply_filters( 'wcyr_batch_size', 50 );
	$changed  = 0;
	$skipped  = 0;
	$error    = null;
	$detached = [];

	try {
		$snapshot = wcyr_get_snapshot(); // re-read inside the lock
		$list     = $snapshot['items'];
		$pos      = (int) $snapshot['pos'];

		// No page-cache purge per changed page (about a second each on a real store, which pushed a batch past
		// the CDN timeout): the whole page cache is purged once at the end, as the admin page says.
		$detached = wcyr_detach_purges();

		for ( $n = 0; $pos < count( $list ) && $n < $max && microtime( true ) < $deadline; $n++ ) {
			$item   = $list[ $pos ];
			$result = wcyr_write_item( $item );

			if ( 'changed' === $result ) {
				$changed++;
				if ( 'setting' !== $item[0] ) {
					wcyr_rebuild_indexable( (int) $item[1], $item[0] );
				}
			} elseif ( 'skipped' === $result ) {
				$skipped++;
			} else {
				$error = $result;
				break;
			}
			$pos++;
		}
	} catch ( Throwable $e ) {
		$error = 'Hiba: ' . $e->getMessage();
	} finally {
		try {
			wcyr_reattach_purges( $detached );
			if ( isset( $snapshot, $pos ) ) {
				$snapshot['pos']      = $pos;
				$snapshot['changed'] += $changed;
				$snapshot['skipped'] += $skipped;
				update_option( wcyr_snapshot_key(), $snapshot, false );
			}
		} finally {
			wc_maint_lock_release( $token );
		}
	}

	$total = isset( $list ) ? count( $list ) : 0;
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

add_action(
	'admin_menu',
	static function (): void {
		add_management_page(
			'Yoast szövegcsere',
			'Yoast szövegcsere',
			'manage_options',
			'wc-yoast-text-replace',
			static function (): void {
				?>
				<div class="wrap">
					<h1>Szövegcsere a Yoast SEO mezőiben</h1>

					<p>
						A kézzel írt Yoast-mezőkben keres és cserél: <strong>SEO-cím, meta leírás, Facebook- és X-cím és
						-leírás, morzsamenü-cím</strong> – termékeken, oldalakon, bejegyzéseken (vázlatokon is, a lomtáron
						nem), kategóriákon és címkéken, valamint a Yoast cím- és leírássablonjaiban, az oldal és a cég nevében.
					</p>
					<?php if ( ! defined( 'WPSEO_VERSION' ) ) : ?>
						<div class="notice notice-warning inline"><p>A Yoast SEO nem aktív: a mezők módosulnak, de a Yoast belső indexe csak a bővítmény aktiválása után frissül.</p></div>
					<?php endif; ?>

					<table class="form-table" role="presentation" style="max-width:800px;">
						<tr>
							<th scope="row"><label for="wcyr-search">Keresett szöveg</label></th>
							<td><input id="wcyr-search" type="text" class="regular-text" maxlength="200" autocomplete="off"></td>
						</tr>
						<tr>
							<th scope="row"><label for="wcyr-replace">Csere erre</label></th>
							<td><input id="wcyr-replace" type="text" class="regular-text" maxlength="200" autocomplete="off"></td>
						</tr>
						<tr>
							<th scope="row">Egyezés</th>
							<td>
								<label><input id="wcyr-whole" type="checkbox" checked> Csak egész szóként (a keresett szöveg nem lehet egy hosszabb szó része, például egy közösségi oldal nevében vagy egy domainben)</label><br>
								<label><input id="wcyr-case" type="checkbox" checked> Kis- és nagybetű számít</label>
							</td>
						</tr>
					</table>

					<p>
						<button id="wcyr-dry" class="button button-secondary">Dry run</button>
						<button id="wcyr-run" class="button button-primary" disabled>Csere</button>
						<button id="wcyr-csv" class="button" disabled>Lista letöltése (CSV)</button>
					</p>
					<p id="wcyr-snapshot-info" style="color:#50575e;">Még nincs jóváhagyott Dry run.</p>
					<p style="color:#50575e;">A csere oldalanként nem üríti a gyorsítótárat (az lassú volna): a végén ürítsd egyszer a teljes oldal-gyorsítótárat (WP Rocket, Cloudflare), hogy a látogatók is az új címeket lássák.</p>
					<h2 id="wcyr-progress">Első lépés: Dry run</h2>
					<div id="wcyr-list"></div>

					<script>
					(() => {
						const nonce = '<?php echo esc_js( wp_create_nonce( 'wcyr_replace' ) ); ?>';
						const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
						const fmt = n => Number(n).toLocaleString('hu-HU');
						const when = t => t ? new Date(t * 1000).toLocaleString('hu-HU') : '-';
						const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

						const $ = id => document.getElementById(id);
						const dry = $('wcyr-dry');
						const run = $('wcyr-run');
						const csv = $('wcyr-csv');
						const progress = $('wcyr-progress');
						const snapInfo = $('wcyr-snapshot-info');
						const listBox = $('wcyr-list');
						let snapshot = null;
						let items = [];

						function retryError(message, waitSeconds) {
							const error = new Error(message);
							error.retryable = true;
							error.wait = waitSeconds || 0;
							return error;
						}

						async function request(mode, extra) {
							let response;
							let text;
							try {
								response = await fetch(ajaxurl, {
									method: 'POST',
									credentials: 'same-origin',
									body: new URLSearchParams(Object.assign({ action: 'wcyr_replace', nonce: nonce, mode: mode }, extra || {}))
								});
								text = await response.text();
							} catch (networkError) {
								throw retryError('Hálózati hiba: ' + networkError.message);
							}
							let result = null;
							try { result = JSON.parse(text); } catch (e) { result = null; }
							if (result === null || typeof result !== 'object') {
								const body = text.trim();
								if (response.status === 401 || response.status === 403 || body === '-1' || body === '0') {
									throw new Error('Lejárt munkamenet vagy nincs jogosultság (HTTP ' + response.status + '). Töltsd újra az oldalt.');
								}
								if (response.status >= 500 || response.status === 429 || response.status === 408) {
									throw retryError('A szerver nem JSON választ adott (HTTP ' + response.status + ').', parseInt(response.headers.get('Retry-After') || '0', 10));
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
							return data;
						}

						function renderSnapshot(s) {
							snapshot = s;
							snapInfo.textContent = s
								? 'Jóváhagyva: ' + when(s.created) + ' · „' + s.search + '” → „' + s.replace + '”' +
									(s.whole ? ' · egész szó' : '') + (s.case ? ' · kis-/nagybetű számít' : '') +
									' · feldolgozva: ' + fmt(s.pos) + ' / ' + fmt(s.total) + ' · cserélve: ' + fmt(s.changed) + ' · kihagyva: ' + fmt(s.skipped)
								: 'Még nincs jóváhagyott Dry run.';
						}

						function renderItems(list, counts) {
							items = list;
							csv.disabled = !list.length;
							if (!list.length) {
								listBox.innerHTML = '<p>Nincs találat ezzel a beállítással.</p>';
								return;
							}
							const link = (url, text) => url ? '<a href="' + esc(url) + '" target="_blank" rel="noopener">' + esc(text) + '</a>' : esc(text);
							listBox.innerHTML = '<h3>' + fmt(list.length) + ' mező változik (tartalom: ' + fmt(counts.post) + ', kategória/címke: ' + fmt(counts.term) + ', Yoast-beállítás: ' + fmt(counts.setting) + ')</h3>' +
								'<table class="widefat striped"><thead><tr><th>Típus</th><th>Név</th><th>Mező</th><th>Jelenlegi</th><th>Új</th></tr></thead><tbody>' +
								list.map(i => '<tr><td>' + esc(i.type) + '</td><td>' + link(i.edit, i.name || ('#' + i.id)) + (i.view ? ' · ' + link(i.view, 'megnéz') : '') +
									'</td><td>' + esc(i.field) + '</td><td>' + esc(i.old) + '</td><td><strong>' + esc(i.new) + '</strong></td></tr>').join('') +
								'</tbody></table>';
						}

						function download() {
							const cell = v => '"' + String(v === null || v === undefined ? '' : v).replace(/"/g, '""') + '"';
							const rows = [['Típus', 'ID', 'Név', 'Mező', 'Jelenlegi', 'Új', 'Szerkesztés', 'Oldal']]
								.concat(items.map(i => [i.type, i.id, i.name, i.field, i.old, i.new, i.edit, i.view]));
							const blob = new Blob(['﻿' + rows.map(r => r.map(cell).join(';')).join('\r\n')], { type: 'text/csv;charset=utf-8' });
							const a = document.createElement('a');
							a.href = URL.createObjectURL(blob);
							a.download = 'yoast-szovegcsere.csv';
							document.body.appendChild(a);
							a.click();
							a.remove();
						}

						function lock() { dry.disabled = run.disabled = true; }
						function unlock() {
							dry.disabled = false;
							run.disabled = !snapshot || snapshot.pos >= snapshot.total;
						}

						dry.onclick = async () => {
							lock();
							progress.textContent = 'Keresés és jóváhagyási pillanatkép készítése...';
							try {
								const data = await request('dry', {
									search: $('wcyr-search').value,
									replace: $('wcyr-replace').value,
									whole: $('wcyr-whole').checked ? '1' : '0',
									case: $('wcyr-case').checked ? '1' : '0'
								});
								renderSnapshot(data.snapshot);
								renderItems(data.items, data.counts);
								progress.textContent = 'Dry run kész. Nem történt módosítás; a lista jóváhagyva.';
							} catch (error) {
								progress.textContent = 'Hiba: ' + error.message;
							} finally {
								unlock();
							}
						};

						csv.onclick = download;

						run.onclick = async () => {
							const s = snapshot;
							if (!s) return;
							if (!confirm(fmt(s.total - s.pos) + ' mezőben cseréled: „' + s.search + '” → „' + s.replace + '”. Folytatod?')) return;
							lock();
							let last = null;
							let failure = null;
							let retries = 0;
							let busyWaits = 0;
							const show = suffix => {
								progress.textContent = 'Csere: ' + (last ? fmt(last.processed) + ' / ' + fmt(last.total) : '0') + ' feldolgozva' + (suffix || '');
							};
							try {
								while (true) {
									try {
										last = await request('run');
									} catch (error) {
										if (error.busy) {
											if (++busyWaits > 72) throw new Error('Egy előző köteg több mint 6 perce fut. Próbáld újra később.');
											show(' – egy előző köteg még fut, várakozás...');
											await sleep(5000);
											continue;
										}
										if (!error.retryable || retries >= 3) throw error;
										retries++;
										const wait = Math.round((error.wait > 0 ? error.wait * 1000 : 10000 * Math.pow(2, retries - 1)) * (1 + Math.random() * 0.3));
										show(' – ' + error.message + ' Újrapróbálás ' + retries + '/3 (' + Math.round(wait / 1000) + ' mp múlva)...');
										await sleep(wait);
										continue;
									}
									retries = 0;
									busyWaits = 0;
									show();
									if (last.error) throw new Error(last.error);
									if (last.done) break;
									await sleep(300);
								}
							} catch (error) {
								failure = error.message;
							}
							try {
								renderSnapshot((await request('stats')).snapshot);
							} catch (error) {
								failure = failure || error.message;
							}
							show(failure ? ' – HIBA: ' + failure + ' (a folytatáshoz kattints újra; a haladás a szerveren megmaradt)' : ' – KÉSZ! Most ürítsd a teljes oldal-gyorsítótárat (WP Rocket és Cloudflare).');
							unlock();
						};

						request('stats').then(data => renderSnapshot(data.snapshot)).then(unlock).catch(error => { progress.textContent = 'Hiba: ' + error.message; });
					})();
					</script>
				</div>
				<?php
			}
		);
	}
);

add_action(
	'wp_ajax_wcyr_replace',
	static function (): void {
		check_ajax_referer( 'wcyr_replace', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Nincs megfelelő jogosultság.', 403 );
		}

		switch ( sanitize_key( $_POST['mode'] ?? '' ) ) {
			case 'stats':
				wp_send_json_success( [ 'snapshot' => wcyr_snapshot_summary() ] );
				break;
			case 'dry':
				$search  = sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) );
				$replace = sanitize_text_field( wp_unslash( $_POST['replace'] ?? '' ) );
				if ( '' === $search ) {
					wp_send_json_error( 'Add meg a keresett szöveget.' );
				}
				if ( mb_strlen( $search ) > 200 || mb_strlen( $replace ) > 200 ) {
					wp_send_json_error( 'Legfeljebb 200 karakter adható meg.' );
				}
				if ( $search === $replace ) {
					wp_send_json_error( 'A keresett és a csereszöveg azonos.' );
				}
				try {
					wp_send_json_success( wcyr_create_snapshot( wcyr_rule( $search, $replace, '0' !== ( $_POST['whole'] ?? '1' ), '0' !== ( $_POST['case'] ?? '1' ) ) ) );
				} catch ( Throwable $e ) {
					wp_send_json_error( $e->getMessage() );
				}
				break;
			case 'run':
				wp_send_json_success( wcyr_process_batch() );
				break;
			default:
				wp_send_json_error( 'Érvénytelen művelet.' );
		}
	}
);
