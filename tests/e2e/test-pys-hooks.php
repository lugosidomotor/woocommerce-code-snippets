<?php
/**
 * E2E test helper for pixelyoursite-purchase-once — loaded as a mu-plugin ONLY inside the disposable test stack.
 *
 * Flag "pys-save": save PixelYourSite's core settings at the end of every front-end request, the way a late
 * settings save by PixelYourSite or another plugin would. A snippet that switched purchase tracking off in memory
 * would have that change stored here; the snippet under test must survive it.
 */
add_action(
	'wp_footer',
	static function () {
		if ( file_exists( WP_CONTENT_DIR . '/e2e-pys-save.flag' ) && function_exists( 'PixelYourSite\PYS' ) ) {
			\PixelYourSite\PYS()->updateOptions( array() );
		}
	},
	99
);
