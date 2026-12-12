<?php
/**
 * E2E fixtures: categories, products and category references (menus, page links, shortcodes,
 * blocks, Elementor data, widgets). Run with: wp eval-file fixtures.php
 */
function e2e_cat( string $name, string $slug, int $parent = 0 ): int {
	$r = wp_insert_term( $name, 'product_cat', [ 'slug' => $slug, 'parent' => $parent ] );
	if ( is_wp_error( $r ) ) {
		return (int) get_term_by( 'slug', sanitize_title( $slug ), 'product_cat' )->term_id;
	}
	return (int) $r['term_id'];
}

function e2e_product( string $name, string $slug, array $cats, string $stock = 'instock', string $status = 'publish' ): int {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_slug( $slug );
	$p->set_regular_price( '1000' );
	$p->set_category_ids( $cats );
	$p->set_stock_status( $stock );
	$p->set_status( $status );
	return (int) $p->save();
}

$butor    = e2e_cat( 'Bútorok', 'butor' );
$fotelek  = e2e_cat( 'Fotelek', 'fotelek', $butor );
$kira     = e2e_cat( 'Kira', 'kira', $fotelek );
$solter   = e2e_cat( 'Solter', 'solter', $fotelek );
$ures1    = e2e_cat( 'Üres 1', 'ures1', $butor );
e2e_cat( 'Üres 1 gyerek', 'ures1-gyerek', $ures1 );
$vazlatos = e2e_cat( 'Vázlatos', 'vazlatos', $butor );
$privat   = e2e_cat( 'Privát', 'privat', $butor );
$szv      = e2e_cat( 'Szülő védett', 'szulo-vedett', $butor );
$gyt      = e2e_cat( 'Gyerek termékkel', 'gyerek-termekkel', $szv );
$stale    = e2e_cat( 'Elavult számláló', 'stale', $butor );
update_term_meta( $stale, 'product_count_product_cat', 5 );
$tomeg    = e2e_cat( 'Tömeg', 'tomeg', $butor );
$menu_cat = e2e_cat( 'Menüben', 'menu-ures', $butor );
$kezi     = e2e_cat( 'Kézzel védett', 'kezi-vedett', $butor );
update_term_meta( $kezi, '_wc_cleanup_protected', 'yes' );
e2e_cat( 'Menü egyedi link', 'link-menu', $butor );
e2e_cat( 'Oldalon linkelt', 'oldal-link', $butor );
$sc       = e2e_cat( 'Shortcode', 'shortcode-ref', $butor );
$blk      = e2e_cat( 'Blokk', 'block-ref', $butor );
e2e_cat( 'Elementor', 'elementor-ref', $butor );
e2e_cat( 'Widget', 'widget-ref', $butor );
$szekek   = e2e_cat( 'Székek', 'szekek', $butor );
$hajl     = e2e_cat( 'Hajlított', 'hajlitott-fa-etkezoszekek', $szekek );
$ulo      = e2e_cat( 'Ülőgarnitúrák', 'ulogarnitura', $butor );
$jazz     = e2e_cat( 'Jazz ¢', 'jazz-¢', $ulo );
$kifuto   = e2e_cat( 'Kifutó', 'kifuto' );
$kifuto_a = e2e_cat( 'Kifutó al', 'kifuto-al', $kifuto );

// References that must protect empty categories.
$menu = wp_create_nav_menu( 'Főmenü' );
wp_update_nav_menu_item( $menu, 0, [ 'menu-item-object-id' => $menu_cat, 'menu-item-object' => 'product_cat', 'menu-item-type' => 'taxonomy', 'menu-item-status' => 'publish' ] );
wp_update_nav_menu_item( $menu, 0, [ 'menu-item-title' => 'Link', 'menu-item-url' => home_url( '/product-category/butor/link-menu/' ), 'menu-item-type' => 'custom', 'menu-item-status' => 'publish' ] );
wp_insert_post(
	[
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Landing',
		'post_content' => '<a href="' . home_url( '/product-category/butor/oldal-link/' ) . '">x</a> [ux_product_categories ids="' . $sc . '"] <!-- wp:woocommerce/product-category {"categories":[' . $blk . ']} /-->',
	]
);
$el_page = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Elementor', 'post_content' => '' ] );
update_post_meta( $el_page, '_elementor_data', wp_slash( '[{"settings":{"link":{"url":"' . str_replace( '/', '\/', home_url( '/product-category/butor/elementor-ref/' ) ) . '"}}}]' ) );
update_option( 'widget_text', [ 2 => [ 'title' => 'W', 'text' => '<a href="/product-category/butor/widget-ref/">w</a>' ], '_multiwidget' => 1 ] );

$ids                 = [];
$ids['kira-a']       = e2e_product( 'Kira A', 'kira-a', [ $kira ] );
$ids['kira-zold']    = e2e_product( 'Kira zöld', 'kira-fotel-zold', [ $kira ] );
$ids['solter-oos']   = e2e_product( 'Solter elfogyott', 'solter-oos', [ $solter ], 'outofstock' );
$ids['vazlat-v']     = e2e_product( 'Vázlat V', 'vazlat-v', [ $vazlatos ], 'instock', 'draft' );
$ids['privat-p']     = e2e_product( 'Privát P', 'privat-p', [ $privat ], 'instock', 'private' );
$ids['gyerek-t']     = e2e_product( 'Gyerek termék', 'gyerek-t', [ $gyt ] );
for ( $i = 1; $i <= 25; $i++ ) {
	$ids[ "tomeg-$i" ] = e2e_product( "Tömeg $i", "tomeg-$i", [ $tomeg ], 'outofstock' );
}
for ( $i = 1; $i <= 3; $i++ ) {
	$ids[ "vazlat-$i" ] = e2e_product( "Vázlat $i", "vazlat-$i", [ $kira ], 'instock', 'draft' );
}
$ids['bo1']          = e2e_product( 'Utánrendelhető 1', 'backorder-1', [ $kira ], 'onbackorder' );
$ids['bo2']          = e2e_product( 'Utánrendelhető 2', 'backorder-2', [ $kira ], 'onbackorder' );
$ids['leon']         = e2e_product( 'Leon', 'leon-forgofotel', [ $fotelek ] );
$ids['tasman']       = e2e_product( 'Tasman', 'tasman-szek', [ $szekek ] );
$ids['bent1']        = e2e_product( 'Bent 1', 'bent-szek-dio-fekete', [ $hajl ], 'outofstock' );
$ids['bent2']        = e2e_product( 'Bent 2', 'bent-szek-dio-bezs', [ $hajl ], 'outofstock' );
$ids['jazz']         = e2e_product( 'Jazz', 'jazz-ivelt-kanape', [ $jazz ] );
$ids['jazz-old']     = e2e_product( 'Jazz régi', 'jazz-regi-kanape', [ $jazz ] );
$ids['kifuto']       = e2e_product( 'Kifutó termék', 'kifuto-termek', [ $kifuto_a ] );
$ids['regi']         = e2e_product( 'Régi kuka', 'regi-kuka', [ $kira ] );

// Trashed BEFORE the redirect registry exists: must be back-filled later.
wc_get_product( $ids['regi'] )->delete( false );

update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
update_option( 'e2e_ids', $ids, false );
echo 'fixtures ok: ' . count( $ids ) . " products\n";
