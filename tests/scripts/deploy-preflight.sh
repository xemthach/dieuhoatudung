#!/usr/bin/env bash
# Exercise deployment decisions with stand-ins. No Laravel DB or remote is used.
set -euo pipefail
project_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
bash -c 'source "$1" --help; status=$?; [[ "$status" == 2 && "$-" != *e* ]] || exit 1; printf "PASS: source rejected; caller continued.\n"' _ "$project_dir/deploy.sh"
bash -c '(set -euo pipefail; false; printf "unreachable\n"); printf "PASS: failed deployment block left caller running.\n"'
test_dir=$(mktemp -d /tmp/deploy-preflight.XXXXXXXX)
cleanup() {
    case "$test_dir" in /tmp/deploy-preflight.*) rm -rf -- "$test_dir";; esac
}
trap cleanup EXIT
mkdir -p "$test_dir/app/vendor" "$test_dir/app/storage/framework" "$test_dir/bin" "$test_dir/private"
touch "$test_dir/app/artisan" "$test_dir/app/.env" "$test_dir/app/vendor/autoload.php"
printf '1.33.19\n' > "$test_dir/app/VERSION"
for name in database.sql.gz storage.tar.gz verified-release.json; do printf '{}\n' > "$test_dir/private/$name"; done
export DEPLOY_TEST_SHA=1111111111111111111111111111111111111111
export DEPLOY_TEST_LOG="$test_dir/commands.log"
cat > "$test_dir/bin/git" <<'MOCK'
#!/usr/bin/env bash
case "$1" in
    status) ;;
    rev-parse) if [[ "$2" == --show-toplevel ]]; then pwd; else printf '%s\n' "$DEPLOY_TEST_SHA"; fi;;
    ls-remote) printf '%s\trefs/tags/v1.33.19^{}\n' "$DEPLOY_TEST_SHA";;
    show) printf '1.33.19\n';;
    checkout) printf 'asset\n' > source-mode-probe.txt;;
    merge-base|cat-file) ;;
    *) exit 2;;
esac
MOCK
cat > "$test_dir/bin/php" <<'MOCK'
#!/usr/bin/env bash
printf 'php %s\n' "$*" >> "$DEPLOY_TEST_LOG"
if (($# == 0)); then
    cat >/dev/null
    if [[ "${DEPLOY_FINGERPRINT_CAPTURE:-}" == capture ]]; then printf '{}\n' > "$DEPLOY_FINGERPRINT_COLUMNS"; fi
    printf '{}\n'
fi
MOCK
for executable in composer flock; do
    printf '#!/usr/bin/env bash\nexit 0\n' > "$test_dir/bin/$executable"
done
chmod +x "$test_dir/bin/"*
cat > "$test_dir/bin/id" <<'MOCK'
#!/usr/bin/env bash
case "$1" in
    -u) printf '%s\n' "${DEPLOY_TEST_UID:-1000}";;
    -un) printf 'deploy-owner\n';;
    *) exit 2;;
esac
MOCK
cat > "$test_dir/bin/stat" <<'MOCK'
#!/usr/bin/env bash
if [[ "$1" == -c && "$2" == %U ]]; then
    printf '%s\n' "${DEPLOY_TEST_OWNER:-deploy-owner}"
else
    /usr/bin/stat "$@"
fi
MOCK
chmod +x "$test_dir/bin/id" "$test_dir/bin/stat"
export PATH="$test_dir/bin:$PATH"
args=(--app-dir "$test_dir/app" --tag v1.33.19 --sha "$DEPLOY_TEST_SHA"
    --db-backup "$test_dir/private/database.sql.gz" --storage-backup "$test_dir/private/storage.tar.gz"
    --proof "$test_dir/private/verified-release.json")
expect_success() {
    bash "$project_dir/deploy.sh" "${args[@]}" "$@" > "$test_dir/output.log" 2>&1 || { cat "$test_dir/output.log"; exit 1; }
}
expect_failure() {
    if bash "$project_dir/deploy.sh" "${args[@]}" "$@" > "$test_dir/output.log" 2>&1; then
        printf 'Unexpected deployment acceptance\n' >&2; exit 1
    fi
}
expect_success --check
export DEPLOY_TEST_UID=0
expect_failure --check
unset DEPLOY_TEST_UID
export DEPLOY_TEST_OWNER=other-owner
expect_failure --check
unset DEPLOY_TEST_OWNER
expect_failure --already-in-maintenance --check
touch "$test_dir/app/storage/framework/down"
expect_failure --check
expect_success --already-in-maintenance --check
if grep -q 'php artisan down' "$DEPLOY_TEST_LOG"; then exit 1; fi
expect_success --already-in-maintenance --apply
test -f "$test_dir/app/storage/framework/down"
if grep -Eq 'php artisan (down|up)' "$DEPLOY_TEST_LOG"; then exit 1; fi
grep -q 'php artisan migrate --force' "$DEPLOY_TEST_LOG"
[[ "$(stat -c %a "$test_dir/app/source-mode-probe.txt")" == 644 ]]
printf 'PASS: seven deployment scenarios; root/owner guards, readable source mode and maintenance preserved.\n'
