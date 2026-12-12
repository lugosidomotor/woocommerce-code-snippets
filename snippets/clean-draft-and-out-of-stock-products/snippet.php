<?php
/**
 * Snippet Name: Clean Draft & Out-of-Stock WooCommerce Products (Dry-Run → Trash → Empty Trash)
 * Repository:   https://github.com/lugosidomotor/woocommerce-code-snippets
 * Path:         snippets/clean-draft-and-out-of-stock-products/snippet.php
 * License:      GPL-2.0-or-later
 *
 * Adds a "Terméktakarítás" page under the WooCommerce admin menu that removes, in batches
 * (50 drafts / 10 published products per request, to stay under CDN timeouts):
 *   - every draft product, and
 *   - every published product whose stock status is `outofstock`.
 * Private products and published products on backorder (`onbackorder`) are always kept.
 *
 * Three explicit steps: read-only Dry run → move to Trash (reversible) → empty the product Trash (permanent).
 * Every action is an authenticated AJAX POST with a nonce and capability checks; eligibility is
 * re-checked right before each product is touched, and the run stops on the first error.
 *
 * Usage:
 *   1. Back up your database.
 *   2. Paste into WPCode / Code Snippets (PHP Snippet, Run Everywhere / Admin only) and Activate.
 *   3. Open WooCommerce → Terméktakarítás, click "Dry run" and review the counts.
 *   4. Click "Lomtárba helyezés" (move to Trash). Check the shop, then "Lomtár ürítése" (empty Trash) if all is well.
 *   5. Deactivate / remove this snippet immediately after cleanup.
 *
 * Note: the admin UI labels are in Hungarian.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wcpc_cleanup_query($type, $count = false, $limit = 50) {
    $args = [
        'post_type'      => 'product',
        'posts_per_page' => $count ? 1 : (int) $limit,
        'fields'         => 'ids',
        'orderby'        => 'ID',
        'order'          => 'ASC',
        'no_found_rows'  => !$count,
    ];

    switch ($type) {
        case 'draft':
            $args['post_status'] = 'draft';
            break;

        case 'outofstock':
            $args['post_status'] = 'publish';
            $args['meta_query'] = [
                [
                    'key'     => '_stock_status',
                    'value'   => 'outofstock',
                    'compare' => '=',
                ],
            ];
            break;

        case 'trash':
            $args['post_status'] = 'trash';
            break;

        case 'private':
            $args['post_status'] = 'private';
            break;

        case 'publish':
            $args['post_status'] = 'publish';
            break;

        default:
            return $count ? 0 : [];
    }

    $query = new WP_Query($args);

    return $count
        ? (int) $query->found_posts
        : $query->posts;
}

function wcpc_cleanup_stats() {
    $draft = wcpc_cleanup_query('draft', true);
    $outofstock = wcpc_cleanup_query('outofstock', true);
    $published = wcpc_cleanup_query('publish', true);

    return [
        'draft'      => $draft,
        'outofstock' => $outofstock,
        'total'      => $draft + $outofstock,
        'remaining'  => $published - $outofstock,
        'private'    => wcpc_cleanup_query('private', true),
        'trash'      => wcpc_cleanup_query('trash', true),
    ];
}

add_action('admin_menu', function () {
    add_submenu_page(
        'woocommerce',
        'Terméktakarítás',
        'Terméktakarítás',
        'manage_woocommerce',
        'wc-product-cleanup',
        function () {
            ?>
            <div class="wrap">
                <h1>WooCommerce terméktakarítás</h1>

                <p>
                    Vázlatok és elfogyott közzétett termékek
                    biztonságos eltávolítása.
                </p>

                <p>
                    A magánjellegű és utánrendelhető
                    közzétett termékek megmaradnak.
                </p>

                <table class="widefat striped"
                       style="max-width:750px;margin:20px 0;">
                    <thead>
                        <tr>
                            <th>Termékek</th>
                            <th>Darabszám</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>Vázlatok</td>
                            <td id="wcpc-draft">-</td>
                        </tr>
                        <tr>
                            <td>Közzétett, elfogyott</td>
                            <td id="wcpc-outofstock">-</td>
                        </tr>
                        <tr>
                            <td><strong>Összesen eltávolítandó</strong></td>
                            <td id="wcpc-total"
                                style="color:#b32d2e;font-weight:bold;">-</td>
                        </tr>
                        <tr>
                            <td>Megmaradó közzétett termékek</td>
                            <td id="wcpc-remaining">-</td>
                        </tr>
                        <tr>
                            <td>Megmaradó magánjellegű termékek</td>
                            <td id="wcpc-private">-</td>
                        </tr>
                        <tr>
                            <td>Jelenleg lomtárban</td>
                            <td id="wcpc-trash">-</td>
                        </tr>
                    </tbody>
                </table>

                <p>
                    <button id="wcpc-dry-run"
                            class="button button-secondary">
                        Dry run
                    </button>

                    <button id="wcpc-move"
                            class="button button-primary"
                            disabled>
                        Lomtárba helyezés
                    </button>

                    <button id="wcpc-empty"
                            class="button button-secondary"
                            style="color:#b32d2e;border-color:#b32d2e;"
                            disabled>
                        Lomtár ürítése
                    </button>
                </p>

                <h2 id="wcpc-progress">
                    Első lépés: Dry run
                </h2>

                <script>
                (() => {
                    const nonce = '<?php echo esc_js(
                        wp_create_nonce('wcpc_cleanup')
                    ); ?>';

                    const dry = document.getElementById('wcpc-dry-run');
                    const move = document.getElementById('wcpc-move');
                    const empty = document.getElementById('wcpc-empty');
                    const progress = document.getElementById('wcpc-progress');

                    let stats = null;

                    async function request(mode) {
                        const response = await fetch(ajaxurl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            body: new URLSearchParams({
                                action: 'wcpc_cleanup_products',
                                nonce: nonce,
                                mode: mode
                            })
                        });

                        const text = await response.text();
                        let result;

                        try {
                            result = JSON.parse(text);
                        } catch (parseError) {
                            // E.g. a CDN timeout page (Cloudflare 524) instead of JSON.
                            const error = new Error(
                                'A szerver nem JSON választ adott (HTTP ' +
                                response.status + ', valószínűleg időtúllépés).'
                            );
                            error.retryable = true;
                            throw error;
                        }

                        if (!result.success) {
                            throw new Error(
                                result.data || 'Ismeretlen hiba'
                            );
                        }

                        return result.data;
                    }

                    function lock() {
                        dry.disabled = true;
                        move.disabled = true;
                        empty.disabled = true;
                    }

                    function unlock() {
                        dry.disabled = false;
                        move.disabled = !stats || stats.total === 0;
                        empty.disabled = !stats || stats.trash === 0;
                    }

                    async function refreshStats() {
                        stats = await request('dry');

                        Object.keys(stats).forEach(key => {
                            const el = document.getElementById('wcpc-' + key);

                            if (el) {
                                el.textContent = Number(
                                    stats[key]
                                ).toLocaleString('hu-HU');
                            }
                        });
                    }

                    dry.onclick = async () => {
                        lock();
                        stats = null;
                        progress.textContent = 'Termékek ellenőrzése...';

                        try {
                            await refreshStats();

                            progress.textContent =
                                'Dry run kész. Nem történt módosítás.';
                        } catch (error) {
                            progress.textContent =
                                'Hiba: ' + error.message;
                        } finally {
                            unlock();
                        }
                    };

                    async function process(mode, label) {
                        lock();

                        let total = 0;
                        let failure = null;
                        let retries = 0;

                        try {
                            while (true) {
                                let result;

                                try {
                                    result = await request(mode);
                                    retries = 0;
                                } catch (error) {
                                    // Timeouts / network errors: the batch is safe to repeat,
                                    // because every product is re-checked on the server.
                                    const retryable = error.retryable || error instanceof TypeError;

                                    if (!retryable || retries >= 3) {
                                        throw error;
                                    }

                                    retries++;
                                    progress.textContent =
                                        label + ': ' +
                                        total.toLocaleString('hu-HU') + ' db – ' +
                                        'időtúllépés, újrapróbálás ' + retries + '/3 (10 mp múlva)...';

                                    await new Promise(
                                        resolve => setTimeout(resolve, 10000)
                                    );
                                    continue;
                                }

                                total += result.changed;

                                progress.textContent =
                                    label + ': ' +
                                    total.toLocaleString('hu-HU') + ' db';

                                if (result.error) {
                                    throw new Error(result.error);
                                }

                                if (result.done) {
                                    break;
                                }

                                await new Promise(
                                    resolve => setTimeout(resolve, 300)
                                );
                            }
                        } catch (error) {
                            failure = error.message;
                        }

                        try {
                            await refreshStats();
                        } catch (error) {
                            stats = null;
                            failure = failure || error.message;
                        }

                        progress.textContent =
                            label + ': ' +
                            total.toLocaleString('hu-HU') + ' db' +
                            (failure
                                ? ' – HIBA: ' + failure
                                : ' – KÉSZ!');

                        unlock();
                    }

                    move.onclick = () => {
                        if (!stats || !stats.total) return;

                        if (!confirm(
                            stats.total +
                            ' terméket helyeznél a lomtárba. Folytatod?'
                        )) return;

                        process('move', 'Lomtárba helyezve');
                    };

                    empty.onclick = () => {
                        if (!stats || !stats.trash) return;

                        if (!confirm(
                            'FIGYELEM! A terméklomtár teljes tartalma (' +
                            stats.trash +
                            ' db) véglegesen törlődik. Folytatod?'
                        )) return;

                        process('empty', 'Véglegesen törölve');
                    };
                })();
                </script>
            </div>
            <?php
        }
    );
});

add_action('wp_ajax_wcpc_cleanup_products', function () {
    check_ajax_referer('wcpc_cleanup', 'nonce');

    if (
        !current_user_can('manage_woocommerce') ||
        !current_user_can('delete_products') ||
        !current_user_can('delete_others_products') ||
        !current_user_can('delete_published_products')
    ) {
        wp_send_json_error('Nincs megfelelő jogosultság.', 403);
    }

    if (!function_exists('wc_get_product')) {
        wp_send_json_error('A WooCommerce nem aktív.');
    }

    $mode = sanitize_key($_POST['mode'] ?? '');

    // Dry run: kizárólag olvasás.
    if ($mode === 'dry') {
        wp_send_json_success(wcpc_cleanup_stats());
    }

    // Lomtárba helyezés.
    if ($mode === 'move') {

        // Ha a lomtár ki van kapcsolva, nem törlünk semmit.
        if (!defined('EMPTY_TRASH_DAYS') || EMPTY_TRASH_DAYS <= 0) {
            wp_send_json_error(
                'A WordPress lomtár ki van kapcsolva. A művelet leállt.'
            );
        }

        // Drafts are cheap to trash; published products trigger cache purges
        // (page cache, CDN, SEO plugins), so they go in small batches to stay
        // well under CDN timeouts (e.g. Cloudflare's 100 s).
        $ids = wcpc_cleanup_query('draft', false, 50);

        if (empty($ids)) {
            $ids = wcpc_cleanup_query('outofstock', false, 10);
        }

    // Lomtár ürítése.
    } elseif ($mode === 'empty') {
        $ids = wcpc_cleanup_query('trash', false, 10);

    } else {
        wp_send_json_error('Érvénytelen művelet.');
    }

    // Finish the batch even if the browser or CDN gives up waiting.
    ignore_user_abort(true);
    if (function_exists('set_time_limit')) {
        @set_time_limit(300); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
    }

    // Recount product category terms once per batch instead of after every product.
    wp_defer_term_counting(true);

    $changed = 0;
    $error = null;

    foreach ($ids as $id) {
        $id = (int) $id;

        if (
            get_post_type($id) !== 'product' ||
            !current_user_can('delete_post', $id)
        ) {
            $error = 'Nem megfelelő jogosultság vagy terméktípus: ' . $id;
            break;
        }

        $status = get_post_status($id);

        // A magánjellegű termékek védelme.
        if ($status === 'private') {
            continue;
        }

        try {
            if ($mode === 'move') {
                // Ismételt ellenőrzés közvetlenül a művelet előtt.
                $eligible = (
                    $status === 'draft' ||
                    (
                        $status === 'publish' &&
                        get_post_meta(
                            $id, '_stock_status', true
                        ) === 'outofstock'
                    )
                );

                if (!$eligible) {
                    continue;
                }

                $product = wc_get_product($id);

                if (!$product) {
                    $error = 'Nem betölthető termék: ' . $id;
                    break;
                }

                // false = lomtár, nem végleges törlés.
                $product->delete(false);

                if (get_post_status($id) === 'trash') {
                    $changed++;
                } else {
                    $error = 'Nem helyezhető lomtárba: ' . $id;
                    break;
                }

            } elseif ($mode === 'empty') {
                // Csak már lomtárban lévő termék törölhető.
                if ($status !== 'trash') {
                    continue;
                }

                $product = wc_get_product($id);

                if ($product) {
                    $product->delete(true);
                } else {
                    wp_delete_post($id, true);
                }

                if (!get_post($id)) {
                    $changed++;
                } else {
                    $error = 'Nem törölhető termék: ' . $id;
                    break;
                }
            }

        } catch (Throwable $e) {
            $error = 'Termék #' . $id . ': ' . $e->getMessage();
            break;
        }
    }

    wp_defer_term_counting(false);

    // Végtelen ciklus megelőzése.
    if (!empty($ids) && $changed === 0 && !$error) {
        $error = 'Nem történt módosítás az aktuális kötegben.';
    }

    wp_send_json_success([
        'changed' => $changed,
        'done'    => empty($ids),
        'error'   => $error,
    ]);
});
