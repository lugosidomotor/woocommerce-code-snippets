<?php
/**
 * E2E test doubles — loaded as a mu-plugin ONLY inside the disposable test stack.
 *
 * Stand-ins for the page-cache purges of WP Rocket (the rocket_clean_post() function on delete_post and
 * clean_post_cache) and the Cloudflare plugin (CF\WordPress\Hooks::purgeCacheByRelevantURLs on deleted_post),
 * registered the same way the real plugins do. Every call is logged to the e2e_purges option while the
 * wp-content/e2e-record-purges.flag file exists.
 */

namespace CF\WordPress {
	class Hooks {
		public function purgeCacheByRelevantURLs( $post_id ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- mirrors the real plugin
			\e2e_record_purge( 'cf', $post_id );
		}
	}
}

namespace {
	function e2e_record_purge( string $who, $post_id ): void {
		if ( ! file_exists( WP_CONTENT_DIR . '/e2e-record-purges.flag' ) ) {
			return;
		}
		$log   = (array) get_option( 'e2e_purges', [] );
		$log[] = $who . ':' . (int) $post_id;
		update_option( 'e2e_purges', $log, false );
	}

	if ( ! function_exists( 'rocket_clean_post' ) ) {
		function rocket_clean_post( $post_id ) {
			e2e_record_purge( 'rocket', $post_id );
			return true;
		}
		add_action( 'delete_post', 'rocket_clean_post' );
		add_action( 'clean_post_cache', 'rocket_clean_post' );
	}

	add_action( 'deleted_post', [ new \CF\WordPress\Hooks(), 'purgeCacheByRelevantURLs' ], PHP_INT_MAX );
}
