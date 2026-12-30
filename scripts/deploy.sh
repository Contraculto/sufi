#!/usr/bin/env bash
# SUFI deploy script — standalone rsync over SSH, no devkit or Composer needed.
#
#   ./scripts/deploy.sh --check                         offline manifest + syntax check
#   DEPLOY_HOST=example.com ./scripts/deploy.sh --dry-run  preview rsync changes only
#   DEPLOY_HOST=example.com ./scripts/deploy.sh          test, back up, upload, verify
#   ./scripts/deploy.sh --quick                         skip local tests (hotfix)
#
# Environment variables:
#   DEPLOY_HOST      server hostname (required unless --check)
#   DEPLOY_USER      SSH user with write access to REMOTE_DIR and /etc/cron.d (default: root)
#   REMOTE_DIR       remote directory containing SUFI index.php (default: /var/www/html/sufi)
#   WWW_USER         PHP-FPM user for health check and cron (default: www-data)
#   SUFI_BASE_URL    public base URL for HTTP smoke checks (default: https://$DEPLOY_HOST)
#   INSTALL_CRON     write /etc/cron.d/sufi (default: 1; set 0 to manage cron yourself)
#   SKIP_HTTP_SMOKE  set 1 to skip HTTP curl checks and run only scripts/ops/health.php
#   PHP              PHP CLI binary (default: php)
#
# Never uploaded, modified or deleted on the server:
#   sys/config.php, sys/*.pem, sys/sufi.sqlite*, sys/logs/, sys/cache/,
#   sys/uploads/, sys/backups/
# Before uploading, existing code is copied to a fresh mktemp -d directory on
# the server OUTSIDE REMOTE_DIR, so backups are neither downloadable web files
# nor deleted by rsync. The rollback command is printed at the end.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_BIN="${PHP:-php}"
DRY=0
QUICK=0
CHECK=0

for arg in "$@"; do
    case "$arg" in
        --check)   CHECK=1 ;;
        --dry-run) DRY=1 ;;
        --quick)   QUICK=1 ;;
        -h|--help) sed -n '2,30p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "usage: $0 [--check] [--dry-run] [--quick]" >&2; exit 2 ;;
    esac
done

SYS_FILES=(sys/bootstrap.php sys/request.php sys/database.php sys/sufi.sql sys/delivery.php)
OPS_FILES=(deliver.php health.php backup.sh restore.sh prune.php backfill.php reclassify.php backfill-boosts.php)

log() { printf '[deploy] %s\n' "$*"; }
die() { printf '[deploy] ERROR: %s\n' "$*" >&2; exit 1; }

"$ROOT/scripts/manifest.sh"
if [[ $CHECK -eq 1 ]]; then
    exit 0
fi

: "${DEPLOY_HOST:?DEPLOY_HOST is required, e.g. DEPLOY_HOST=example.com ./scripts/deploy.sh}"
DEPLOY_USER="${DEPLOY_USER:-root}"
REMOTE_DIR="${REMOTE_DIR:-${SUFI_REMOTE_DIR:-/var/www/html/sufi}}"
WWW_USER="${WWW_USER:-www-data}"
SUFI_BASE_URL="${SUFI_BASE_URL:-https://$DEPLOY_HOST}"
SUFI_BASE_URL="${SUFI_BASE_URL%/}"
INSTALL_CRON="${INSTALL_CRON:-1}"
SKIP_HTTP_SMOKE="${SKIP_HTTP_SMOKE:-0}"

q() { printf '%q' "$1"; }
REMOTE_Q="$(q "$REMOTE_DIR")"
DEST="${DEPLOY_USER}@${DEPLOY_HOST}"
SSH=(ssh -o BatchMode=yes "$DEST")
RSYNC_SSH="ssh -o BatchMode=yes"

if [[ $DRY -eq 1 ]]; then
    log "dry-run rsync preview to $DEST:$REMOTE_DIR (nothing uploaded or changed remotely)"
    "${SSH[@]}" "test -d $REMOTE_Q" || die "remote dir $REMOTE_DIR does not exist on $DEST"
    for d in templates fonts deploy; do
        rsync -an --delete -e "$RSYNC_SSH" "$ROOT/$d/" "$DEST:$REMOTE_DIR/$d/" >/dev/null
    done
    rel_files=(index.php .htaccess README.md CHANGELOG.md LICENSE "${SYS_FILES[@]}")
    for f in "${OPS_FILES[@]}"; do rel_files+=("scripts/ops/$f"); done
    rsync -anR -e "$RSYNC_SSH" "${rel_files[@]}" "$ROOT/" "$DEST:$REMOTE_DIR/" >/dev/null
    log "dry-run OK: reviewed ${#rel_files[@]} files plus templates/, fonts/, deploy/"
    exit 0
fi

if [[ $QUICK -eq 0 ]]; then
    log "running tests"
    "$ROOT/scripts/test.sh" || die "tests failed (or --quick for an emergency hotfix)"
fi

log "checking remote layout at $DEST:$REMOTE_DIR"
"${SSH[@]}" "mkdir -p $REMOTE_Q/sys $REMOTE_Q/scripts/ops" || die "cannot create/write $REMOTE_DIR on $DEST"
if ! "${SSH[@]}" "test -f $REMOTE_Q/sys/config.php"; then
    die "missing $REMOTE_DIR/sys/config.php on server. Copy sys/config.example.php there, edit it and run again."
fi

log "backing up current remote code outside the webroot"
backup_dir="$("${SSH[@]}" "mktemp -d /tmp/sufi-backup-XXXXXXXX")" || die "could not create backup dir on server"
[[ "$backup_dir" == /tmp/sufi-backup-* ]] || die "unexpected backup dir from server: $backup_dir"
backup_q="$(q "$backup_dir")"
"${SSH[@]}" "mkdir -p $backup_q/sys && \
    { [ ! -f $REMOTE_Q/index.php ] || cp -a $REMOTE_Q/index.php $backup_q/; } && \
    { [ ! -d $REMOTE_Q/templates ] || cp -a $REMOTE_Q/templates $backup_q/; } && \
    for f in bootstrap.php request.php database.php sufi.sql delivery.php; do \
        if [ -f $REMOTE_Q/sys/\$f ]; then cp -a $REMOTE_Q/sys/\$f $backup_q/sys/; fi; \
    done" || die "remote backup failed; nothing uploaded"

log "uploading application files"
for d in templates fonts deploy; do
    rsync -a --delete -e "$RSYNC_SSH" "$ROOT/$d/" "$DEST:$REMOTE_DIR/$d/" || die "rsync failed for $d"
done
rel_files=(index.php .htaccess README.md CHANGELOG.md LICENSE "${SYS_FILES[@]}")
for f in "${OPS_FILES[@]}"; do rel_files+=("scripts/ops/$f"); done
rsync -aR -e "$RSYNC_SSH" "${rel_files[@]}" "$ROOT/" "$DEST:$REMOTE_DIR/" || die "rsync failed"

log "linting on the server"
remote_lint="php -l $REMOTE_Q/index.php > /dev/null"
for f in "${SYS_FILES[@]}"; do
    case "$f" in *.php) remote_lint+=" && php -l $REMOTE_Q/$f > /dev/null" ;; esac
done
for f in "${OPS_FILES[@]}"; do
    case "$f" in
        *.php) remote_lint+=" && php -l $REMOTE_Q/scripts/ops/$f > /dev/null" ;;
        *.sh)  remote_lint+=" && bash -n $REMOTE_Q/scripts/ops/$f" ;;
    esac
done
"${SSH[@]}" "$remote_lint" || die "syntax error or missing file on server after upload"

if [[ $INSTALL_CRON == 1 ]]; then
    log "installing cron jobs in /etc/cron.d/sufi"
    {
        echo "# SUFI: health, deliveries, daily backup and inbox pruning"
        echo "*/15 * * * * $WWW_USER php $REMOTE_DIR/scripts/ops/health.php >/dev/null 2>&1"
        echo "* * * * * $WWW_USER php $REMOTE_DIR/scripts/ops/deliver.php >/dev/null 2>&1"
        echo "17 4 * * * $WWW_USER bash $REMOTE_DIR/scripts/ops/backup.sh >/dev/null 2>&1"
        echo "27 4 * * * $WWW_USER php $REMOTE_DIR/scripts/ops/prune.php >/dev/null 2>&1"
    } | "${SSH[@]}" "cat > /etc/cron.d/sufi && chmod 644 /etc/cron.d/sufi" \
        || die "could not write /etc/cron.d/sufi (set INSTALL_CRON=0 to manage cron yourself)"
fi

log "server health check"
"${SSH[@]}" "cd $REMOTE_Q && (sudo -n -H -u $(q "$WWW_USER") php scripts/ops/health.php 2>/dev/null || php scripts/ops/health.php)" \
    || die "server health check failed"

if [[ $SKIP_HTTP_SMOKE != 1 ]]; then
    log "HTTP smoke checks against $SUFI_BASE_URL"
    curl -fsS -o /dev/null -H 'Accept: application/activity+json' "$SUFI_BASE_URL/ap/actor" \
        || die "GET $SUFI_BASE_URL/ap/actor failed (set SUFI_BASE_URL to your instance URL, or SKIP_HTTP_SMOKE=1)"
    curl -fsS -o /dev/null "$SUFI_BASE_URL/.well-known/webfinger" \
        || die "GET $SUFI_BASE_URL/.well-known/webfinger failed"
    log "HTTP smoke checks OK"
fi

log "deployed SUFI to $DEST:$REMOTE_DIR (code backup: $backup_dir)"
printf 'rollback on server: cp -a %s/index.php %s/ && cp -a %s/sys/. %s/sys/ && cp -a %s/templates/. %s/templates/\n' \
    "$backup_q" "$REMOTE_Q" "$backup_q" "$REMOTE_Q" "$backup_q" "$REMOTE_Q"
