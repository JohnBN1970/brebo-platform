#!/usr/bin/env bash
# Installs only the existing password-protected Kozijn Klaar test release.
set -euo pipefail
umask 022
[[ $EUID -eq 0 ]] || { echo 'Run as root.' >&2; exit 1; }
BASE=/srv/brebo/kozijnklaar/test
HOST=test.kozijnthuis.nl
SRC="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
CURRENT="$BASE/current"
RELEASES="$BASE/releases"
FILES=(index.html privacy.html assets/site.css assets/site.js assets/logo.webp assets/bedrijfsgebouw.webp)
[[ -f "$SRC/SHA256SUMS" && -d "$SRC/public" ]]
[[ -d "$RELEASES" && -L "$CURRENT" ]]
[[ "$(realpath "$BASE")" == "$BASE" && "$(realpath "$RELEASES")" == "$RELEASES" ]]
[[ -f /etc/nginx/conf.d/kozijnthuis-test.conf && -f /etc/nginx/kozijnthuis-test.htpasswd ]]
command -v flock >/dev/null
exec 9>"$BASE/.install.lock"
flock -n 9 || { echo 'Another test deployment is active.' >&2; exit 1; }
OLD="$(readlink -f "$CURRENT")"
[[ "$OLD" == "$RELEASES/"* && -d "$OLD/public" ]]
# Expected public inventory: no server code, secrets or additional files.
for f in "${FILES[@]}"; do [[ -f "$SRC/public/$f" && ! -L "$SRC/public/$f" ]]; done
[[ ! -L "$SRC/public" && ! -L "$SRC/public/assets" ]]
[[ "$(find "$SRC/public" -type f | wc -l)" -eq ${#FILES[@]} ]]
[[ -z "$(find "$SRC/public" -type l -print -quit)" ]]
( cd "$SRC" && sha256sum --strict -c SHA256SUMS )
ID="v1-$(sha256sum "$SRC/SHA256SUMS" | cut -c1-12)"
DEST="$RELEASES/$ID"
[[ ! -e "$DEST" && ! -L "$DEST" ]] || { echo "Release $ID already exists; no changes made."; exit 1; }
# Preflight the existing Nginx config and protection before changing the symlink.
nginx -t
check_auth() {
    local code
    code="$(curl --noproxy '*' -sS --max-time 10 --resolve "$HOST:443:127.0.0.1" -o /dev/null -w '%{http_code}' "https://$HOST/")"
    [[ "$code" == 401 ]]
}
check_auth || { echo 'Existing HTTPS authentication not confirmed; no changes made.' >&2; exit 1; }
STAGE="$(mktemp -d "$RELEASES/.staging-kozijnklaar.XXXXXXXX")"
SWAP="$(mktemp -d "$BASE/.switch-kozijnklaar.XXXXXXXX")"
SWITCHED=0
SUCCESS=0
cleanup() {
    rc=$?
    trap - EXIT
    if [[ "$SWITCHED" == 1 && "$SUCCESS" == 0 ]]; then
        ln -s "$OLD" "$SWAP/rollback"
        mv -Tf "$SWAP/rollback" "$CURRENT"
        echo 'TEST_RELEASE_ROLLED_BACK=YES' >&2
    fi
    rm -rf -- "$STAGE" "$SWAP"
    exit "$rc"
}
trap cleanup EXIT
install -d -m 0755 "$STAGE/public/assets"
for f in "${FILES[@]}"; do install -m 0644 "$SRC/public/$f" "$STAGE/public/$f"; done
install -m 0644 "$SRC/SHA256SUMS" "$STAGE/SHA256SUMS"
( cd "$STAGE" && sha256sum --strict -c SHA256SUMS )
chmod 0755 "$STAGE" "$STAGE/public" "$STAGE/public/assets"
mv -T "$STAGE" "$DEST"
# Switch only the test release. No DNS, Nginx, PHP, Office or production changes.
ln -s "$DEST" "$SWAP/current"
SWITCHED=1
mv -Tf "$SWAP/current" "$CURRENT"
# Validate the actual served content through the pre-existing local-only test listener.
for f in "${FILES[@]}"; do
    expected="$(sha256sum "$DEST/public/$f" | cut -d' ' -f1)"
    actual="$(curl --noproxy '*' -fsS --max-time 10 -H 'Host: test.kozijnklaar.nl' "http://127.0.0.1:18084/$f" | sha256sum | cut -d' ' -f1)"
    [[ "$expected" == "$actual" ]]
done
check_auth
SUCCESS=1
printf 'KOZIJNKLAAR_TEST_RELEASE=%s\nSOURCE_AND_HTTP_ASSETS=PASS\nHTTPS_AUTHENTICATION=PASS\nPRODUCTION_UNCHANGED=YES\nPREVIOUS_RELEASE=%s\n' "$ID" "$OLD"
