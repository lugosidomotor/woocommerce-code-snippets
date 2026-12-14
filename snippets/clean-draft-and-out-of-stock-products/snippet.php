<?php
/**
 * Snippet Name: Clean Draft & Out-of-Stock WooCommerce Products (Dry-Run → Trash → Empty Trash)
 * Repository:   https://github.com/lugosidomotor/woocommerce-code-snippets
 * Path:         snippets/clean-draft-and-out-of-stock-products/snippet.php
 * License:      GPL-2.0-or-later
 *
 * Adds a "Terméktakarítás" page under the WooCommerce admin menu that removes draft products and
 * published products whose stock status is `outofstock`. Private products and published products
 * on backorder (`onbackorder`) are always kept.
 *
 * Safety model:
 *   - The Dry run stores an approval snapshot (product IDs) for the current user. "Move to Trash" and
 *     "Empty Trash" only ever touch IDs from that snapshot; products that become eligible later are
 *     NOT included until a new Dry run. Every product is re-checked right before it is touched.
 *   - Progress is kept on the server, so it stays accurate even if a response is lost.
 *   - A shared, owner-token maintenance lock (also used by the category cleanup snippet) guarantees
 *     that no two cleanup batches ever run at the same time.
 *   - Each request processes at most 50 products and stops starting new ones after ~20 seconds, to
 *     stay far below CDN timeouts (Cloudflare's default is 125 s).
 *   - "Empty Trash" can be limited to products this tool moved to the Trash (default), or cover the
 *     whole product Trash as captured by the Dry run.
 *   - While emptying the Trash, the page-cache purges of WP Rocket, the Cloudflare plugin and LiteSpeed
 *     Cache are detached for that request: a trashed product is on no public page, so deleting it changes
 *     no cached page, and each purge (API calls, cache files, preload) costs about a second per product.
 *     Moving products to the Trash keeps the purges (those pages do change). Filter:
 *     wcpc_skip_cache_purge_on_empty (return false to keep them).
 *
 * Usage:
 *   1. Back up your database.
 *   2. Paste into WPCode / Code Snippets (PHP Snippet, admin area / Run Everywhere) and Activate.
 *   3. Open WooCommerce → Terméktakarítás, click "Dry run" and review the counts.
 *   4. Click "Lomtárba helyezés" (move to Trash). Check the shop, then "Lomtár ürítése" if all is well.
 *   5. Deactivate / remove this snippet after cleanup.
 *
 * Note: the admin UI labels are in Hungarian.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Shared maintenance lock (identical in the category cleanup snippet, guarded so both can be active).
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

function wcpc_ids( string $type ): array {
	$args = [
		'post_type'      => 'product',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'orderby'        => 'ID',
		'order'          => 'ASC',
		'no_found_rows'  => true,
	];

	switch ( $type ) {
		case 'draft':
		case 'trash':
		case 'private':
		case 'publish':
			$args['post_status'] = $type;
			break;
		case 'outofstock':
			$args['post_status'] = 'publish';
			$args['meta_query']  = [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				[
					'key'   => '_stock_status',
					'value' => 'outofstock',
				],
			];
			break;
		default:
			return [];
	}

	return array_map( 'intval', ( new WP_Query( $args ) )->posts );
}

function wcpc_snapshot_key(): string {
	return 'wcpc_snapshot_' . get_current_user_id();
}

function wcpc_get_snapshot(): ?array {
	$snapshot = get_option( wcpc_snapshot_key(), null );
	if ( ! is_array( $snapshot ) || (int) ( $snapshot['expires'] ?? 0 ) < time() ) {
		return null;
	}
	return $snapshot;
}

/**
 * Read-only counts, plus the state of the current user's approval snapshot.
 */
function wcpc_stats(): array {
	$draft      = count( wcpc_ids( 'draft' ) );
	$outofstock = count( wcpc_ids( 'outofstock' ) );
	$trash      = wcpc_ids( 'trash' );
	$tracked    = array_map( 'intval', (array) get_option( 'wcpc_trashed_ids', [] ) );
	$snapshot   = wcpc_get_snapshot();

	return [
		'draft'      => $draft,
		'outofstock' => $outofstock,
		'total'      => $draft + $outofstock,
		'remaining'  => count( wcpc_ids( 'publish' ) ) - $outofstock,
		'private'    => count( wcpc_ids( 'private' ) ),
		'trash'      => count( $trash ),
		'trash_tool' => count( array_intersect( $trash, $tracked ) ),
		'snapshot'   => $snapshot ? [
			'created'        => (int) $snapshot['created'],
			'move_total'     => count( $snapshot['move'] ),
			'move_pos'       => (int) $snapshot['move_pos'],
			'empty_tool'     => count( $snapshot['empty_tool'] ),
			'empty_tool_pos' => (int) $snapshot['empty_tool_pos'],
			'empty_all'      => count( $snapshot['empty_all'] ),
			'empty_all_pos'  => (int) $snapshot['empty_all_pos'],
		] : null,
	];
}

/**
 * Dry run: stores the approval snapshot for the current user (valid for 24 hours).
 */
function wcpc_create_snapshot(): array {
	$trash   = wcpc_ids( 'trash' );
	$tracked = array_values( array_intersect( array_map( 'intval', (array) get_option( 'wcpc_trashed_ids', [] ) ), $trash ) );

	// Forget tracked IDs that are no longer in the Trash (restored or already deleted).
	update_option( 'wcpc_trashed_ids', $tracked, false );

	$snapshot = [
		'created'        => time(),
		'expires'        => time() + DAY_IN_SECONDS,
		'move'           => array_values( array_unique( array_merge( wcpc_ids( 'draft' ), wcpc_ids( 'outofstock' ) ) ) ),
		'move_pos'       => 0,
		'empty_tool'     => $tracked,
		'empty_tool_pos' => 0,
		'empty_all'      => $trash,
		'empty_all_pos'  => 0,
	];
	update_option( wcpc_snapshot_key(), $snapshot, false );

	return wcpc_stats();
}

/**
 * Is this callback a page-cache purge of WP Rocket, the Cloudflare plugin or LiteSpeed Cache?
 */
function wcpc_is_purge_callback( $callback ): bool {
	if ( is_string( $callback ) ) {
		return in_array( $callback, (array) apply_filters( 'wcpc_purge_functions', [ 'rocket_clean_post' ] ), true );
	}
	if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && is_string( $callback[1] ) ) {
		$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
		foreach ( (array) apply_filters( 'wcpc_purge_class_prefixes', [ 'WP_Rocket\\', 'CF\\', 'LiteSpeed\\' ] ) as $prefix ) {
			if ( 0 === strpos( $class, (string) $prefix ) && preg_match( '/purge|clean/i', $callback[1] ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Detaches the page-cache purge callbacks from the hooks a permanent product deletion fires, for the rest of
 * this request, and returns them so wcpc_reattach_purges() can put them back. Only used while emptying the
 * Trash: trashed products are on no public page, so their deletion changes no cached page.
 */
function wcpc_detach_purges(): array {
	global $wp_filter;

	if ( ! apply_filters( 'wcpc_skip_cache_purge_on_empty', true ) ) {
		return [];
	}

	$hooks = [
		'wp_trash_post', 'before_delete_post', 'delete_post', 'deleted_post', 'after_delete_post', 'clean_post_cache',
		'transition_post_status', 'edit_post', 'save_post', 'wp_update_comment_count', 'delete_attachment',
		'woocommerce_delete_product', 'woocommerce_before_delete_product_variation', 'woocommerce_delete_product_variation',
	];

	$removed = [];
	foreach ( $hooks as $hook ) {
		if ( empty( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof WP_Hook ) {
			continue;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( wcpc_is_purge_callback( $callback['function'] ) ) {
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

function wcpc_reattach_purges( array $removed ): void {
	foreach ( $removed as [ $hook, $function, $priority, $accepted_args ] ) {
		add_filter( $hook, $function, $priority, $accepted_args );
	}
}

/**
 * Processes the next part of the approved snapshot. $mode: "move" | "empty"; $scope: "tool" | "all".
 */
function wcpc_process_batch( string $mode, string $scope = 'tool' ): array {
	$snapshot = wcpc_get_snapshot();
	if ( ! $snapshot ) {
		return [ 'error' => 'Nincs érvényes jóváhagyás. Futtass előbb Dry runt.', 'fatal' => true ];
	}

	if ( 'move' === $mode ) {
		// Never delete directly: refuse to run when the WordPress Trash is disabled.
		if ( ! defined( 'EMPTY_TRASH_DAYS' ) || EMPTY_TRASH_DAYS <= 0 ) {
			return [ 'error' => 'A WordPress lomtár ki van kapcsolva. A művelet leállt.', 'fatal' => true ];
		}
		$list_key = 'move';
		$pos_key  = 'move_pos';
	} else {
		$list_key = 'all' === $scope ? 'empty_all' : 'empty_tool';
		$pos_key  = $list_key . '_pos';
	}

	$token = wc_maint_lock_acquire();
	if ( false === $token ) {
		return [ 'busy' => true ];
	}

	// Finish the batch even if the browser or CDN gives up waiting.
	ignore_user_abort( true );
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	$deadline       = microtime( true ) + (float) apply_filters( 'wcpc_batch_seconds', 20 );
	$max            = 50;
	$changed        = 0;
	$skipped        = 0;
	$error          = null;
	$tracked_add    = [];
	$tracked_remove = [];
	$deferred_was   = wp_defer_term_counting();
	$comments_was   = wp_defer_comment_counting();
	$detached       = [];
	$work_seconds   = 0.0;

	try {
		// Re-read inside the lock, so a request that waited for the lock continues where the last one ended.
		$snapshot = wcpc_get_snapshot();
		$list     = $snapshot[ $list_key ];
		$pos      = (int) $snapshot[ $pos_key ];

		// Recount product category terms (and review counts) once per batch instead of after every product.
		wp_defer_term_counting( true );
		wp_defer_comment_counting( true );

		// Trashed products are on no public page: their permanent deletion needs no page-cache purge.
		if ( 'empty' === $mode ) {
			$detached = wcpc_detach_purges();
		}

		for ( $n = 0; $pos < count( $list ) && $n < $max && microtime( true ) < $deadline; $n++ ) {
			$id = (int) $list[ $pos ];

			if ( get_post_type( $id ) !== 'product' ) {
				$pos++; // Already gone or not a product any more.
				$skipped++;
				continue;
			}

			if ( ! current_user_can( 'delete_post', $id ) ) {
				$error = 'Nincs jogosultság a termék törléséhez: #' . $id;
				break;
			}

			$status = get_post_status( $id );

			if ( 'move' === $mode ) {
				// Ismételt ellenőrzés közvetlenül a művelet előtt (privát és utánrendelhető termékek védelme).
				$eligible = 'draft' === $status || ( 'publish' === $status && 'outofstock' === get_post_meta( $id, '_stock_status', true ) );
				if ( ! $eligible ) {
					$pos++;
					$skipped++;
					continue;
				}

				$product = wc_get_product( $id );
				if ( ! $product ) {
					$error = 'Nem betölthető termék: #' . $id;
					break;
				}

				$product->delete( false ); // false = Trash, never a permanent delete.

				if ( get_post_status( $id ) !== 'trash' ) {
					$error = 'Nem helyezhető lomtárba: #' . $id;
					break;
				}
				$tracked_add[] = $id;
			} else {
				if ( 'trash' !== $status ) {
					$pos++; // Restored since the Dry run: keep it.
					$skipped++;
					continue;
				}

				$started = microtime( true );
				$product = wc_get_product( $id );
				if ( $product ) {
					$product->delete( true );
				} else {
					wp_delete_post( $id, true );
				}
				$work_seconds += microtime( true ) - $started;

				if ( get_post( $id ) ) {
					$error = 'Nem törölhető termék: #' . $id;
					break;
				}
				$tracked_remove[] = $id;
			}

			$pos++;
			$changed++;
		}
	} catch ( Throwable $e ) {
		$error = 'Termék #' . ( $id ?? 0 ) . ': ' . $e->getMessage();
	} finally {
		try {
			wcpc_reattach_purges( $detached );
			wp_defer_term_counting( false );
			if ( $deferred_was ) {
				wp_defer_term_counting( true );
			}
			wp_defer_comment_counting( false );
			if ( $comments_was ) {
				wp_defer_comment_counting( true );
			}

			if ( isset( $snapshot, $pos ) ) {
				$snapshot[ $pos_key ] = $pos;
				update_option( wcpc_snapshot_key(), $snapshot, false );
			}

			if ( $tracked_add || $tracked_remove ) {
				$tracked = array_map( 'intval', (array) get_option( 'wcpc_trashed_ids', [] ) );
				$tracked = array_values( array_diff( array_unique( array_merge( $tracked, $tracked_add ) ), $tracked_remove ) );
				update_option( 'wcpc_trashed_ids', $tracked, false );
			}
		} finally {
			wc_maint_lock_release( $token );
		}
	}

	$total = isset( $list ) ? count( $list ) : 0;
	$pos   = $pos ?? 0;

	$deleted = count( $tracked_remove );

	return [
		'busy'            => false,
		'changed'         => $changed,
		'skipped'         => $skipped,
		'processed'       => $pos,
		'total'           => $total,
		'done'            => ! $error && $pos >= $total,
		'error'           => $error,
		'ms_per_product'  => $deleted ? (int) round( 1000 * $work_seconds / $deleted ) : null,
		'purges_detached' => count( $detached ),
	];
}

add_action(
	'admin_menu',
	static function (): void {
		add_submenu_page(
			'woocommerce',
			'Terméktakarítás',
			'Terméktakarítás',
			'manage_woocommerce',
			'wc-product-cleanup',
			static function (): void {
				?>
				<div class="wrap">
					<h1>WooCommerce terméktakarítás</h1>

					<p>Vázlatok és elfogyott közzétett termékek biztonságos eltávolítása.</p>

					<p>
						A magánjellegű és utánrendelhető közzétett termékek megmaradnak. A műveletek csak a
						legutóbbi Dry run által jóváhagyott termékekre vonatkoznak; ami később válik
						jogosulttá, az csak egy új Dry run után kerül sorra.
					</p>

					<table class="widefat striped" style="max-width:750px;margin:20px 0;">
						<thead>
							<tr>
								<th>Termékek</th>
								<th>Darabszám</th>
							</tr>
						</thead>
						<tbody>
							<tr><td>Vázlatok</td><td id="wcpc-draft">-</td></tr>
							<tr><td>Közzétett, elfogyott</td><td id="wcpc-outofstock">-</td></tr>
							<tr>
								<td><strong>Összesen eltávolítandó</strong></td>
								<td id="wcpc-total" style="color:#b32d2e;font-weight:bold;">-</td>
							</tr>
							<tr><td>Megmaradó közzétett termékek</td><td id="wcpc-remaining">-</td></tr>
							<tr><td>Megmaradó magánjellegű termékek</td><td id="wcpc-private">-</td></tr>
							<tr><td>Jelenleg lomtárban</td><td id="wcpc-trash">-</td></tr>
							<tr><td>&nbsp;&nbsp;ebből ez az eszköz tette a lomtárba</td><td id="wcpc-trash_tool">-</td></tr>
						</tbody>
					</table>

					<p id="wcpc-snapshot-info" style="color:#50575e;">Még nincs jóváhagyott Dry run.</p>

					<p>
						<button id="wcpc-dry-run" class="button button-secondary">Dry run</button>

						<button id="wcpc-move" class="button button-primary" disabled>Lomtárba helyezés</button>

						<select id="wcpc-empty-scope" style="vertical-align:top;">
							<option value="tool">Csak az eszköz által lomtárba tett termékek</option>
							<option value="all">A teljes terméklomtár (Dry run pillanatképe szerint)</option>
						</select>

						<button id="wcpc-empty" class="button button-secondary"
								style="color:#b32d2e;border-color:#b32d2e;" disabled>Lomtár ürítése</button>
					</p>

					<h2 id="wcpc-progress">Első lépés: Dry run</h2>

					<script>
					(() => {
						const nonce = '<?php echo esc_js( wp_create_nonce( 'wcpc_cleanup' ) ); ?>';
						const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
						const fmt = n => Number(n).toLocaleString('hu-HU');

						const dry = document.getElementById('wcpc-dry-run');
						const move = document.getElementById('wcpc-move');
						const empty = document.getElementById('wcpc-empty');
						const scopeSelect = document.getElementById('wcpc-empty-scope');
						const progress = document.getElementById('wcpc-progress');
						const snapInfo = document.getElementById('wcpc-snapshot-info');

						let stats = null;

						function retryError(message, waitSeconds) {
							const error = new Error(message);
							error.retryable = true;
							error.wait = waitSeconds || 0;
							return error;
						}

						// Retries only server/CDN/network failures; auth problems and unexpected pages stop.
						async function request(mode, extra) {
							let response;
							let text;

							try {
								response = await fetch(ajaxurl, {
									method: 'POST',
									credentials: 'same-origin',
									body: new URLSearchParams(Object.assign({
										action: 'wcpc_cleanup_products',
										nonce: nonce,
										mode: mode
									}, extra || {}))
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
							if ((mode === 'move' || mode === 'empty') && (typeof data.processed !== 'number' || typeof data.total !== 'number')) {
								if (data.fatal && data.error) {
									throw new Error(data.error);
								}
								throw new Error('Érvénytelen válaszformátum.');
							}

							return data;
						}

						function render(data) {
							stats = data;
							['draft', 'outofstock', 'total', 'remaining', 'private', 'trash', 'trash_tool'].forEach(key => {
								const el = document.getElementById('wcpc-' + key);
								if (el) el.textContent = fmt(stats[key]);
							});

							const s = stats.snapshot;
							snapInfo.textContent = s
								? 'Jóváhagyva: ' + new Date(s.created * 1000).toLocaleString('hu-HU') +
									' · lomtárba: ' + fmt(s.move_pos) + ' / ' + fmt(s.move_total) +
									' · ürítés (eszköz): ' + fmt(s.empty_tool_pos) + ' / ' + fmt(s.empty_tool) +
									' · ürítés (teljes): ' + fmt(s.empty_all_pos) + ' / ' + fmt(s.empty_all)
								: 'Még nincs jóváhagyott Dry run.';
						}

						function lock() {
							dry.disabled = move.disabled = empty.disabled = true;
						}

						function unlock() {
							const s = stats && stats.snapshot;
							dry.disabled = false;
							move.disabled = !s || s.move_pos >= s.move_total;
							const scope = scopeSelect.value;
							empty.disabled = !s || (scope === 'all' ? s.empty_all_pos >= s.empty_all : s.empty_tool_pos >= s.empty_tool);
						}

						scopeSelect.onchange = unlock;

						async function refresh() {
							render(await request('stats'));
						}

						dry.onclick = async () => {
							lock();
							progress.textContent = 'Termékek ellenőrzése és jóváhagyási pillanatkép készítése...';
							try {
								render(await request('dry'));
								progress.textContent = 'Dry run kész. Nem történt módosítás; a fenti termékek jóváhagyva.';
							} catch (error) {
								progress.textContent = 'Hiba: ' + error.message;
							} finally {
								unlock();
							}
						};

						async function process(mode, label, extra) {
							lock();

							let last = null;
							let failure = null;
							let retries = 0;
							let busyWaits = 0;
							const show = suffix => {
								const speed = last && last.ms_per_product ? ' · ~' + (last.ms_per_product / 1000).toLocaleString('hu-HU', { maximumFractionDigits: 1 }) + ' mp/termék' : '';
								progress.textContent = label + ': ' + (last ? fmt(last.processed) + ' / ' + fmt(last.total) : '0') +
									' feldolgozva' + speed + (suffix || '');
							};

							try {
								while (true) {
									try {
										last = await request(mode, extra);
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
								await refresh();
							} catch (error) {
								failure = failure || error.message;
							}

							show(failure
								? ' – HIBA: ' + failure + ' (a folytatáshoz kattints újra; a haladás a szerveren megmaradt)'
								: ' – KÉSZ!' + (mode === 'move' ? ' A lomtár ürítéséhez előbb futtass új Dry runt (új jóváhagyás).' : ''));
							unlock();
						}

						move.onclick = () => {
							const s = stats && stats.snapshot;
							if (!s) return;
							const left = s.move_total - s.move_pos;
							if (!confirm(fmt(left) + ' jóváhagyott terméket helyezel a lomtárba. Folytatod?')) return;
							process('move', 'Lomtárba helyezés');
						};

						empty.onclick = () => {
							const s = stats && stats.snapshot;
							if (!s) return;
							const scope = scopeSelect.value;
							const left = scope === 'all' ? s.empty_all - s.empty_all_pos : s.empty_tool - s.empty_tool_pos;
							const what = scope === 'all' ? 'a teljes terméklomtárból (Dry run szerint)' : 'az eszköz által lomtárba tett termékek közül';
							if (!confirm('FIGYELEM! ' + fmt(left) + ' termék véglegesen törlődik ' + what + '. Folytatod?')) return;
							process('empty', 'Végleges törlés', { scope: scope });
						};

						refresh().then(unlock).catch(() => {});
					})();
					</script>
				</div>
				<?php
			}
		);
	}
);

add_action(
	'wp_ajax_wcpc_cleanup_products',
	static function (): void {
		check_ajax_referer( 'wcpc_cleanup', 'nonce' );

		if (
			! current_user_can( 'manage_woocommerce' ) ||
			! current_user_can( 'delete_products' ) ||
			! current_user_can( 'delete_others_products' ) ||
			! current_user_can( 'delete_published_products' )
		) {
			wp_send_json_error( 'Nincs megfelelő jogosultság.', 403 );
		}

		if ( ! function_exists( 'wc_get_product' ) ) {
			wp_send_json_error( 'A WooCommerce nem aktív.' );
		}

		$mode = sanitize_key( $_POST['mode'] ?? '' );

		switch ( $mode ) {
			case 'stats':
				wp_send_json_success( wcpc_stats() );
				break;
			case 'dry':
				wp_send_json_success( wcpc_create_snapshot() );
				break;
			case 'move':
				wp_send_json_success( wcpc_process_batch( 'move' ) );
				break;
			case 'empty':
				$scope = 'all' === sanitize_key( $_POST['scope'] ?? '' ) ? 'all' : 'tool';
				wp_send_json_success( wcpc_process_batch( 'empty', $scope ) );
				break;
			default:
				wp_send_json_error( 'Érvénytelen művelet.' );
		}
	}
);
