#!/usr/bin/env bash
# Run only a SHA-pinned, hash-verified copy on the test VPS as root.
# No GitHub token is read, no SSH/firewall/Nginx/Office changes are made.
set -Eeuo pipefail
umask 077
die() { printf 'KOZIJNKLAAR_PULL_INSTALL_BLOCKED=%s\n' "$1" >&2; exit 1; }
[[ $EUID -eq 0 ]] || die ROOT_REQUIRED
[[ $# -eq 1 && "$1" =~ ^[a-f0-9]{40}$ ]] || die REVIEWED_COMMIT_REQUIRED
SHA="$1"
ACCOUNT=kozijnklaar_deploy
GATEWAY=/usr/local/libexec/kozijnklaar-deploy.py
BASE=/srv/brebo/kozijnklaar/test
PULL=/usr/local/libexec/kozijnklaar-pull.py
SERVICE=/etc/systemd/system/kozijnklaar-pull-test.service
TIMER=/etc/systemd/system/kozijnklaar-pull-test.timer
[[ "$(getent passwd "$ACCOUNT" | cut -d: -f6-7)" == /var/lib/kozijnklaar-deploy:/bin/sh ]] || die ACCOUNT_IDENTITY
[[ "$(id -gn "$ACCOUNT")" == "$ACCOUNT" && "$(id -Gn "$ACCOUNT")" == "$ACCOUNT" ]] || die ACCOUNT_GROUPS
[[ -f "$GATEWAY" && ! -L "$GATEWAY" && "$(stat -c '%u:%a' "$GATEWAY")" == 0:755 ]] || die GATEWAY_OWNER
printf '%s  %s\n' 'bc2f96e0e970c5fdfc176295a30c3a89a565b8916bc0a01b26cfbc6e5dfcf6fc' "$GATEWAY" | sha256sum --strict -c --status || die GATEWAY_INTEGRITY
for d in /usr/local/libexec /etc/systemd/system; do
    [[ -d "$d" && ! -L "$d" && "$(stat -c '%u' "$d")" == 0 ]] || die INSTALL_DIRECTORY
    runuser -u "$ACCOUNT" -- test ! -w "$d" || die INSTALL_DIRECTORY_WRITABLE
done
[[ "$(realpath "$BASE")" == "$BASE" && "$(realpath "$BASE/releases")" == "$BASE/releases" && -L "$BASE/current" ]] || die CURRENT_PATH
CURRENT="$(realpath -e "$BASE/current")"
[[ "$(dirname "$CURRENT")" == "$BASE/releases" && -d "$CURRENT/public" ]] || die CURRENT_TARGET
UID_EXPECTED="$(id -u "$ACCOUNT")"
[[ "$(stat -c '%u' "$BASE")" == "$UID_EXPECTED" && "$(stat -c '%u' "$BASE/releases")" == "$UID_EXPECTED" ]] || die BASE_OWNER
runuser -u "$ACCOUNT" -- test ! -w "$(dirname "$BASE")" || die BASE_PARENT
[[ "$(curl -q --noproxy '*' --silent --show-error --max-time 10 --resolve test.kozijnthuis.nl:443:127.0.0.1 --output /dev/null --write-out '%{http_code}' https://test.kozijnthuis.nl/)" == 401 ]] || die HTTPS_AUTH
exec 9>/run/lock/kozijnklaar-pull-install.lock
flock -n 9 || die INSTALL_LOCK
tmp="$(mktemp -d)"
trap 'rm -rf -- "$tmp"' EXIT
curl -q --fail --silent --show-error --noproxy '*' --proto '=https' --max-time 25 --max-filesize 65536 \
    "https://raw.githubusercontent.com/JohnBN1970/brebo-platform/$SHA/brands/kozijnklaar/deploy/pull-test.py" -o "$tmp/pull.py"
printf '%s  %s\n' 'a30df0fbe423bfcc9253b4ed2e02f8192c9e3ef5c0d1d6f2d23c15c558e9e16b' "$tmp/pull.py" | sha256sum --strict -c --status || die PULL_SOURCE_INTEGRITY
cat > "$tmp/kozijnklaar-pull-test.service" <<'KK_SERVICE'
[Unit]
Description=Kozijn Klaar verified test release pull
Wants=network-online.target
After=network-online.target

[Service]
Type=oneshot
User=kozijnklaar_deploy
Group=kozijnklaar_deploy
WorkingDirectory=/
ExecStart=/usr/bin/python3 -I /usr/local/libexec/kozijnklaar-pull.py
TimeoutStartSec=420
UMask=0022
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=yes
PrivateTmp=yes
PrivateDevices=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
RestrictSUIDSGID=yes
RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6
CapabilityBoundingSet=
ReadWritePaths=/srv/brebo/kozijnklaar/test
KK_SERVICE
cat > "$tmp/kozijnklaar-pull-test.timer" <<'KK_TIMER'
[Unit]
Description=Check approved Kozijn Klaar test releases

[Timer]
OnBootSec=2min
OnUnitInactiveSec=10min
RandomizedDelaySec=20s
Unit=kozijnklaar-pull-test.service

[Install]
WantedBy=timers.target
KK_TIMER
# Refuse to overwrite any different existing installer or unit. Upgrades require
# a separately reviewed replacement, not downloading executable updates at runtime.
check_target() {
    local source="$1" target="$2"
    [[ ! -L "$target" ]] || die TARGET_SYMLINK
    if [[ -e "$target" ]]; then
        [[ -f "$target" && "$(stat -c '%u' "$target")" == 0 ]] || die TARGET_OWNER
        cmp -s "$source" "$target" || die TARGET_DIFFERS
    fi
}
check_target "$tmp/pull.py" "$PULL"
check_target "$tmp/kozijnklaar-pull-test.service" "$SERVICE"
check_target "$tmp/kozijnklaar-pull-test.timer" "$TIMER"
# Verify units before enabling; no executable source is downloaded from an
# unpinned branch and the scheduled account has no privileged permissions.
install -o root -g root -m 0755 "$tmp/pull.py" "$PULL"
install -o root -g root -m 0644 "$tmp/kozijnklaar-pull-test.service" "$SERVICE"
install -o root -g root -m 0644 "$tmp/kozijnklaar-pull-test.timer" "$TIMER"
systemd-analyze verify "$SERVICE" "$TIMER"
systemctl daemon-reload
systemctl enable --now kozijnklaar-pull-test.timer
systemctl start kozijnklaar-pull-test.service
journalctl -u kozijnklaar-pull-test.service -n 12 --no-pager -o cat
echo KOZIJNKLAAR_PULL_TIMER=ENABLED
echo KOZIJNKLAAR_PRODUCTION_UNCHANGED=YES
