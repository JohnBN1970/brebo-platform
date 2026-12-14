#!/usr/bin/env bash
# One-time, resumable setup of the existing brand-specific GitHub test connection.
# Run locally as root on the VPS. No key material is printed or committed.
set -Eeuo pipefail
umask 077
REPO=JohnBN1970/brebo-platform
ENV=kozijnklaar-test
ACCOUNT=kozijnklaar_deploy
HOME_DIR=/var/lib/kozijnklaar-deploy
AUTH="$HOME_DIR/.ssh/authorized_keys"
STATE=/root/.kozijnklaar-test-connection
GATEWAY=/usr/local/libexec/kozijnklaar-deploy.py
SHA=154b98cd436b87c3a40698e9f5067629b4a31ae7
KEY_SECRET=KOZIJNKLAAR_TEST_DEPLOY_KEY
HOST_SECRET=KOZIJNKLAAR_TEST_KNOWN_HOSTS
die() { printf 'BLOCKED=%s\n' "$1" >&2; exit 1; }
trap 'printf "FAILED_AT_LINE=%s\n" "$LINENO" >&2' ERR
[[ $EUID -eq 0 ]] || die ROOT_REQUIRED
[[ -d /root && ! -L /root ]] || die ROOT_PATH
exec 9>/root/.kozijnklaar-test-connection.lock
flock -n 9 || die SETUP_LOCKED
echo PREFLIGHT=START
gh auth status >/dev/null 2>&1 || die GITHUB_AUTH
[[ "$(gh api "repos/$REPO" --jq .permissions.admin)" == true ]] || die GITHUB_ADMIN
[[ "$(gh api "repos/$REPO/environments/$ENV" --jq .deployment_branch_policy.custom_branch_policies)" == true ]] || die ENVIRONMENT_POLICY
[[ "$(gh api "repos/$REPO/environments/$ENV/deployment-branch-policies" --jq '.branch_policies[].name')" == develop ]] || die ENVIRONMENT_BRANCH
ENABLED="$(gh variable list -R "$REPO" --json name,value --jq '.[] | select(.name=="KOZIJNKLAAR_TEST_DEPLOY_ENABLED") | .value')"
[[ -z "$ENABLED" || "$ENABLED" == false ]] || die DEPLOY_ALREADY_ENABLED
PORT="$(gh variable list -R "$REPO" --json name,value --jq '.[] | select(.name=="KOZIJNKLAAR_TEST_SSH_PORT") | .value')"
[[ -z "$PORT" || "$PORT" == 22 ]] || die UNEXPECTED_GITHUB_PORT
[[ "$(getent passwd "$ACCOUNT" | cut -d: -f6-7)" == "$HOME_DIR:/bin/sh" ]] || die ACCOUNT_IDENTITY
[[ "$(git hash-object "$GATEWAY")" == 45a36e2cc3b60e839f2fbfbb78cd926e93e7e165 ]] || die GATEWAY_INTEGRITY
for d in "$HOME_DIR" "$HOME_DIR/.ssh"; do
    [[ -d "$d" && ! -L "$d" && "$(stat -c '%u:%a' "$d")" == 0:755 ]] || die SSH_DIRECTORY
done
[[ ! -e "$HOME_DIR/.ssh/authorized_keys2" && ! -L "$HOME_DIR/.ssh/authorized_keys2" ]] || die ALTERNATE_KEY_FILE
CONFIG="$(sshd -T -C user=$ACCOUNT,host=localhost,addr=127.0.0.1)"
for setting in 'port 22' 'pubkeyauthentication yes' 'authorizedkeyscommand none' 'trustedusercakeys none'; do
    grep -Fxq "$setting" <<< "$CONFIG" || die SSH_CONFIG
done
grep -Eq '^authorizedkeysfile \.ssh/authorized_keys( \.ssh/authorized_keys2)?$' <<< "$CONFIG" || die SSH_KEY_PATH
SECRET_NAMES="$(gh secret list -R "$REPO" --env "$ENV" --json name --jq '.[].name')"
echo PREFLIGHT=PASS

if [[ ! -e "$STATE" && ! -L "$STATE" ]]; then
    if grep -Fxq "$KEY_SECRET" <<< "$SECRET_NAMES" || grep -Fxq "$HOST_SECRET" <<< "$SECRET_NAMES"; then
        die SECRETS_EXIST_WITHOUT_LOCAL_SETUP_STATE
    fi
    if [[ -e "$AUTH" || -L "$AUTH" ]]; then
        [[ -f "$AUTH" && ! -L "$AUTH" && "$(stat -c '%u' "$AUTH")" == 0 ]] || die EXISTING_AUTH_FILE
        [[ "$(wc -l < "$AUTH")" == 1 ]] || die EXISTING_AUTH_COUNT
        grep -Eq '^restrict,command="/usr/bin/python3 -I /usr/local/libexec/kozijnklaar-deploy\.py" ssh-ed25519 ' "$AUTH" || die EXISTING_AUTH_NOT_OURS
    fi
    mkdir -m 0700 "$STATE"
    if [[ -f "$AUTH" ]]; then cp -p "$AUTH" "$STATE/previous-authorized_keys"; fi
    ssh-keygen -q -t ed25519 -N '' -C kozijnklaar-test-github -f "$STATE/key"
else
    [[ -d "$STATE" && ! -L "$STATE" && "$(stat -c '%u:%a' "$STATE")" == 0:700 ]] || die SETUP_STATE_PATH
    echo SETUP_RESUME=YES
fi
[[ -f "$STATE/key" && ! -L "$STATE/key" && "$(stat -c '%u:%a' "$STATE/key")" == 0:600 ]] || die STAGED_KEY
[[ -f "$STATE/key.pub" && ! -L "$STATE/key.pub" ]] || die STAGED_PUBLIC_KEY
[[ "$(ssh-keygen -y -f "$STATE/key" | awk '{print $1" "$2}')" == "$(awk '{print $1" "$2}' "$STATE/key.pub")" ]] || die KEY_PAIR
printf 'restrict,command="/usr/bin/python3 -I /usr/local/libexec/kozijnklaar-deploy.py" %s\n' "$(cat "$STATE/key.pub")" > "$STATE/authorized_keys"
if [[ -f "$AUTH" ]] && ! cmp -s "$AUTH" "$STATE/authorized_keys"; then
    [[ -f "$STATE/previous-authorized_keys" ]] && cmp -s "$AUTH" "$STATE/previous-authorized_keys" || die AUTH_CHANGED
fi
install -o root -g root -m 0644 "$STATE/authorized_keys" "$AUTH"
echo RESTRICTED_KEY=INSTALLED

HOSTKEY="$(awk '{print $1" "$2}' /etc/ssh/ssh_host_ed25519_key.pub)"
[[ "$HOSTKEY" == ssh-ed25519\ * ]] || die HOST_KEY
printf '127.0.0.1 %s\n' "$HOSTKEY" > "$STATE/local_hosts"
printf 'test.kozijnthuis.nl %s\n' "$HOSTKEY" > "$STATE/known_hosts"
probe() {
    local cmd="$1" expected="$2" rc=0
    ssh -F /dev/null -T -o BatchMode=yes -o IdentitiesOnly=yes \
        -o LogLevel=ERROR -o ConnectTimeout=10 -o StrictHostKeyChecking=yes \
        -o "UserKnownHostsFile=$STATE/local_hosts" -o GlobalKnownHostsFile=/dev/null \
        -i "$STATE/key" "$ACCOUNT@127.0.0.1" "$cmd" \
        </dev/null > "$STATE/probe" 2>&1 || rc=$?
    printf 'SSH_PROBE_EXIT=%s\n' "$rc"
    # The gateway emits only a diagnostic marker, never key or request contents.
    sed -n '1,12p' "$STATE/probe"
    [[ "$rc" == 1 ]] || die SSH_EXIT
    grep -Fq "$expected" "$STATE/probe" || die SSH_MARKER
}
probe true KOZIJNKLAAR_TEST_DEPLOY_BLOCKED=SSH_COMMAND
probe "kozijnklaar-deploy $SHA" KOZIJNKLAAR_TEST_DEPLOY_BLOCKED=ARCHIVE_SIZE
echo SSH_RESTRICTION=PASS

# On interruption the same private key stays in the root-only setup directory.
# A rerun registers the same key; it never replaces unrelated secrets.
gh secret set "$KEY_SECRET" -R "$REPO" --env "$ENV" < "$STATE/key"
echo DEPLOY_KEY=REGISTERED
gh secret set "$HOST_SECRET" -R "$REPO" --env "$ENV" < "$STATE/known_hosts"
echo HOST_KEY=REGISTERED
gh variable set KOZIJNKLAAR_TEST_SSH_PORT -R "$REPO" --body 22
SECRET_NAMES="$(gh secret list -R "$REPO" --env "$ENV" --json name --jq '.[].name')"
grep -Fxq "$KEY_SECRET" <<< "$SECRET_NAMES" || die DEPLOY_KEY_MISSING
grep -Fxq "$HOST_SECRET" <<< "$SECRET_NAMES" || die HOST_KEY_MISSING
rm -rf -- "$STATE"
echo GITHUB_SECRETS=READY
echo DEPLOY_CONNECTION=READY
echo AUTOMATIC_DEPLOY=NOT_ENABLED
echo PRODUCTION_UNCHANGED=YES
