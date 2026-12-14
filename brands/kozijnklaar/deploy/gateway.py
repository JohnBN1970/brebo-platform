#!/usr/bin/python3
"""Kozijn Klaar test-only forced SSH command. Install reviewed copy as root outside checkout."""
from pathlib import Path
import fcntl
import hashlib
import io
import os
import pwd
import re
import shutil
import signal
import subprocess
import sys
import tarfile
import tempfile

BASE = Path("/srv/brebo/kozijnklaar/test")
USER = "kozijnklaar_deploy"
HOST = "test.kozijnthuis.nl"
FILES = (
    "public/index.html", "public/privacy.html", "public/assets/site.css",
    "public/assets/site.js", "public/assets/logo.webp",
    "public/assets/bedrijfsgebouw.webp",
)
NAMES = set(FILES) | {"SHA256SUMS"}
MAX_ARCHIVE = 2 * 1024 * 1024
MAX_FILE = 1024 * 1024
SHA = re.compile(r"[a-f0-9]{40}\Z")
MANIFEST = re.compile(r"([a-f0-9]{64})  (public/[a-zA-Z0-9./-]+)\Z")


class Rejected(Exception):
    pass


def require(value, message):
    if not value:
        raise Rejected(message)


def digest(data):
    return hashlib.sha256(data).hexdigest()


def read_bundle(payload):
    require(0 < len(payload) <= MAX_ARCHIVE, "ARCHIVE_SIZE")
    result = {}
    with tarfile.open(fileobj=io.BytesIO(payload), mode="r:") as archive:
        for member in archive:
            require(member.name in NAMES and member.name not in result, "ARCHIVE_PATH")
            require(member.type == tarfile.REGTYPE and not member.pax_headers and not member.sparse,
                    "ARCHIVE_TYPE")
            require(0 < member.size <= MAX_FILE, "FILE_SIZE")
            source = archive.extractfile(member)
            require(source is not None, "ARCHIVE_CONTENT")
            data = source.read(MAX_FILE + 1)
            require(len(data) == member.size, "ARCHIVE_LENGTH")
            result[member.name] = data
    require(set(result) == NAMES, "ARCHIVE_INVENTORY")
    manifest = {}
    for line in result["SHA256SUMS"].decode("ascii").splitlines():
        match = MANIFEST.fullmatch(line)
        require(match is not None, "MANIFEST_FORMAT")
        checksum, name = match.groups()
        require(name in FILES and name not in manifest, "MANIFEST_PATH")
        manifest[name] = checksum
    require(set(manifest) == set(FILES), "MANIFEST_INVENTORY")
    for name in FILES:
        require(digest(result[name]) == manifest[name], "MANIFEST_HASH")
    return result


def same_release(path, files):
    require(path.is_dir() and not path.is_symlink(), "RELEASE_PATH")
    actual = set()
    for entry in path.rglob("*"):
        require(not entry.is_symlink(), "RELEASE_LINK")
        if entry.is_file():
            actual.add(entry.relative_to(path).as_posix())
        else:
            require(entry.is_dir() and entry.relative_to(path).as_posix() in ("public", "public/assets"),
                    "RELEASE_TYPE")
    require(actual == NAMES, "RELEASE_INVENTORY")
    for name, data in files.items():
        p = path / name
        require(p.stat().st_size == len(data) and p.read_bytes() == data, "RELEASE_HASH")


def switch(current, target):
    temp = Path(tempfile.mkdtemp(prefix=".switch-", dir=current.parent))
    try:
        link = temp / "current"
        link.symlink_to(target, target_is_directory=True)
        os.replace(link, current)
    finally:
        shutil.rmtree(temp)


def deploy(base, sha, payload, check_auth, check_assets):
    require(SHA.fullmatch(sha), "COMMIT_SHA")
    files = read_bundle(payload)
    releases, current = base / "releases", base / "current"
    require(base.is_dir() and base.resolve() == base, "BASE_PATH")
    require(releases.is_dir() and releases.resolve() == releases, "RELEASES_PATH")
    lockfd = os.open(base / ".install.lock", os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(lockfd, "rb") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        require(current.is_symlink(), "CURRENT_PATH")
        previous = current.resolve(strict=True)
        require(previous.parent == releases and (previous / "public").is_dir(), "CURRENT_TARGET")
        require(check_auth(), "HTTPS_AUTH_BEFORE")
        dest = releases / ("git-" + sha)
        if dest.exists() or dest.is_symlink():
            same_release(dest, files)
        else:
            stage = Path(tempfile.mkdtemp(prefix=".stage-", dir=releases))
            try:
                (stage / "public" / "assets").mkdir(parents=True, mode=0o755)
                for name, data in files.items():
                    path = stage / name
                    path.write_bytes(data)
                    path.chmod(0o644)
                for directory in (stage, stage / "public", stage / "public" / "assets"):
                    directory.chmod(0o755)
                same_release(stage, files)
                stage.rename(dest)
            finally:
                if stage.exists():
                    shutil.rmtree(stage)
        if previous != dest:
            switch(current, dest)
        try:
            require(check_assets(files), "HTTP_ASSET_MISMATCH")
            require(check_auth(), "HTTPS_AUTH_AFTER")
        except BaseException:
            if previous != dest:
                switch(current, previous)
            raise
    return sha


def curl(args):
    return subprocess.run(
        ["/usr/bin/curl", "--noproxy", "*", "--silent", "--show-error",
         "--max-time", "10", *args],
        check=True, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=15
    ).stdout


def live_auth():
    return curl(["--resolve", HOST + ":443:127.0.0.1",
                 "--output", "/dev/null", "--write-out", "%{http_code}",
                 "https://" + HOST + "/"]) == b"401"


def live_assets(files):
    for name in FILES:
        data = curl(["--fail", "--max-filesize", str(MAX_FILE),
                     "--header", "Host: test.kozijnklaar.nl",
                     "http://127.0.0.1:18084/" + name.removeprefix("public/")])
        if data != files[name]:
            return False
    return True


def main():
    os.umask(0o022)
    require(os.geteuid() != 0 and pwd.getpwuid(os.geteuid()).pw_name == USER, "DEPLOY_IDENTITY")
    require(BASE.parent.resolve() == BASE.parent and not os.access(BASE.parent, os.W_OK),
            "PARENT_WRITABLE")
    require(BASE.stat().st_uid == os.geteuid() and (BASE / "releases").stat().st_uid == os.geteuid(),
            "BASE_OWNER")
    match = re.fullmatch(r"kozijnklaar-deploy ([a-f0-9]{40})", os.environ.get("SSH_ORIGINAL_COMMAND", ""))
    require(match is not None, "SSH_COMMAND")
    # Timeout only on receiving the archive; HTTP operations have separate bounded timeouts.
    def timeout(_signum, _frame):
        raise Rejected("ARCHIVE_TIMEOUT")
    signal.signal(signal.SIGALRM, timeout)
    signal.alarm(45)
    try:
        payload = sys.stdin.buffer.read(MAX_ARCHIVE + 1)
    finally:
        signal.alarm(0)
    sha = deploy(BASE, match.group(1), payload, live_auth, live_assets)
    print("KOZIJNKLAAR_TEST_DEPLOY_OK=" + sha)


if __name__ == "__main__":
    try:
        main()
    except Exception as exc:
        # Never echo remote paths, credentials, payloads or subprocess output.
        print("KOZIJNKLAAR_TEST_DEPLOY_BLOCKED=" + (
            str(exc) if isinstance(exc, Rejected) else type(exc).__name__), file=sys.stderr)
        sys.exit(1)
