<?php
/**
 * E2E test helpers — loaded as a mu-plugin ONLY inside the disposable test stack.
 * Behaviour is switched with flag files in wp-content (no options: the 'query' filter must not recurse).
 */
$e2e_flag = static function ( string $name ): bool {
	return file_exists( WP_CONTENT_DIR . '/e2e-' . $name . '.flag' );
};

// Break the per-category usage query to prove fail-closed behaviour.
add_filter(
	'query',
	static function ( $q ) use ( $e2e_flag ) {
		if ( false !== strpos( $q, "p.post_status <> 'auto-draft'" ) && $e2e_flag( 'break-usage' ) ) {
			return $q . ' AND nonexistent_column = 1';
		}
		return $q;
	}
);

// Slow product trashing + a 1-second batch budget, to prove the time limit per request.
add_filter( 'wcpc_batch_seconds', static fn ( $s ) => $e2e_flag( 'slow' ) ? 1 : $s );
add_action(
	'wp_trash_post',
	static function () use ( $e2e_flag ) {
		if ( $e2e_flag( 'slow' ) ) {
			usleep( 500000 );
		}
	}
);

// Opt-in heuristic of the redirect snippet.
add_filter( 'wc_deleted_product_redirect_heuristic', static fn ( $on ) => $e2e_flag( 'heuristic' ) ? true : $on );
