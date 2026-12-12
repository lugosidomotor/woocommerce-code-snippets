<?php
/**
 * Snippet Name: Clean Empty WooCommerce Product Categories (DB-Verified, Admin UI)
 * Repository:   https://github.com/lugosidomotor/woocommerce-code-snippets
 * Path:         snippets/clean-empty-product-categories/snippet.php
 * License:      GPL-2.0-or-later
 *
 * Adds an "Üres kategóriák" page under the WooCommerce admin menu that finds and deletes ONLY
 * 100% empty `product_cat` terms. Emptiness is read directly from `wp_term_relationships` +
 * `wp_posts` (avoiding WooCommerce's filtered `$term->count` trap, which can report `0` for
 * categories holding out-of-stock, draft, private or catalog-hidden products).
 *
 * A category is deletable only if it has no product in any status except auto-draft (published,
 * draft, private, pending, scheduled AND trashed products all protect it), its WooCommerce
 * `product_count_product_cat` meta is 0, it is not used in a navigation menu, it is not marked
 * protected (term meta `_wc_cleanup_protected` = `yes`, or the `wcec_protected_term_ids` filter),
 * it is not the default product category, and none of its descendants is protected.
 * Deletion runs deepest-first, so no subcategory is ever re-parented.
 *
 * Fail-closed: any database error stops the run; nothing is deleted unless emptiness is proven.
 * A server-side lock prevents two deletion batches from running at the same time.
 *
 * Steps: read-only Dry run → (optional) recount WooCommerce term counts → delete in batches.
 * Every action is an authenticated AJAX POST with a nonce and product-term capabilities.
 * The companion wp-cli.sh calls the same PHP functions, so both apply identical rules.
 *
 * Usage:
 *   1. Back up your database.
 *   2. Paste into WPCode / Code Snippets (PHP Snippet, Run Everywhere) and Activate.
 *   3. Open WooCommerce → Üres kategóriák, click "Dry run" and review the list.
 *   4. Click "Üres kategóriák törlése" and confirm.
 *   5. Deactivate / remove this snippet after cleanup.
 *
 * Note: the admin UI labels are in Hungarian.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WCEC_LOCK' ) ) {
	define( 'WCEC_LOCK', 'wcec_cleanup_lock' );
}

/**
 * Atomic, self-expiring lock (INSERT IGNORE on the unique option_name), shared by the admin page
 * and WP-CLI. Returns false while another batch holds it.
 */
function wcec_lock_acquire( int $ttl = 360 ): bool {
	global $wpdb;

	$now = time();
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %d", WCEC_LOCK, $now ) );
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			WCEC_LOCK,
			(string) ( $now + $ttl )
		)
	);
	wp_cache_delete( WCEC_LOCK, 'options' );

	return 1 === (int) $inserted;
}

function wcec_lock_release(): void {
	global $wpdb;

	$wpdb->delete( $wpdb->options, [ 'option_name' => WCEC_LOCK ] );
	wp_cache_delete( WCEC_LOCK, 'options' );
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
 * Product category IDs used in navigation menus.
 */
function wcec_menu_term_ids(): array {
	global $wpdb;

	$ids = $wpdb->get_col(
		"SELECT pm2.meta_value
		FROM {$wpdb->postmeta} pm
		INNER JOIN {$wpdb->postmeta} pm2 ON pm2.post_id = pm.post_id AND pm2.meta_key = '_menu_item_object_id'
		INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'nav_menu_item' AND p.post_status = 'publish'
		WHERE pm.meta_key = '_menu_item_object' AND pm.meta_value = 'product_cat'"
	);
	wcec_assert_db_ok( 'Menu lookup failed' );

	return array_map( 'intval', (array) $ids );
}

/**
 * Category IDs protected by rule: default category, menu items, `_wc_cleanup_protected` term meta,
 * and the `wcec_protected_term_ids` filter.
 */
function wcec_rule_protected_ids( array $term_ids ): array {
	$ids = [ (int) get_option( 'default_product_cat', 0 ) ];
	$ids = array_merge( $ids, wcec_menu_term_ids() );

	foreach ( $term_ids as $tid ) {
		if ( 'yes' === get_term_meta( (int) $tid, '_wc_cleanup_protected', true ) ) {
			$ids[] = (int) $tid;
		}
	}

	$ids = array_merge( $ids, array_map( 'intval', (array) apply_filters( 'wcec_protected_term_ids', [] ) ) );

	return array_fill_keys( array_filter( $ids ), true );
}

/**
 * Reads every product category with its real product usage straight from the database and
 * classifies it. Returns deletable terms deepest-first. Throws on any database error.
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

	$term_ids = array_map( 'intval', wp_list_pluck( $rows, 'term_id' ) );

	// Load all term meta in one query instead of one per category.
	update_termmeta_cache( $term_ids );

	$rule_protected = wcec_rule_protected_ids( $term_ids );

	$by_id    = [];
	$children = [];
	foreach ( $rows as $r ) {
		$tid           = (int) $r->term_id;
		$r->meta_count = (int) get_term_meta( $tid, 'product_count_product_cat', true );
		$by_id[ $tid ] = $r;
		$children[ (int) $r->parent ][] = $tid;
	}

	$is_protected_itself = static function ( int $tid ) use ( $by_id, $rule_protected ): bool {
		$r = $by_id[ $tid ];
		return isset( $rule_protected[ $tid ] ) ||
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
			if ( ! isset( $by_id[ $cid ] ) ) {
				continue;
			}
			if ( $is_protected_itself( $cid ) || $has_protected_descendant( $cid, $path ) ) {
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
		if ( isset( $rule_protected[ $tid ] ) ) {
			$stats['protected']++;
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
 * Fresh, per-term check used right before a term is deleted. Throws on database errors.
 */
function wcec_term_is_still_empty( int $term_id ): bool {
	global $wpdb;

	$term = get_term( $term_id, 'product_cat' );
	if ( ! $term instanceof WP_Term ) {
		return false;
	}
	if ( isset( wcec_rule_protected_ids( [ $term_id ] )[ $term_id ] ) ) {
		return false;
	}
	if ( (int) get_term_meta( $term_id, 'product_count_product_cat', true ) > 0 ) {
		return false;
	}
	// Any remaining child (deletable children were removed earlier in deepest-first order) blocks deletion.
	if ( ! empty( get_term_children( $term_id, 'product_cat' ) ) ) {
		return false;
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

/**
 * Deletes up to $limit deletable categories (deepest first). Shared by the admin page and WP-CLI.
 *
 * @return array{busy: bool, changed: int, done: bool, error: ?string}
 */
function wcec_delete_batch( int $limit = 25 ): array {
	if ( ! wcec_lock_acquire() ) {
		return [ 'busy' => true, 'changed' => 0, 'done' => false, 'error' => null ];
	}

	$changed = 0;
	$error   = null;
	$batch   = null;

	try {
		$scan  = wcec_scan();
		$batch = array_slice( $scan['deletable'], 0, $limit );

		foreach ( $batch as $item ) {
			$tid = (int) $item['id'];

			// Ismételt ellenőrzés közvetlenül a törlés előtt.
			if ( ! wcec_term_is_still_empty( $tid ) ) {
				continue;
			}

			$result = wp_delete_term( $tid, 'product_cat' );

			if ( true === $result ) {
				$changed++;
			} else {
				$error = 'Nem törölhető kategória: #' . $tid . ' (' . $item['path'] . ')';
				break;
			}
		}

		// Végtelen ciklus megelőzése.
		if ( ! empty( $batch ) && 0 === $changed && ! $error ) {
			$error = 'Nem történt módosítás az aktuális kötegben.';
		}
	} catch ( Throwable $e ) {
		$error = 'Leállítva, semmi nem törlődött ebben a lépésben: ' . $e->getMessage();
	} finally {
		wcec_lock_release();
	}

	return [
		'busy'    => false,
		'changed' => $changed,
		'done'    => is_array( $batch ) && empty( $batch ) && ! $error,
		'error'   => $error,
	];
}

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
						Csak a teljesen üres termékkategóriákat törli. A számolás közvetlenül
						az adatbázisból történik, nem a WooCommerce által mutatott számokból.
					</p>

					<p>
						Védett marad minden kategória, amelyben bármilyen termék van (közzétett,
						vázlat, privát vagy lomtárban lévő), amely menüben szerepel vagy kézzel
						védett, amelynek védett alkategóriája van, és az alapértelmezett kategória.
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
							<tr><td>Védett: menüben szerepel vagy kézzel védett</td><td id="wcec-protected">-</td></tr>
							<tr><td>Védett: védett alkategóriája van</td><td id="wcec-parents">-</td></tr>
							<tr><td>Védett: elavult WooCommerce-számláló (újraszámolás után nézd meg újra)</td><td id="wcec-stale">-</td></tr>
							<tr><td>Alapértelmezett kategória (sosem törlődik)</td><td id="wcec-default">-</td></tr>
						</tbody>
					</table>

					<p>
						<button id="wcec-dry-run" class="button button-secondary">Dry run</button>

						<button id="wcec-recount" class="button button-secondary" disabled>
							Számlálók újraszámolása
						</button>

						<button id="wcec-delete" class="button button-primary"
								style="background:#b32d2e;border-color:#b32d2e;" disabled>
							Üres kategóriák törlése
						</button>
					</p>

					<h2 id="wcec-progress">Első lépés: Dry run</h2>

					<div id="wcec-list-wrap" style="display:none;max-width:1000px;">
						<h2 id="wcec-list-title">Törölhető kategóriák</h2>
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

						const dry = document.getElementById('wcec-dry-run');
						const recount = document.getElementById('wcec-recount');
						const del = document.getElementById('wcec-delete');
						const progress = document.getElementById('wcec-progress');
						const listWrap = document.getElementById('wcec-list-wrap');
						const listTitle = document.getElementById('wcec-list-title');
						const listBody = document.getElementById('wcec-list');

						let stats = null;

						// Only server/CDN/network failures are retried; auth problems and unexpected
						// pages stop immediately. "busy" means another batch still holds the server lock.
						async function request(mode) {
							let response;

							try {
								response = await fetch(ajaxurl, {
									method: 'POST',
									credentials: 'same-origin',
									body: new URLSearchParams({
										action: 'wcec_empty_categories',
										nonce: nonce,
										mode: mode
									})
								});
							} catch (networkError) {
								const error = new Error('Hálózati hiba: ' + networkError.message);
								error.retryable = true;
								throw error;
							}

							const text = await response.text();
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

								const error = new Error('A szerver nem JSON választ adott (HTTP ' + response.status + ').');
								error.retryable = response.status >= 500 || response.status === 429 || response.status === 408;
								throw error;
							}

							if (!result.success) {
								throw new Error(result.data || 'Ismeretlen hiba');
							}

							if (result.data && result.data.busy) {
								const error = new Error('Egy előző köteg még fut a szerveren.');
								error.busy = true;
								throw error;
							}

							return result.data;
						}

						function lock() {
							dry.disabled = true;
							recount.disabled = true;
							del.disabled = true;
						}

						function unlock() {
							dry.disabled = false;
							recount.disabled = !stats;
							del.disabled = !stats || stats.deletable === 0;
						}

						function esc(value) {
							const div = document.createElement('div');
							div.textContent = String(value);
							return div.innerHTML;
						}

						function render(data) {
							stats = data.stats;

							Object.keys(stats).forEach(key => {
								const el = document.getElementById('wcec-' + key);
								if (el) {
									el.textContent = Number(stats[key]).toLocaleString('hu-HU');
								}
							});

							const items = data.deletable || [];
							listBody.innerHTML = items.slice(0, LIST_LIMIT).map(item =>
								'<tr><td>' + esc(item.path) + '</td><td><code>' +
								esc(item.slug) + '</code></td><td>' + Number(item.id) + '</td></tr>'
							).join('');

							listTitle.textContent = 'Törölhető kategóriák (' +
								items.length.toLocaleString('hu-HU') + ' db' +
								(items.length > LIST_LIMIT ? ', az első ' + LIST_LIMIT + ' látszik' : '') + ')';
							listWrap.style.display = items.length ? '' : 'none';
						}

						dry.onclick = async () => {
							lock();
							stats = null;
							progress.textContent = 'Kategóriák ellenőrzése...';

							try {
								render(await request('dry'));
								progress.textContent = 'Dry run kész. Nem történt módosítás.';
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
								render(await request('recount'));
								progress.textContent = 'Számlálók frissítve, a táblázat a friss állapotot mutatja.';
							} catch (error) {
								progress.textContent = 'Hiba: ' + error.message;
							} finally {
								unlock();
							}
						};

						del.onclick = async () => {
							if (!stats || !stats.deletable) return;

							if (!confirm(
								stats.deletable +
								' üres kategóriát törölsz véglegesen. Van friss adatbázis-mentésed? Folytatod?'
							)) return;

							lock();

							let total = 0;
							let failure = null;
							let retries = 0;
							let busyWaits = 0;

							try {
								while (true) {
									let result;

									try {
										result = await request('delete');
									} catch (error) {
										if (error.busy) {
											if (++busyWaits > 72) {
												throw new Error('Egy előző köteg több mint 6 perce fut. Próbáld újra később.');
											}
											progress.textContent = 'Törölve: ' + total.toLocaleString('hu-HU') +
												' db – egy előző köteg még fut a szerveren, várakozás...';
											await sleep(5000);
											continue;
										}

										if (!error.retryable || retries >= 3) {
											throw error;
										}

										retries++;
										const wait = 10000 * Math.pow(2, retries - 1);
										progress.textContent = 'Törölve: ' + total.toLocaleString('hu-HU') +
											' db – ' + error.message + ' Újrapróbálás ' + retries + '/3 (' +
											(wait / 1000) + ' mp múlva)...';

										await sleep(wait);
										continue;
									}

									retries = 0;
									busyWaits = 0;
									total += result.changed;
									progress.textContent = 'Törölve: ' + total.toLocaleString('hu-HU') + ' db';

									if (result.error) {
										throw new Error(result.error);
									}

									if (result.done) {
										break;
									}

									await sleep(300);
								}
							} catch (error) {
								failure = error.message;
							}

							try {
								progress.textContent = 'Törölve: ' + total.toLocaleString('hu-HU') +
									' db – számlálók újraszámolása...';
								render(await request('recount'));
							} catch (error) {
								stats = null;
								failure = failure || error.message;
							}

							progress.textContent = 'Törölve: ' + total.toLocaleString('hu-HU') + ' db' +
								(failure ? ' – HIBA: ' + failure : ' – KÉSZ!');

							unlock();
						};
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

		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		if ( 'delete' === $mode ) {
			wp_send_json_success( wcec_delete_batch( 25 ) );
		}

		if ( 'dry' !== $mode && 'recount' !== $mode ) {
			wp_send_json_error( 'Érvénytelen művelet.' );
		}

		try {
			if ( 'recount' === $mode ) {
				if ( ! wcec_lock_acquire() ) {
					wp_send_json_success( [ 'busy' => true ] );
				}
				try {
					if ( function_exists( 'wc_recount_all_terms' ) ) {
						wc_recount_all_terms();
					}
				} finally {
					wcec_lock_release();
				}
			}

			$scan = wcec_scan();
		} catch ( Throwable $e ) {
			wp_send_json_error( 'Leállítva: ' . $e->getMessage() );
		}

		wp_send_json_success( $scan );
	}
);
