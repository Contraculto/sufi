#!/usr/bin/env bash
# SUFI test suite. Needs PHP, OpenSSL, PHPStan, PHPCS and Bash — no project
# Composer tree, no curl, no network.
#
#   ./scripts/test.sh
#
# tests/run.php is SUFI's own PHP harness for a single-file PHP app with no
# Composer or PHPUnit tree, so the harness counts its own assertions as
# `checks:`.
#
# It builds two throwaway instances in a temp dir (one at the domain root, one
# under /sufi), starts a fake remote server, runs tests/run.php against them and
# deletes everything afterwards. Nothing touches your real sys/ directory.
#
# The gate writes no test files in the project tree.
# 0 = ran and passed · 1 = failed · 2 = could not run.

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
php="${PHP:-php}"
port="${SUFI_TEST_PORT:-8191}"
port_prefix=$((port + 1))
port_remote=$((port + 2))
sandbox="$(mktemp -d)"
pids=()

cleanup() {
    for pid in "${pids[@]:-}"; do
        kill "$pid" 2>/dev/null || true
    done
    if [ "${SUFI_TEST_KEEP:-}" = "1" ]; then
        echo "sandbox kept at $sandbox"
    else
        rm -rf "$sandbox"
    fi
}
trap cleanup EXIT

step() { printf 'step: %s\n' "$*"; }
unverified() {
    printf '%s\n' "$*" >&2
    echo "gate: unverified"
    exit 2
}

command -v "$php" >/dev/null 2>&1 ||
    unverified "$php: not installed on this workstation (PHP 8.4+; the gate needs php CLI only)"
command -v openssl >/dev/null 2>&1 ||
    unverified "openssl: not installed on this workstation (the sandbox generates its own RSA key)"
command -v phpstan >/dev/null 2>&1 ||
    unverified "phpstan: not installed on this workstation (install PHPStan 2.x with: composer global require phpstan/phpstan, then symlink ~/.composer/vendor/bin/phpstan into ~/.local/bin)"
command -v phpcs >/dev/null 2>&1 ||
    unverified "phpcs: not installed on this workstation (install PHP_CodeSniffer 4.x with: composer global require squizlabs/php_codesniffer, then symlink ~/.composer/vendor/bin/phpcs into ~/.local/bin)"

step 'php lint'
# Every source PHP file (including tests/ and a local sys/config.php) must
# parse; .git and runtime-only directories are skipped.
find "$root" \
    \( -path "$root/.git" -o -path "$root/sys/logs" -o -path "$root/sys/cache" \
       -o -path "$root/sys/uploads" -o -path "$root/sys/backups" \) -prune \
    -o -name '*.php' -print0 |
    xargs -0 -n1 "$php" -l > /dev/null
echo '  ok'

step 'phpstan'
# Level 0 over the application sources: sys/ (including a local config.php),
# templates/, scripts/ and the router. tests/ stays out: its scanner fixtures
# call namespaced functions from index.php without loading it.
if ! (cd "$root" && phpstan analyse --no-progress --level=0 --memory-limit=512M sys templates scripts index.php); then
    echo 'gate: failed'
    exit 1
fi
echo '  ok'

step 'phpcs'
# PSR-12 with -n (long-line warnings only) over source and test PHP files.
# Uses find rather than git ls-files so unpacked release archives work too,
# and skips instance sys/config.php which belongs to the site owner.
files=()
while IFS= read -r -d '' f; do
    files+=("$f")
done < <(cd "$root" && find index.php sys templates scripts tests -type f -name '*.php' \
    ! -name 'config.php' ! -path 'sys/logs/*' ! -path 'sys/cache/*' ! -path 'sys/uploads/*' ! -path 'sys/backups/*' -print0)
if ! (cd "$root" && phpcs -n --standard=PSR12 "${files[@]}"); then
    echo 'gate: failed'
    exit 1
fi
echo '  ok'

# make_instance <dir> <base_path> <port> <allow_private_fetch> [password]
make_instance() {
    local dir="$1" base="$2" inst_port="$3" allow_private="$4" pass="${5:-testpass}"

    mkdir -p "$dir"
    tar -C "$root" \
        --exclude=.git --exclude='sys/*.sqlite' --exclude='sys/*.pem' --exclude='sys/logs' \
        -cf - . | tar -C "$dir" -xf -

    # A checkout has no config.php (gitignored): every instance starts from the
    # example and the overrides below win because bootstrap.php uses ??=.
    cp "$dir/sys/config.example.php" "$dir/sys/config.php"

    openssl genrsa -out "$dir/sys/private.pem" 2048 2>/dev/null
    openssl rsa -in "$dir/sys/private.pem" -pubout -out "$dir/sys/public.pem" 2>/dev/null

    cat >> "$dir/sys/config.php" <<PHP

// ── test overrides ───────────────────────────────────────────────────────────
\$server        = '127.0.0.1:$inst_port';
\$username      = 'alice';
\$password      = '$pass';
\$base_path     = '$base';
\$cookie_secure = false;
\$base_url      = 'http://127.0.0.1:$inst_port$base/';
\$actor_name    = 'Alice';
\$remote_scheme = 'http';
\$allow_private_fetch = $allow_private;
\$outbox_page_size = 2;
\$collection_page_size = 2;
PHP
}

step 'deploy manifest'
"$root/scripts/manifest.sh" > /dev/null
echo '  ok'

step 'building sandbox'
make_instance "$sandbox/root" '' "$port" true
# The prefixed instance uses a bcrypt hash to exercise password_verify().
hash=$("$php" -r 'echo password_hash("testpass", PASSWORD_DEFAULT);')
make_instance "$sandbox/prefix" '/sufi' "$port_prefix" false "$hash"
cat >> "$sandbox/prefix/sys/config.php" <<PHP

\$panel_url = 'http://127.0.0.1:$port_prefix/sufi/sufi/panel/';
PHP
openssl genrsa -out "$sandbox/remote.pem" 2048 2>/dev/null
export SUFI_REMOTE_KEY="$sandbox/remote.pem"
export SUFI_REMOTE_LOG="$sandbox/remote-inbox.log"
: > "$SUFI_REMOTE_LOG"
echo '  ok'

step 'starting servers'
cov_dir="$sandbox/cov"
mkdir -p "$cov_dir"
cat > "$sandbox/cov-hook.php" <<'PHP'
<?php
if (function_exists('pcov\\start')) {
    pcov\start();
    register_shutdown_function(static function (): void {
        if (function_exists('pcov\\stop')) {
            pcov\stop();
        }
        $dir = getenv('SUFI_COV_DIR');
        if ($dir === false || $dir === '') {
            return;
        }
        $root = (string) getenv('SUFI_COV_ROOT');
        $data = [];
        foreach (pcov\collect() as $path => $lines) {
            $key = (string) $path;
            if ($root !== '' && str_starts_with($key, $root . '/')) {
                $key = substr($key, strlen($root) + 1);
            }
            $data[$key] = $lines;
        }
        $name = 'req-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.ser';
        @file_put_contents($dir . '/' . $name, serialize($data));
    });
}
PHP
cov_root=()
cov_prefix=()
if grep -qi '^pcov$' <<< "$("$php" -m)"; then
    cov_root=(-d pcov.enabled=1 -d "pcov.directory=$sandbox/root" -d "auto_prepend_file=$sandbox/cov-hook.php")
    cov_prefix=(-d pcov.enabled=1 -d "pcov.directory=$sandbox/prefix" -d "auto_prepend_file=$sandbox/cov-hook.php")
fi
SUFI_COV_DIR="$cov_dir" SUFI_COV_ROOT="$sandbox/root" "$php" "${cov_root[@]}" -S "127.0.0.1:$port"        "$sandbox/root/index.php"  > "$sandbox/root.log"   2>&1 & pids+=($!)
SUFI_COV_DIR="$cov_dir" SUFI_COV_ROOT="$sandbox/prefix" "$php" "${cov_prefix[@]}" -S "127.0.0.1:$port_prefix" "$sandbox/prefix/index.php" > "$sandbox/prefix.log" 2>&1 & pids+=($!)
"$php" -S "127.0.0.1:$port_remote" "$root/tests/remote.php"    > "$sandbox/remote.log" 2>&1 & pids+=($!)

for _ in $(seq 1 50); do
    "$php" -r 'exit(@file_get_contents($argv[1]) ? 0 : 1);' "http://127.0.0.1:$port/ap/actor" && break
    sleep 0.1
done
echo '  ok'

export SUFI_URL="http://127.0.0.1:$port"
export SUFI_PREFIX_URL="http://127.0.0.1:$port_prefix"
export SUFI_REMOTE_URL="http://127.0.0.1:$port_remote"
export SUFI_DB="$sandbox/root/sys/sufi.sqlite"
export SUFI_PREFIX_DB="$sandbox/prefix/sys/sufi.sqlite"
export SUFI_PREFIX_KEY="$sandbox/prefix/sys/private.pem"

step 'running tests'
resultado="$(mktemp)"
trap 'rm -f "$resultado"; cleanup' EXIT
set +e
"$php" "$root/tests/run.php" 2>&1 | tee "$resultado"
codigo=${PIPESTATUS[0]}
set -e

# run.php already counts: "<n> checks passed" or "<n> of <n> checks failed".
pasados=$(grep -oE '[0-9]+ checks passed' "$resultado" | grep -oE '^[0-9]+' || true)
fallidos=$(grep -oE '^[0-9]+ of [0-9]+ checks failed' "$resultado" | grep -oE '^[0-9]+' || true)
if [[ -z "$pasados" && -n "$fallidos" ]]; then
    total=$(grep -oE '^[0-9]+ of [0-9]+' "$resultado" | grep -oE '[0-9]+$' || true)
    pasados=$((total - fallidos))
fi
coverage_line="$("$php" "$root/tests/coverage.php" "$cov_dir")"
[[ -n "$coverage_line" ]] && printf '%s\n' "$coverage_line"
printf 'checks: %s passed, %s failed\n' "${pasados:-0}" "${fallidos:-0}"

if [[ "$codigo" -ne 0 ]]; then
    echo
    echo '--- instance log ---'
    tail -n 20 "$sandbox/root.log" || true
    echo '--- prefix log ---'
    tail -n 20 "$sandbox/prefix.log" || true
    echo "gate: failed"
    exit 1
fi
echo "gate: ok"
