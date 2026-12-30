#!/usr/bin/env bash
# manifest.sh — every file SUFI needs to run, and a syntax check.
#
# A file missing from the lists below is a file that silently does not get
# deployed; the two SUFI outages so far came from exactly that. Runs offline and
# is the first step of scripts/test.sh and of the deploy pipeline.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${PHP:-php}"

APP_FILES=(index.php .htaccess README.md CHANGELOG.md LICENSE templates fonts deploy)
SYS_FILES=(sys/bootstrap.php sys/request.php sys/database.php sys/sufi.sql sys/delivery.php)
OPS_FILES=(deliver.php health.php backup.sh restore.sh prune.php backfill.php reclassify.php backfill-boosts.php)

for f in "${APP_FILES[@]}" "${SYS_FILES[@]}"; do
    [[ -e "$ROOT/$f" ]] || { echo "missing $f" >&2; exit 1; }
done
for f in "${OPS_FILES[@]}"; do
    [[ -e "$ROOT/scripts/ops/$f" ]] || { echo "missing scripts/ops/$f" >&2; exit 1; }
done

# Lint every source PHP file; skip .git and runtime-only directories.
find "$ROOT" \
    \( -path "$ROOT/.git" -o -path "$ROOT/sys/logs" -o -path "$ROOT/sys/cache" \
       -o -path "$ROOT/sys/uploads" -o -path "$ROOT/sys/backups" \) -prune \
    -o -name '*.php' -print0 |
    xargs -0 -n1 "$PHP_BIN" -l > /dev/null
for f in "$ROOT"/scripts/ops/*.sh; do bash -n "$f"; done

echo "manifest OK: ${#APP_FILES[@]} app, ${#SYS_FILES[@]} sys, ${#OPS_FILES[@]} ops files"
