<?php
/**
 * Snippet Name: Restore Trashed Out-of-Stock WooCommerce Products (to Their Previous Status)
 * Repository:   https://github.com/lugosidomotor/woocommerce-code-snippets
 * Path:         snippets/restore-trashed-out-of-stock-products/snippet.php
 * License:      GPL-2.0-or-later
 *
 * Brings back products that were PUBLISHED when they were moved to the Trash – typically the "published,
 * out of stock" products removed by clean-draft-and-out-of-stock-products – and leaves trashed DRAFTS in the
 * Trash. Products return to their previous status (published), with their original URL slug and their
 * variations. The stock status is not touched: out-of-stock products come back out of stock.
 *
 * Why a tool: the Trash list does not show which product was published and which was a draft before it was
 * trashed, so picking thousands of published products by hand is not practical, and a bulk "Restore" would bring
 * the drafts back too. WordPress keeps the previous status in the `_wp_trash_meta_status` post meta; this tool
 * selects by it. (WooCommerce already restores products to their previous status – WC_Post_Data hooks
 * wp_untrash_post_status – instead of WordPress' default "draft"; the tool enforces the same explicitly.)
 *
 * Admin: WooCommerce → Lomtár-visszaállítás.  Dry run (read-only, approval snapshot) → Visszaállítás.
 * Scope:  "tool" (default) – products clean-draft-and-out-of-stock-products moved to the Trash (option
 *                             wcpc_trashed_ids) that were published at that moment
 *         "all"            – every trashed product that was published before it was trashed
 *         optional time window: only products trashed within the last N hours
 * Only the previous status "publish" is ever restored; draft, pending and private products stay in the Trash.
 *
 * Safety: approval snapshot per user (24 h), state re-checked right before every product, at most 25 products
 * and ~20 seconds per request, shared owner-token maintenance lock (wc_maintenance_lock), server-side progress.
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

/**
 * Trashed products that were published before they were trashed: [ID => trashed-at timestamp], ID order.
 */
function wcrt_trashed_published(): array {
	global $wpdb;

	$rows = $wpdb->get_results(
		"SELECT p.ID, CAST(t.meta_value AS UNSIGNED) AS trashed_at
		 FROM {$wpdb->posts} p
		 INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_wp_trash_meta_status' AND s.meta_value = 'publish'
		 LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_wp_trash_meta_time'
		 WHERE p.post_type = 'product' AND p.post_status = 'trash'
		 GROUP BY p.ID
		 ORDER BY p.ID ASC"
	);

	$out = [];
	foreach ( (array) $rows as $row ) {
		$out[ (int) $row->ID ] = (int) $row->trashed_at;
	}
	return $out;
}

function wcrt_tool_ids(): array {
	return array_map( 'intval', (array) get_option( 'wcpc_trashed_ids', [] ) );
}

/**
 * Candidate IDs for a scope ("tool" | "all") and an optional window (hours, 0 = no limit).
 */
function wcrt_candidates( string $scope, int $hours ): array {
	$all = wcrt_trashed_published();
	if ( 'tool' === $scope ) {
		$all = array_intersect_key( $all, array_flip( wcrt_tool_ids() ) );
	}
	if ( $hours > 0 ) {
		$since = time() - $hours * HOUR_IN_SECONDS;
		$all   = array_filter( $all, static fn( $at ) => $at >= $since );
	}
	return array_map( 'intval', array_keys( $all ) );
}

function wcrt_snapshot_key(): string {
	return 'wcrt_snapshot_' . get_current_user_id();
}

function wcrt_get_snapshot(): ?array {
	$snapshot = get_option( wcrt_snapshot_key(), null );
	if ( ! is_array( $snapshot ) || (int) ( $snapshot['expires'] ?? 0 ) < time() ) {
		return null;
	}
	return $snapshot;
}

/**
 * Read-only counts: the Trash by previous status, candidates per scope, their stock status.
 */
function wcrt_stats(): array {
	global $wpdb;

	$by_previous = $wpdb->get_results(
		"SELECT COALESCE(s.meta_value, '') AS previous, COUNT(DISTINCT p.ID) AS n
		 FROM {$wpdb->posts} p
		 LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_wp_trash_meta_status'
		 WHERE p.post_type = 'product' AND p.post_status = 'trash'
		 GROUP BY previous"
	);
	$previous = [ 'publish' => 0, 'draft' => 0, 'private' => 0, 'pending' => 0, 'other' => 0 ];
	foreach ( (array) $by_previous as $row ) {
		$key              = isset( $previous[ $row->previous ] ) && 'other' !== $row->previous ? $row->previous : 'other';
		$previous[ $key ] += (int) $row->n;
	}

	$published = wcrt_trashed_published();
	$tool      = array_intersect_key( $published, array_flip( wcrt_tool_ids() ) );

	$stock = [ 'outofstock' => 0, 'instock' => 0, 'onbackorder' => 0, 'other' => 0 ];
	if ( $published ) {
		$ids  = implode( ',', array_map( 'intval', array_keys( $published ) ) );
		$rows = $wpdb->get_results( "SELECT meta_value AS stock, COUNT(*) AS n FROM {$wpdb->postmeta} WHERE meta_key = '_stock_status' AND post_id IN ($ids) GROUP BY meta_value" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only
		foreach ( (array) $rows as $row ) {
			$key           = isset( $stock[ $row->stock ] ) ? $row->stock : 'other';
			$stock[ $key ] += (int) $row->n;
		}
	}

	$snapshot = wcrt_get_snapshot();

	return [
		'trash'        => array_sum( $previous ),
		'prev_publish' => $previous['publish'],
		'prev_draft'   => $previous['draft'],
		'prev_other'   => $previous['private'] + $previous['pending'] + $previous['other'],
		'scope_tool'   => count( $tool ),
		'scope_all'    => count( $published ),
		'stock'        => $stock,
		'oldest'       => $published ? min( $published ) : null,
		'newest'       => $published ? max( $published ) : null,
		'snapshot'     => $snapshot ? [
			'created'  => (int) $snapshot['created'],
			'scope'    => $snapshot['scope'],
			'hours'    => (int) $snapshot['hours'],
			'total'    => count( $snapshot['ids'] ),
			'pos'      => (int) $snapshot['pos'],
			'restored' => (int) $snapshot['restored'],
			'skipped'  => (int) $snapshot['skipped'],
		] : null,
	];
}

/**
 * Dry run: stores the approval snapshot for the current user (valid for 24 hours) and returns a sample.
 */
function wcrt_create_snapshot( string $scope, int $hours ): array {
	$ids = wcrt_candidates( $scope, $hours );

	update_option(
		wcrt_snapshot_key(),
		[
			'created'  => time(),
			'expires'  => time() + DAY_IN_SECONDS,
			'scope'    => $scope,
			'hours'    => $hours,
			'ids'      => $ids,
			'pos'      => 0,
			'restored' => 0,
			'skipped'  => 0,
		],
		false
	);

	$sample = [];
	foreach ( array_slice( $ids, 0, 50 ) as $id ) {
		$sample[] = [
			'id'      => $id,
			'title'   => wp_strip_all_tags( get_the_title( $id ) ),
			'sku'     => (string) get_post_meta( $id, '_sku', true ),
			'stock'   => (string) get_post_meta( $id, '_stock_status', true ),
			'trashed' => (int) get_post_meta( $id, '_wp_trash_meta_time', true ),
		];
	}

	return array_merge( wcrt_stats(), [ 'sample' => $sample ] );
}

/**
 * Restores the next part of the approved snapshot.
 */
function wcrt_process_batch(): array {
	$snapshot = wcrt_get_snapshot();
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

	$deadline     = microtime( true ) + (float) apply_filters( 'wcrt_batch_seconds', 20 );
	$max          = (int) apply_filters( 'wcrt_batch_size', 25 );
	$restored     = [];
	$skipped      = 0;
	$error        = null;
	$deferred_was = wp_defer_term_counting();

	// Back to the status the post had before it was trashed (WordPress 5.6+ would use "draft"). It also
	// applies to the variations WooCommerce untrashes together with their parent product.
	$previous_status = static function ( $new_status, $post_id, $previous ) {
		return $previous ? $previous : $new_status;
	};

	try {
		$snapshot = wcrt_get_snapshot(); // re-read inside the lock
		$list     = $snapshot['ids'];
		$pos      = (int) $snapshot['pos'];

		wp_defer_term_counting( true );
		add_filter( 'wp_untrash_post_status', $previous_status, 10, 3 );

		for ( $n = 0; $pos < count( $list ) && $n < $max && microtime( true ) < $deadline; $n++ ) {
			$id = (int) $list[ $pos ];

			// Re-checked right before the change: still a trashed product that was published.
			if ( 'product' !== get_post_type( $id ) || 'trash' !== get_post_status( $id ) || 'publish' !== get_post_meta( $id, '_wp_trash_meta_status', true ) ) {
				$pos++;
				$skipped++;
				continue;
			}
			if ( ! current_user_can( 'delete_post', $id ) || ! current_user_can( 'publish_post', $id ) ) {
				$error = 'Nincs jogosultság a termék visszaállításához: #' . $id;
				break;
			}

			$result = wp_untrash_post( $id );
			clean_post_cache( $id );

			if ( ! $result || 'publish' !== get_post_status( $id ) ) {
				$error = 'Nem állítható vissza: #' . $id . ' (állapot: ' . get_post_status( $id ) . ')';
				break;
			}
			if ( function_exists( 'wc_delete_product_transients' ) ) {
				wc_delete_product_transients( $id );
			}

			$restored[] = $id;
			$pos++;
		}
	} catch ( Throwable $e ) {
		$error = 'Termék #' . ( $id ?? 0 ) . ': ' . $e->getMessage();
	} finally {
		try {
			remove_filter( 'wp_untrash_post_status', $previous_status, 10 );
			wp_defer_term_counting( false );
			if ( $deferred_was ) {
				wp_defer_term_counting( true );
			}

			if ( isset( $snapshot, $pos ) ) {
				$snapshot['pos']       = $pos;
				$snapshot['restored'] += count( $restored );
				$snapshot['skipped']  += $skipped;
				update_option( wcrt_snapshot_key(), $snapshot, false );
			}

			// The cleanup snippet must not treat restored products as its own Trash any more.
			if ( $restored && false !== get_option( 'wcpc_trashed_ids', false ) ) {
				update_option( 'wcpc_trashed_ids', array_values( array_diff( wcrt_tool_ids(), $restored ) ), false );
			}
		} finally {
			wc_maint_lock_release( $token );
		}
	}

	$total = isset( $list ) ? count( $list ) : 0;
	$pos   = $pos ?? 0;

	return [
		'busy'      => false,
		'changed'   => count( $restored ),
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
		add_submenu_page(
			'woocommerce',
			'Lomtár-visszaállítás',
			'Lomtár-visszaállítás',
			'manage_woocommerce',
			'wc-restore-trashed-products',
			static function (): void {
				?>
				<div class="wrap">
					<h1>Lomtárba tett közzétett termékek visszaállítása</h1>

					<p>
						Azokat a termékeket hozza vissza <strong>közzétett</strong> állapotba, amelyek a lomtárba helyezés
						pillanatában közzétettek voltak (például az elfogyott termékeket). A <strong>vázlatok a lomtárban
						maradnak</strong>. A termékek az eredeti URL-jükkel és a variációikkal együtt térnek vissza; a
						készletállapot nem változik.
					</p>
					<p style="color:#50575e;">
						Tipp: futtasd csendes időszakban, és előtte kapcsold ki a WP Rocket előtöltését; minden
						visszaállított termék cache-ürítést indít.
					</p>

					<table class="widefat striped" style="max-width:750px;margin:20px 0;">
						<thead><tr><th>Terméklomtár</th><th>Darabszám</th></tr></thead>
						<tbody>
							<tr><td>Termékek a lomtárban</td><td id="wcrt-trash">-</td></tr>
							<tr><td>&nbsp;&nbsp;lomtárba helyezéskor közzétett volt</td><td id="wcrt-prev_publish">-</td></tr>
							<tr><td>&nbsp;&nbsp;lomtárba helyezéskor vázlat volt (marad)</td><td id="wcrt-prev_draft">-</td></tr>
							<tr><td>&nbsp;&nbsp;egyéb előző állapot (marad)</td><td id="wcrt-prev_other">-</td></tr>
							<tr><td>Visszaállítható – a takarító eszköz tette a lomtárba</td><td id="wcrt-scope_tool">-</td></tr>
							<tr><td>Visszaállítható – minden korábban közzétett</td><td id="wcrt-scope_all">-</td></tr>
							<tr><td>&nbsp;&nbsp;ebből készletállapot: elfogyott / készleten / utánrendelhető</td><td id="wcrt-stock">-</td></tr>
							<tr><td>&nbsp;&nbsp;lomtárba helyezés ideje</td><td id="wcrt-range">-</td></tr>
						</tbody>
					</table>

					<p>
						<select id="wcrt-scope">
							<option value="tool">Csak amit a takarító eszköz tett a lomtárba</option>
							<option value="all">Minden lomtárba tett, korábban közzétett termék</option>
						</select>
						<select id="wcrt-hours">
							<option value="0">bármikor lomtárba téve</option>
							<option value="24">az elmúlt 24 órában</option>
							<option value="72">az elmúlt 3 napban</option>
							<option value="168">az elmúlt 7 napban</option>
						</select>
						<button id="wcrt-dry" class="button button-secondary">Dry run</button>
						<button id="wcrt-restore" class="button button-primary" disabled>Visszaállítás</button>
					</p>

					<p id="wcrt-snapshot-info" style="color:#50575e;">Még nincs jóváhagyott Dry run.</p>
					<h2 id="wcrt-progress">Első lépés: Dry run</h2>
					<div id="wcrt-sample"></div>

					<script>
					(() => {
						const nonce = '<?php echo esc_js( wp_create_nonce( 'wcrt_restore' ) ); ?>';
						const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
						const fmt = n => Number(n).toLocaleString('hu-HU');
						const when = t => t ? new Date(t * 1000).toLocaleString('hu-HU') : '-';
						const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

						const dry = document.getElementById('wcrt-dry');
						const restore = document.getElementById('wcrt-restore');
						const scope = document.getElementById('wcrt-scope');
						const hours = document.getElementById('wcrt-hours');
						const progress = document.getElementById('wcrt-progress');
						const snapInfo = document.getElementById('wcrt-snapshot-info');
						const sampleBox = document.getElementById('wcrt-sample');
						let stats = null;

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
									body: new URLSearchParams(Object.assign({ action: 'wcrt_restore_products', nonce: nonce, mode: mode }, extra || {}))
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
							if (mode === 'restore' && (typeof data.processed !== 'number' || typeof data.total !== 'number')) {
								throw new Error(data.error || 'Érvénytelen válaszformátum.');
							}
							return data;
						}

						function render(data) {
							stats = data;
							['trash', 'prev_publish', 'prev_draft', 'prev_other', 'scope_tool', 'scope_all'].forEach(key => {
								document.getElementById('wcrt-' + key).textContent = fmt(data[key]);
							});
							const st = data.stock;
							document.getElementById('wcrt-stock').textContent = fmt(st.outofstock) + ' / ' + fmt(st.instock) + ' / ' + fmt(st.onbackorder);
							document.getElementById('wcrt-range').textContent = data.oldest ? when(data.oldest) + ' – ' + when(data.newest) : '-';
							const s = data.snapshot;
							snapInfo.textContent = s
								? 'Jóváhagyva: ' + when(s.created) + ' · hatókör: ' + (s.scope === 'all' ? 'minden korábban közzétett' : 'takarító eszköz') +
									(s.hours ? ', elmúlt ' + s.hours + ' óra' : '') + ' · feldolgozva: ' + fmt(s.pos) + ' / ' + fmt(s.total) +
									' · visszaállítva: ' + fmt(s.restored) + ' · kihagyva: ' + fmt(s.skipped)
								: 'Még nincs jóváhagyott Dry run.';
							if (Array.isArray(data.sample)) {
								sampleBox.innerHTML = data.sample.length
									? '<h3>Az első ' + data.sample.length + ' visszaállítandó termék</h3><table class="widefat striped" style="max-width:900px"><thead><tr><th>ID</th><th>Név</th><th>SKU</th><th>Készlet</th><th>Lomtárba téve</th></tr></thead><tbody>' +
										data.sample.map(p => '<tr><td>' + p.id + '</td><td>' + esc(p.title) + '</td><td>' + esc(p.sku) + '</td><td>' + esc(p.stock) + '</td><td>' + when(p.trashed) + '</td></tr>').join('') + '</tbody></table>'
									: '<p>Nincs visszaállítandó termék ezzel a beállítással.</p>';
							}
						}

						function lock() { dry.disabled = restore.disabled = true; }
						function unlock() {
							const s = stats && stats.snapshot;
							dry.disabled = false;
							restore.disabled = !s || s.pos >= s.total;
						}

						dry.onclick = async () => {
							lock();
							progress.textContent = 'Lomtár ellenőrzése és jóváhagyási pillanatkép készítése...';
							try {
								render(await request('dry', { scope: scope.value, hours: hours.value }));
								progress.textContent = 'Dry run kész. Nem történt módosítás; a lista jóváhagyva.';
							} catch (error) {
								progress.textContent = 'Hiba: ' + error.message;
							} finally {
								unlock();
							}
						};

						restore.onclick = async () => {
							const s = stats && stats.snapshot;
							if (!s) return;
							if (!confirm(fmt(s.total - s.pos) + ' terméket állítasz vissza közzétett állapotba. Folytatod?')) return;
							lock();
							let last = null;
							let failure = null;
							let retries = 0;
							let busyWaits = 0;
							const show = suffix => {
								progress.textContent = 'Visszaállítás: ' + (last ? fmt(last.processed) + ' / ' + fmt(last.total) : '0') + ' feldolgozva' + (suffix || '');
							};
							try {
								while (true) {
									try {
										last = await request('restore');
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
									await sleep(500);
								}
							} catch (error) {
								failure = error.message;
							}
							try {
								render(await request('stats'));
							} catch (error) {
								failure = failure || error.message;
							}
							show(failure ? ' – HIBA: ' + failure + ' (a folytatáshoz kattints újra; a haladás a szerveren megmaradt)' : ' – KÉSZ!');
							unlock();
						};

						request('stats').then(render).then(unlock).catch(error => { progress.textContent = 'Hiba: ' + error.message; });
					})();
					</script>
				</div>
				<?php
			}
		);
	}
);

add_action(
	'wp_ajax_wcrt_restore_products',
	static function (): void {
		check_ajax_referer( 'wcrt_restore', 'nonce' );

		if (
			! current_user_can( 'manage_woocommerce' ) ||
			! current_user_can( 'publish_products' ) ||
			! current_user_can( 'edit_others_products' ) ||
			! current_user_can( 'delete_others_products' )
		) {
			wp_send_json_error( 'Nincs megfelelő jogosultság.', 403 );
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			wp_send_json_error( 'A WooCommerce nem aktív.' );
		}

		switch ( sanitize_key( $_POST['mode'] ?? '' ) ) {
			case 'stats':
				wp_send_json_success( wcrt_stats() );
				break;
			case 'dry':
				$scope = 'all' === sanitize_key( $_POST['scope'] ?? '' ) ? 'all' : 'tool';
				$hours = max( 0, min( 24 * 30, (int) ( $_POST['hours'] ?? 0 ) ) );
				wp_send_json_success( wcrt_create_snapshot( $scope, $hours ) );
				break;
			case 'restore':
				wp_send_json_success( wcrt_process_batch() );
				break;
			default:
				wp_send_json_error( 'Érvénytelen művelet.' );
		}
	}
);
