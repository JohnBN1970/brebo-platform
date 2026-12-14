"""Emit fixed diagnostic labels only, not raw SSH stderr or secrets."""
import re
import sys
from pathlib import Path

GATEWAY_REASONS = frozenset({
    "ARCHIVE_SIZE", "ARCHIVE_PATH", "ARCHIVE_TYPE", "FILE_SIZE",
    "ARCHIVE_CONTENT", "ARCHIVE_LENGTH", "ARCHIVE_INVENTORY",
    "MANIFEST_FORMAT", "MANIFEST_PATH", "MANIFEST_INVENTORY", "MANIFEST_HASH",
    "RELEASE_PATH", "RELEASE_LINK", "RELEASE_TYPE", "RELEASE_INVENTORY",
    "RELEASE_HASH", "COMMIT_SHA", "BASE_PATH", "RELEASES_PATH", "CURRENT_PATH",
    "CURRENT_TARGET", "HTTPS_AUTH_BEFORE", "HTTP_ASSET_MISMATCH",
    "HTTPS_AUTH_AFTER", "DEPLOY_IDENTITY", "PARENT_WRITABLE", "BASE_OWNER",
    "SSH_COMMAND", "ARCHIVE_TIMEOUT", "PermissionError", "FileNotFoundError",
    "BlockingIOError", "CalledProcessError", "TimeoutExpired", "ReadError",
    "UnicodeDecodeError", "OSError"
})


def classify(message):
    for line in message.splitlines():
        match = re.fullmatch(r"KOZIJNKLAAR_TEST_DEPLOY_BLOCKED=([A-Za-z_]+)", line.strip())
        if match and match.group(1) in GATEWAY_REASONS:
            return "GATEWAY_" + match.group(1)
    lower = message.lower()
    for needle, label in [
        ("connection timed out", "TCP_TIMEOUT"),
        ("operation timed out", "TCP_TIMEOUT"),
        ("connection refused", "TCP_REFUSED"),
        ("no route to host", "TCP_UNREACHABLE"),
        ("network is unreachable", "TCP_UNREACHABLE"),
        ("could not resolve hostname", "DNS_FAILURE"),
        ("host key verification failed", "HOST_KEY_FAILURE"),
        ("remote host identification has changed", "HOST_KEY_FAILURE"),
        ("permission denied", "SSH_AUTH_FAILURE"),
        ("error in libcrypto", "SSH_KEY_FORMAT"),
        ("invalid format", "SSH_KEY_FORMAT"),
        ("connection closed", "SSH_CONNECTION_CLOSED"),
        ("connection reset", "SSH_CONNECTION_RESET"),
    ]:
        if needle in lower:
            return label
    return "UNKNOWN"


if __name__ == "__main__":
    with Path(sys.argv[1]).open("rb") as source:
        message = source.read(65536).decode("utf-8", errors="replace")
    print("KOZIJNKLAAR_DEPLOY_DIAGNOSTIC=" + classify(message))
