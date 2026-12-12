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
 * `product_count_product_cat` meta is 0, it has no protected descendant, and it is not the
 * default product category. Deletion runs deepest-first, so no subcategory is ever re-parented.
 *
 * Steps: read-only Dry run → (optional) recount WooCommerce term counts → delete in batches.
 * Every action is an authenticated AJAX POST with a nonce and the `manage_product_terms` capability.
 *
 * Usage:
 *   1. Back up your database.
 *   2. Paste into WPCode / Code Snippets (PHP Snippet, admin area / Run Everywhere) and Activate.
 *   3. Open WooCommerce → Üres kategóriák, click "Dry run" and review the list.
 *   4. Click "Üres kategóriák törlése" and confirm.
 *   5. Deactivate / remove this snippet after cleanup.
 *
 * Note: the admin UI labels are in Hungarian.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads every product category with real product usage straight from the database
 * and classifies it. Returns deletable terms deepest-first.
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

	if ( ! is_array( $rows ) ) {
		return [ 'error' => 'Adatbázis-lekérdezési hiba.' ];
	}

	// Load all term meta in one query instead of one per category.
	update_termmeta_cache( array_map( 'intval', wp_list_pluck( $rows, 'term_id' ) ) );

	$by_id    = [];
	$children = [];
	foreach ( $rows as $r ) {
		$tid           = (int) $r->term_id;
		$r->meta_count = (int) get_term_meta( $tid, 'product_count_product_cat', true );
		$by_id[ $tid ] = $r;
		$children[ (int) $r->parent ][] = $tid;
	}

	// A descendant that is not deletable protects all of its ancestors.
	$has_protected_descendant = static function ( int $tid ) use ( &$has_protected_descendant, $by_id, $children, $default_cat ): bool {
		foreach ( $children[ $tid ] ?? [] as $cid ) {
			if ( ! isset( $by_id[ $cid ] ) ) {
				continue;
			}
			$c = $by_id[ $cid ];
			if (
				$cid === $default_cat ||
				(int) $c->live_products > 0 ||
				(int) $c->trashed_products > 0 ||
				(int) $c->meta_count > 0 ||
				$has_protected_descendant( $cid )
			) {
				return true;
			}
		}
		return false;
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
		'stale'         => 0,
		'parents'       => 0,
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
 * Fresh, per-term usage check used right before a term is deleted.
 */
function wcec_term_is_still_empty( int $term_id ): bool {
	global $wpdb;

	$term = get_term( $term_id, 'product_cat' );
	if ( ! $term instanceof WP_Term ) {
		return false;
	}
	if ( $term_id === (int) get_option( 'default_product_cat', 0 ) ) {
		return false;
	}
	if ( (int) get_term_meta( $term_id, 'product_count_product_cat', true ) > 0 ) {
		return false;
	}
	// Any remaining child (deletable children were removed earlier in deepest-first order) blocks deletion.
	if ( ! empty( get_term_children( $term_id, 'product_cat' ) ) ) {
		return false;
	}

	$used = (int) $wpdb->get_var(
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

	return 0 === $used;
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
						vázlat, privát vagy lomtárban lévő), amelynek nem üres alkategóriája van,
						és az alapértelmezett kategória.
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
							<tr><td>Védett: elavult WooCommerce-számláló (újraszámolás után nézd meg újra)</td><td id="wcec-stale">-</td></tr>
							<tr><td>Védett: nem üres alkategóriája van</td><td id="wcec-parents">-</td></tr>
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

						const dry = document.getElementById('wcec-dry-run');
						const recount = document.getElementById('wcec-recount');
						const del = document.getElementById('wcec-delete');
						const progress = document.getElementById('wcec-progress');
						const listWrap = document.getElementById('wcec-list-wrap');
						const listTitle = document.getElementById('wcec-list-title');
						const listBody = document.getElementById('wcec-list');

						let stats = null;

						async function request(mode) {
							const response = await fetch(ajaxurl, {
								method: 'POST',
								credentials: 'same-origin',
								body: new URLSearchParams({
									action: 'wcec_empty_categories',
									nonce: nonce,
									mode: mode
								})
							});

							const text = await response.text();
							let result;

							try {
								result = JSON.parse(text);
							} catch (parseError) {
								const error = new Error(
									'A szerver nem JSON választ adott (HTTP ' +
									response.status + ', valószínűleg időtúllépés).'
								);
								error.retryable = true;
								throw error;
							}

							if (!result.success) {
								throw new Error(result.data || 'Ismeretlen hiba');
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

						async function refresh() {
							render(await request('dry'));
						}

						dry.onclick = async () => {
							lock();
							stats = null;
							progress.textContent = 'Kategóriák ellenőrzése...';

							try {
								await refresh();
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

							try {
								while (true) {
									let result;

									try {
										result = await request('delete');
										retries = 0;
									} catch (error) {
										const retryable = error.retryable || error instanceof TypeError;

										if (!retryable || retries >= 3) {
											throw error;
										}

										retries++;
										progress.textContent = 'Törölve: ' +
											total.toLocaleString('hu-HU') + ' db – időtúllépés, újrapróbálás ' +
											retries + '/3 (10 mp múlva)...';

										await new Promise(resolve => setTimeout(resolve, 10000));
										continue;
									}

									total += result.changed;
									progress.textContent = 'Törölve: ' + total.toLocaleString('hu-HU') + ' db';

									if (result.error) {
										throw new Error(result.error);
									}

									if (result.done) {
										break;
									}

									await new Promise(resolve => setTimeout(resolve, 300));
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

		if ( 'recount' === $mode ) {
			if ( function_exists( 'wc_recount_all_terms' ) ) {
				wc_recount_all_terms();
			}
			$mode = 'dry';
		}

		if ( 'dry' === $mode ) {
			$scan = wcec_scan();
			if ( isset( $scan['error'] ) ) {
				wp_send_json_error( $scan['error'] );
			}
			wp_send_json_success( $scan );
		}

		if ( 'delete' !== $mode ) {
			wp_send_json_error( 'Érvénytelen művelet.' );
		}

		$scan = wcec_scan();
		if ( isset( $scan['error'] ) ) {
			wp_send_json_error( $scan['error'] );
		}

		$batch   = array_slice( $scan['deletable'], 0, 25 );
		$changed = 0;
		$error   = null;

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

		wp_send_json_success(
			[
				'changed' => $changed,
				'done'    => empty( $batch ),
				'error'   => $error,
			]
		);
	}
);
