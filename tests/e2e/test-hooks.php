<?php
/**
 * E2E test helpers — loaded as a mu-plugin ONLY inside the disposable test stack.
 * Behaviour is switched with flag files in wp-content (no options: the 'query' filter must not recurse).
 */
$e2e_flag = static function ( string $name ): bool {
	return file_exists( WP_CONTENT_DIR . '/e2e-' . $name . '.flag' );
};

// Fault injection by rewriting specific queries into invalid SQL.
add_filter(
	'query',
	static function ( $q ) use ( $e2e_flag ) {
		global $wpdb;
		$table = $wpdb->prefix . 'wc_deleted_product_urls';
		if ( $e2e_flag( 'break-usage' ) && false !== strpos( $q, "p.post_status <> 'auto-draft'" ) ) {
			return $q . ' AND nonexistent_column = 1';
		}
		if ( $e2e_flag( 'break-lookup' ) && false !== strpos( $q, 'SELECT * FROM ' . $table . ' WHERE path_hash' ) ) {
			return str_replace( 'WHERE path_hash', 'WHERE nonexistent_column', $q );
		}
		if ( $e2e_flag( 'break-import' ) && false !== strpos( $q, 'INSERT IGNORE INTO ' . $table ) ) {
			return str_replace( 'INSERT IGNORE INTO', 'INSERT IGNORE INTO_BROKEN', $q );
		}
		if ( $e2e_flag( 'break-write' ) && false !== strpos( $q, 'INSERT INTO ' . $table ) && false !== strpos( $q, "'registry'" ) ) {
			return str_replace( 'INSERT INTO', 'INSERT INTO_BROKEN', $q );
		}
		if ( $e2e_flag( 'break-target' ) && false !== strpos( $q, "meta_key = '_price'" ) && false !== strpos( $q, "post_type = 'product'" ) ) {
			return $q . ' AND nonexistent_column = 1';
		}
		if ( $e2e_flag( 'break-schema' ) && preg_match( '/^\s*(CREATE|ALTER)\s+TABLE\s+`?' . preg_quote( $table, '/' ) . '/i', $q ) ) {
			return 'CREATE TABLE_BROKEN x';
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

// Redirect snippet switches.
add_filter( 'wc_deleted_product_redirect_heuristic', static fn ( $on ) => $e2e_flag( 'heuristic-off' ) ? false : $on );
add_filter( 'wc_deleted_product_redirect_categories', static fn ( $on ) => $e2e_flag( 'category-off' ) ? false : $on );
add_filter( 'wcdpr_stats_sample_rate', static fn () => 1 ); // Deterministic counters in tests.
add_filter( 'wcdpr_stats_prune_rate', static fn () => 1 );
add_filter( 'wcdpr_stats_max_urls', static fn () => 100 );
add_filter( 'wcdpr_import_batch', static fn ( $n ) => $e2e_flag( 'import-small' ) ? 1 : $n );
add_filter( 'pre_delete_post', static fn ( $r ) => $e2e_flag( 'block-delete' ) ? false : $r );

// Slow, observable back-fill batches (to prove resumability and the lock).
add_filter( 'wcdpr_backfill_batch', static fn ( $n ) => $e2e_flag( 'backfill-slow' ) ? 3 : $n );
add_filter( 'wcdpr_backfill_seconds', static fn ( $s ) => $e2e_flag( 'backfill-slow' ) ? 0.5 : $s );
add_action(
	'wcdpr_backfill_before_batch',
	static function () use ( $e2e_flag ) {
		if ( ! $e2e_flag( 'backfill-slow' ) ) {
			return;
		}
		$running = (int) get_option( 'e2e_bf_running', 0 ) + 1;
		update_option( 'e2e_bf_running', $running, false );
		update_option( 'e2e_bf_max', max( $running, (int) get_option( 'e2e_bf_max', 0 ) ), false );
		usleep( 400000 );
	}
);
add_action(
	'wcdpr_backfill_after_batch',
	static function () use ( $e2e_flag ) {
		if ( $e2e_flag( 'backfill-slow' ) ) {
			update_option( 'e2e_bf_running', max( 0, (int) get_option( 'e2e_bf_running', 0 ) - 1 ), false );
		}
	}
);
