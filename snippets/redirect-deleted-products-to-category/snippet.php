<?php
/**
 * Snippet Name: Redirect Deleted WooCommerce Products to Their Category (301)
 * Repository:   https://github.com/lugosidomotor/woocommerce-code-snippets
 * Path:         snippets/redirect-deleted-products-to-category/snippet.php
 * License:      GPL-2.0-or-later
 *
 * When the product permalink contains the category path (e.g. `/shop/%product_cat%/`) and a product
 * URL would return a 404 (the product was deleted, trashed or unpublished), this snippet sends a 301
 * redirect to that product's category, or to the closest parent category that still shows products:
 *
 *   /shop/butor/fotelek/kira/kira-fotel-zold/   ->  /product-category/butor/fotelek/kira/
 *   (`kira` has no visible products)            ->  /product-category/butor/fotelek/
 *
 * Conservative by design (no guessing for unknown URLs):
 *   - the WHOLE category path of the URL must exist; only the last segment (the product slug) may be
 *     unknown. Typos in the category path, junk segments, pagination (/shop/page/99/) and bot probes
 *     keep their 404;
 *   - if no category on that path still shows products, the 404 stays (no fallback to the Shop or
 *     home page, which search engines would treat as a soft 404).
 *
 * It runs only on front-end GET/HEAD requests that WordPress has already resolved as 404, after
 * WordPress' own canonical redirect, so live products and all other pages are untouched.
 * Only marketing parameters (utm_*, gclid, fbclid, ...) are carried over to the target; everything
 * else in the query string (e.g. `add-to-cart`) is dropped.
 *
 * Usage: paste into WPCode / Code Snippets (PHP Snippet, front-end / Run Everywhere), activate,
 * and keep it active permanently.
 *
 * Filter: `wc_deleted_product_redirect_target` (string $url, string[] $segments, WP_Term[] $chain)
 * lets you change the target; return an empty string to keep the 404.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'template_redirect',
	static function (): void {
		if ( ! is_404() || ! function_exists( 'wc_get_permalink_structure' ) ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return;
		}

		// Only meaningful when product URLs carry the category path, e.g. "shop/%product_cat%".
		$structure = wc_get_permalink_structure();
		$base      = trim( (string) ( $structure['product_rewrite_slug'] ?? '' ), '/' );
		if ( false === strpos( $base, '%product_cat%' ) ) {
			return;
		}
		$prefix = trim( str_replace( '%product_cat%', '', $base ), '/' );

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : '';
		$path        = trim( (string) wp_parse_url( $request_uri, PHP_URL_PATH ), '/' );

		// Support WordPress installed in a subdirectory.
		$home_path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home_path ) {
			if ( 0 !== strpos( $path . '/', $home_path . '/' ) ) {
				return;
			}
			$path = trim( substr( $path, strlen( $home_path ) ), '/' );
		}

		// The request must live under the product base (e.g. "shop/").
		if ( '' !== $prefix ) {
			if ( 0 !== strpos( $path . '/', $prefix . '/' ) ) {
				return;
			}
			$path = trim( substr( $path, strlen( $prefix ) ), '/' );
		}

		$segments = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
		if ( count( $segments ) < 2 ) {
			return; // Needs at least a category and a product slug.
		}

		// Deepest chain of existing categories that matches the start of the URL, parent by parent.
		$chain  = [];
		$parent = 0;
		foreach ( $segments as $segment ) {
			$term = get_term_by( 'slug', sanitize_title( rawurldecode( $segment ) ), 'product_cat' );
			if ( ! $term instanceof WP_Term || (int) $term->parent !== $parent ) {
				break;
			}
			$chain[] = $term;
			$parent  = (int) $term->term_id;
		}

		// The whole category path must exist; only the last segment (the product slug) may be unknown.
		if ( empty( $chain ) || count( $chain ) < count( $segments ) - 1 ) {
			return;
		}

		// A category is a useful target only if it still shows at least one product in the catalog.
		$has_products = static function ( int $term_id ): bool {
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
		};

		$target = '';
		for ( $i = count( $chain ) - 1; $i >= 0; $i-- ) {
			if ( $has_products( (int) $chain[ $i ]->term_id ) ) {
				$link = get_term_link( $chain[ $i ] );
				if ( ! is_wp_error( $link ) ) {
					$target = $link;
					break;
				}
			}
		}

		// No related category with products: keep the honest 404.
		if ( '' === $target ) {
			return;
		}

		$target = (string) apply_filters( 'wc_deleted_product_redirect_target', $target, $segments, $chain );
		if ( '' === $target ) {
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

		if ( wp_safe_redirect( $target, 301, 'WC Deleted Product Redirect' ) ) {
			// Permanent for search engines; browsers re-check after an hour and shared caches (CDN)
			// do not store it, so a restored product is reachable again quickly.
			header( 'Cache-Control: private, max-age=3600' );
			exit;
		}
	},
	20 // After WordPress' redirect_canonical (priority 10).
);
