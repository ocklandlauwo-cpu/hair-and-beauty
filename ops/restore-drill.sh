#!/usr/bin/env bash
# Backup and restore drill (SRS 7: backup restoration testing; RTO 4 hours).
#
#   ops/restore-drill.sh backup <source-url> <out-dir>
#       pg_dump (custom format) of the source, plus a manifest: exact row counts of every public
#       table, the migrations and the row-level-security counts. Prints the two file names.
#
#   ops/restore-drill.sh verify <dump-file> <manifest-file> <empty-target-url>
#       Restores the dump into the (empty) target database, builds the same manifest from it,
#       compares, and prints the time the restore took. Exit 0 only when everything matches.
#
# Use a role that sees every business's rows (owner or superuser): row-level security would
# otherwise hide rows from the counts. Never point the target at the live database.
set -euo pipefail

PGBIN="${PGBIN:-}"
run() { "${PGBIN:+$PGBIN/}$1" "${@:2}"; }

manifest() {
  local url="$1"
  run psql "$url" -X -At -v ON_ERROR_STOP=1 -c "
    SELECT 'table ' || table_name || ' ' ||
           (xpath('/row/c/text()', query_to_xml(format('SELECT count(*) AS c FROM %I.%I', table_schema, table_name), false, true, '')))[1]::text
    FROM information_schema.tables
    WHERE table_schema = 'public' AND table_type = 'BASE TABLE'
    ORDER BY table_name;"
  run psql "$url" -X -At -v ON_ERROR_STOP=1 -c "
    SELECT 'migrations ' || count(*) || ' last ' || coalesce(max(migration), '-') FROM migrations;
    SELECT 'rls_tables ' || count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
      WHERE n.nspname = 'public' AND c.relkind = 'r' AND c.relrowsecurity AND c.relforcerowsecurity;
    SELECT 'policies ' || count(*) FROM pg_policies WHERE schemaname = 'public';
    SELECT 'views ' || count(*) FROM pg_views WHERE schemaname = 'public';
    SELECT 'triggers ' || count(*) FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace
      WHERE n.nspname = 'public' AND NOT t.tgisinternal;"
}

case "${1:-}" in
  backup)
    src="$2"; out="$3"
    mkdir -p "$out"
    stamp="$(date +%Y-%m-%d_%H%M%S)"
    dump="$out/backup_$stamp.dump"
    man="$out/backup_$stamp.manifest"
    # Counts right before the dump; on a busy live database a few rows may land in between.
    manifest "$src" > "$man"
    run pg_dump -Fc -d "$src" -f "$dump"
    echo "dump:     $dump ($(du -h "$dump" | cut -f1))"
    echo "manifest: $man ($(grep -c '^table ' "$man") tables)"
    ;;
  verify)
    dump="$2"; man="$3"; target="$4"
    existing="$(run psql "$target" -X -At -c "SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public'")"
    if [ "$existing" != "0" ]; then
      echo "STOP: the target database is not empty ($existing tables). Restore only into a new, empty database." >&2
      exit 2
    fi
    start=$(date +%s)
    run pg_restore -d "$target" --exit-on-error -j 4 "$dump"
    secs=$(( $(date +%s) - start ))
    restored="$(mktemp)"
    manifest "$target" > "$restored"
    if diff -u "$man" "$restored"; then
      echo "OK: restored in ${secs}s; $(grep -c '^table ' "$restored") tables, every row count, migration, security policy, view and trigger matches."
      rm -f "$restored"
    else
      echo "MISMATCH: the restore differs from the manifest (see the diff above). Restored in ${secs}s." >&2
      rm -f "$restored"
      exit 1
    fi
    ;;
  *)
    sed -n '2,15p' "$0"
    exit 64
    ;;
esac
