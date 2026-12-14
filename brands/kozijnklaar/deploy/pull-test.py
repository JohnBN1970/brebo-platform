#!/usr/bin/python3
"""Read-only, outbound pull for the fixed Kozijn Klaar test release.

Install a pinned, reviewed copy outside the checkout. Never execute remote
scripts. No token, SSH credentials, general Git checkout or production access.
"""
import hashlib
import io
import json
import os
from pathlib import Path
import pwd
import re
import stat
import subprocess
import tarfile
import urllib.error
import urllib.parse
import urllib.request

REPO = "JohnBN1970/brebo-platform"
REPO_ID = 1310747192
BRANCH = "develop"
API = "https://api.github.com/repos/" + REPO
RAW = "https://raw.githubusercontent.com/" + REPO
ROOT = "brands/kozijnklaar"
BASE = Path("/srv/brebo/kozijnklaar/test")
ACCOUNT = "kozijnklaar_deploy"
GATEWAY = Path("/usr/local/libexec/kozijnklaar-deploy.py")
GATEWAY_HASH = "bc2f96e0e970c5fdfc176295a30c3a89a565b8916bc0a01b26cfbc6e5dfcf6fc"
SITE_WORKFLOW = (454120079, ".github/workflows/kozijnklaar-ci.yml")
BOUNDARY_WORKFLOW = (452169335, ".github/workflows/deployment-contract.yml")
FILES = (
    "public/index.html", "public/privacy.html", "public/assets/site.css",
    "public/assets/site.js", "public/assets/logo.webp",
    "public/assets/bedrijfsgebouw.webp",
)
MAX_API = 512 * 1024
MAX_FILE = 1024 * 1024
MAX_ARCHIVE = 2 * 1024 * 1024
SHA = re.compile(r"[a-f0-9]{40}\Z")
MANIFEST = re.compile(r"([a-f0-9]{64})  (public/[a-zA-Z0-9./-]+)\Z")


class Rejected(Exception):
    pass


def require(condition, reason):
    if not condition:
        raise Rejected(reason)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise Rejected("REDIRECT")


def fetch(url, limit, api=False):
    parsed = urllib.parse.urlsplit(url)
    require(parsed.scheme == "https" and parsed.netloc in (
        "api.github.com", "raw.githubusercontent.com") and not parsed.fragment,
        "SOURCE_URL")
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    headers = {"User-Agent": "kozijnklaar-test-pull/1", "Accept-Encoding": "identity"}
    if api:
        headers.update({"Accept": "application/vnd.github+json",
                        "X-GitHub-Api-Version": "2022-11-28",
                        "Cache-Control": "no-cache"})
    try:
        with opener.open(urllib.request.Request(url, headers=headers), timeout=15) as result:
            require(result.status == 200 and result.geturl() == url, "HTTP_RESPONSE")
            data = result.read(limit + 1)
    except urllib.error.HTTPError as error:
        if error.code in (403, 429):
            raise Rejected("GITHUB_LIMIT") from None
        raise Rejected("GITHUB_HTTP") from None
    require(0 < len(data) <= limit, "DOWNLOAD_SIZE")
    return data


def api(path):
    value = json.loads(fetch(API + path, MAX_API, api=True))
    require(isinstance(value, dict), "API_RESPONSE")
    return value


def head():
    ref = api("/git/ref/heads/" + BRANCH)
    obj = ref.get("object")
    require(ref.get("ref") == "refs/heads/" + BRANCH and isinstance(obj, dict)
            and obj.get("type") == "commit" and isinstance(obj.get("sha"), str)
            and SHA.fullmatch(obj["sha"]), "BRANCH_REF")
    return obj["sha"]


def approved(sha, workflow, events):
    require(isinstance(sha, str) and SHA.fullmatch(sha), "COMMIT_SHA")
    workflow_id, path = workflow
    params = {"branch": BRANCH, "head_sha": sha, "per_page": 1}
    if events == ("push",):
        params["event"] = "push"
    listing = api("/actions/workflows/" + str(workflow_id) + "/runs?" +
                  urllib.parse.urlencode(params))
    runs = listing.get("workflow_runs")
    require(isinstance(runs, list) and len(runs) <= 1, "RUN_LIST")
    if not runs:
        return False
    run = runs[0]
    require(isinstance(run, dict), "RUN_RESPONSE")
    for key in ("repository", "head_repository"):
        obj = run.get(key)
        require(isinstance(obj, dict) and obj.get("id") == REPO_ID
                and obj.get("full_name") == REPO, "RUN_REPOSITORY")
    require(run.get("workflow_id") == workflow_id and run.get("path") == path
            and run.get("head_branch") == BRANCH and run.get("head_sha") == sha
            and run.get("event") in events, "RUN_IDENTITY")
    # Do not fall back to an older passing run when a newer attempt is red.
    return run.get("status") == "completed" and run.get("conclusion") == "success"


def raw(sha, name, limit):
    require(isinstance(sha, str) and SHA.fullmatch(sha), "COMMIT_SHA")
    require(name in FILES or name == "SHA256SUMS", "RELEASE_PATH")
    return fetch(RAW + "/" + sha + "/" + ROOT + "/" + name, limit)


def bundle(sha):
    manifest_bytes = raw(sha, "SHA256SUMS", 4096)
    manifest = {}
    for line in manifest_bytes.decode("ascii").splitlines():
        match = MANIFEST.fullmatch(line)
        require(match is not None, "MANIFEST_FORMAT")
        checksum, name = match.groups()
        require(name in FILES and name not in manifest, "MANIFEST_PATH")
        manifest[name] = checksum
    require(set(manifest) == set(FILES), "MANIFEST_INVENTORY")
    stream = io.BytesIO()
    with tarfile.open(fileobj=stream, mode="w", format=tarfile.USTAR_FORMAT) as tar:
        for name in ("SHA256SUMS", *FILES):
            content = manifest_bytes if name == "SHA256SUMS" else raw(sha, name, MAX_FILE)
            if name != "SHA256SUMS":
                require(hashlib.sha256(content).hexdigest() == manifest[name], "MANIFEST_HASH")
            require(stream.tell() + len(content) <= MAX_ARCHIVE, "ARCHIVE_SIZE")
            member = tarfile.TarInfo(name)
            member.size = len(content)
            member.mode = 0o644
            tar.addfile(member, io.BytesIO(content))
    result = stream.getvalue()
    require(len(result) <= MAX_ARCHIVE, "ARCHIVE_SIZE")
    return result


def current():
    releases, link = BASE / "releases", BASE / "current"
    require(BASE.resolve() == BASE and releases.resolve() == releases
            and link.is_symlink(), "CURRENT_PATH")
    target = link.resolve(strict=True)
    require(target.parent == releases and (target / "public").is_dir(), "CURRENT_TARGET")
    return target.name


def deploy(sha, data):
    require(SHA.fullmatch(sha), "COMMIT_SHA")
    result = subprocess.run(
        ["/usr/bin/python3", "-I", str(GATEWAY)],
        input=data, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=160,
        env={"PATH": "/usr/bin:/bin", "LANG": "C.UTF-8",
             "SSH_ORIGINAL_COMMAND": "kozijnklaar-deploy " + sha},
        cwd="/",
    )
    marker = "KOZIJNKLAAR_TEST_DEPLOY_OK=" + sha
    require(result.returncode == 0 and result.stdout == (marker + "\n").encode(),
            "GATEWAY_REJECTED")
    print(marker, flush=True)


def preflight():
    uid = os.geteuid()
    require(uid != 0 and pwd.getpwuid(uid).pw_name == ACCOUNT, "DEPLOY_IDENTITY")
    require(BASE.parent.resolve() == BASE.parent and not os.access(BASE.parent, os.W_OK),
            "PARENT_WRITABLE")
    require(BASE.stat().st_uid == uid and (BASE / "releases").stat().st_uid == uid,
            "BASE_OWNER")
    for path in (GATEWAY, *GATEWAY.parents):
        meta = path.lstat()
        require(meta.st_uid == 0 and not meta.st_mode & 0o022
                and not stat.S_ISLNK(meta.st_mode), "GATEWAY_OWNERSHIP")
    require(GATEWAY.is_file() and hashlib.sha256(GATEWAY.read_bytes()).hexdigest()
            == GATEWAY_HASH, "GATEWAY_INTEGRITY")


def sync():
    sha = head()
    if current() == "git-" + sha:
        print("KOZIJNKLAAR_PULL=UNCHANGED", flush=True)
        return
    if not approved(sha, SITE_WORKFLOW, ("push", "workflow_dispatch")):
        print("KOZIJNKLAAR_PULL=WAIT_WEBSITE_CI", flush=True)
        return
    if not approved(sha, BOUNDARY_WORKFLOW, ("push",)):
        print("KOZIJNKLAAR_PULL=WAIT_BOUNDARY_CI", flush=True)
        return
    data = bundle(sha)
    if head() != sha:
        print("KOZIJNKLAAR_PULL=HEAD_MOVED", flush=True)
        return
    # The existing gateway serializes activation, checks actual served bytes
    # and HTTPS authentication, and rolls back on failed acceptance.
    deploy(sha, data)


def main():
    try:
        preflight()
        sync()
    except Rejected as error:
        print("KOZIJNKLAAR_PULL_BLOCKED=" + str(error), flush=True)
        return 1
    except Exception as error:
        # Never echo HTTP response bodies, local paths or credential material.
        print("KOZIJNKLAAR_PULL_BLOCKED=" + type(error).__name__, flush=True)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
