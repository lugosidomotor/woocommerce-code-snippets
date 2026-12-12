#!/usr/bin/env bash
# Companion WP-CLI script for: clean-empty-product-categories
#
# Uses the SAME PHP functions as the admin page (wcec_scan, wcec_delete_batch), so both apply
# identical rules: fail-closed on database errors, deepest-first deletion, per-term re-check,
# menu / manual / default-category protection, and the shared server-side lock.
# The snippet must therefore be active in WP-CLI context (WPCode / Code Snippets "Run Everywhere",
# or a mu-plugin).
#
# Usage:
#   bash wp-cli.sh /path/to/wordpress            # Dry-run (default, read-only)
#   bash wp-cli.sh /path/to/wordpress --delete   # DB backup outside the web root, then delete + recount
#
# Environment:
#   BACKUP_DIR  where the pre-delete database dump goes (default: $HOME/wp-backups). Must be outside
#               the WordPress directory, so the dump can never be downloaded over HTTP.
#   WP_CLI      WP-CLI command (default: wp)
#
# Exit codes: 0 = success, 1 = deletion stopped on an error, 2 = setup problem (snippet inactive,
#             unsafe backup location, backup failed, bad arguments).
set -euo pipefail

WP_PATH="${1:-.}"
MODE="${2:---dry-run}"
BACKUP_DIR="${BACKUP_DIR:-$HOME/wp-backups}"
read -r -a WP_CMD <<< "${WP_CLI:-wp}"

wpc() {
  "${WP_CMD[@]}" --path="${WP_PATH}" "$@"
}

case "${MODE}" in
  --dry-run|--delete) ;;
  *) echo "Usage: bash wp-cli.sh /path/to/wordpress [--dry-run|--delete]" >&2; exit 2 ;;
esac

if ! wpc eval 'exit( function_exists( "wcec_scan" ) && function_exists( "wcec_delete_batch" ) ? 0 : 2 );'; then
  echo "ERROR: the clean-empty-product-categories snippet is not active in WP-CLI context." >&2
  exit 2
fi

if [[ "${MODE}" == "--delete" ]]; then
  umask 077
  mkdir -p "${BACKUP_DIR}"
  BACKUP_REAL="$(cd "${BACKUP_DIR}" && pwd -P)"
  WP_REAL="$(wpc eval 'echo rtrim( (string) realpath( ABSPATH ), "/" );')"

  case "${BACKUP_REAL}/" in
    "${WP_REAL}/"*)
      echo "ERROR: BACKUP_DIR (${BACKUP_REAL}) is inside the WordPress directory (${WP_REAL})." >&2
      echo "       A database dump there could be downloadable. Use a directory outside the web root." >&2
      exit 2
      ;;
  esac

  BACKUP="${BACKUP_REAL}/pre-empty-cats-$(date +%Y%m%d-%H%M%S).sql"
  echo "Creating database backup: ${BACKUP}"
  wpc db export "${BACKUP}" >/dev/null
  if [[ ! -s "${BACKUP}" ]]; then
    echo "ERROR: backup file is missing or empty; nothing was deleted." >&2
    exit 2
  fi
  chmod 600 "${BACKUP}"
fi

DELETE_FLAG="0"
if [[ "${MODE}" == "--delete" ]]; then
  DELETE_FLAG="1"
fi

# shellcheck disable=SC2016  # PHP code: the single quotes are intentional.
wpc eval '
$do_delete = ( "'"${DELETE_FLAG}"'" === "1" );

try {
	$scan = wcec_scan();
} catch ( Throwable $e ) {
	fwrite( STDERR, "ERROR: " . $e->getMessage() . "\n" );
	exit( 1 );
}

$s = $scan["stats"];
printf(
	"Categories: %d | deletable: %d | with published products: %d | draft/private only: %d | trash only: %d | menu/manual protected: %d | with protected subcategory: %d | stale meta: %d | default: %d\n\n",
	$s["total"], $s["deletable"], $s["with_products"], $s["draft_only"], $s["trash_only"], $s["protected"], $s["parents"], $s["stale"], $s["default"]
);

foreach ( $scan["deletable"] as $d ) {
	printf( "[%s] #%d\t%s\t%s\n", $do_delete ? "TO DELETE" : "EMPTY", $d["id"], $d["slug"], $d["path"] );
}

if ( ! $do_delete ) {
	echo "\nDry-run only: nothing was changed.\n";
	exit( 0 );
}

$total = 0;
$busy  = 0;
while ( true ) {
	$r = wcec_delete_batch( 25 );

	if ( ! empty( $r["busy"] ) ) {
		if ( ++$busy > 72 ) {
			fwrite( STDERR, "ERROR: another cleanup batch has been running for more than 6 minutes.\n" );
			exit( 1 );
		}
		fwrite( STDERR, "Another cleanup batch is running, waiting 5 s...\n" );
		sleep( 5 );
		continue;
	}

	$busy   = 0;
	$total += (int) $r["changed"];

	if ( $r["error"] ) {
		fwrite( STDERR, "ERROR: " . $r["error"] . "\n" );
		echo "Deleted before the error: {$total}\n";
		exit( 1 );
	}

	if ( $r["done"] ) {
		break;
	}
}

if ( function_exists( "wc_recount_all_terms" ) ) {
	wc_recount_all_terms();
}

echo "\nDeleted empty categories: {$total}\n";
'

if [[ "${MODE}" == "--delete" ]]; then
  wpc cache flush >/dev/null
fi
