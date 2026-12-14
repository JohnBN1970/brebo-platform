import hashlib
import importlib.util
import io
from pathlib import Path
import tarfile
import tempfile
import unittest

spec = importlib.util.spec_from_file_location(
    "gateway", Path(__file__).resolve().parents[1] / "deploy" / "gateway.py")
g = importlib.util.module_from_spec(spec)
spec.loader.exec_module(g)


def files():
    data = {name: ("test content: " + name).encode() for name in g.FILES}
    data["SHA256SUMS"] = "".join(
        hashlib.sha256(data[name]).hexdigest() + "  " + name + "\n"
        for name in g.FILES).encode()
    return data


def bundle(data, link=None):
    stream = io.BytesIO()
    with tarfile.open(fileobj=stream, mode="w", format=tarfile.USTAR_FORMAT) as tar:
        for name, content in data.items():
            entry = tarfile.TarInfo(name)
            if name == link:
                entry.type = tarfile.SYMTYPE
                entry.linkname = "/etc/passwd"
                tar.addfile(entry)
            else:
                entry.size = len(content)
                tar.addfile(entry, io.BytesIO(content))
    return stream.getvalue()


class GatewayTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.base = Path(self.temp.name).resolve()
        self.old = self.base / "releases" / "bootstrap"
        (self.old / "public").mkdir(parents=True)
        (self.base / "current").symlink_to(self.old)
        self.data = files()
        self.sha = "a" * 40

    def apply(self, data=None, auth=lambda: True, assets=lambda _: True, sha=None):
        return g.deploy(self.base, self.sha if sha is None else sha,
                        bundle(self.data) if data is None else data, auth, assets)

    def test_exact_release_idempotent(self):
        self.assertEqual(self.apply(), self.sha)
        dest = self.base / "releases" / ("git-" + self.sha)
        self.assertEqual((self.base / "current").resolve(), dest)
        g.same_release(dest, self.data)
        self.assertEqual(self.apply(), self.sha)

    def test_rollback_on_http_failure(self):
        with self.assertRaises(g.Rejected):
            self.apply(assets=lambda _: False)
        self.assertEqual((self.base / "current").resolve(), self.old)

    def test_rollback_on_lost_auth(self):
        results = iter([True, False])
        with self.assertRaises(g.Rejected):
            self.apply(auth=lambda: next(results))
        self.assertEqual((self.base / "current").resolve(), self.old)

    def test_preflight_auth_failure(self):
        with self.assertRaises(g.Rejected):
            self.apply(auth=lambda: False)
        self.assertEqual((self.base / "current").resolve(), self.old)
        self.assertFalse((self.base / "releases" / ("git-" + self.sha)).exists())

    def test_rejects_bad_payloads(self):
        for bad in [
            bundle({**self.data, "../index.html": b"x"}),
            bundle({**self.data, "/etc/passwd": b"x"}),
            bundle({**self.data, "public/extra.php": b"<?php"}),
            bundle(self.data, link=g.FILES[0]),
            bundle({**self.data, g.FILES[0]: b"wrong"}),
            bundle({k: v for k, v in self.data.items() if k != g.FILES[0]}),
            b"x" * (g.MAX_ARCHIVE + 1),
        ]:
            with self.subTest(length=len(bad)):
                with self.assertRaises(g.Rejected):
                    self.apply(data=bad)
                self.assertEqual((self.base / "current").resolve(), self.old)

    def test_invalid_sha(self):
        with self.assertRaises(g.Rejected):
            self.apply(sha="../main")

    def test_current_outside_test_releases(self):
        current = self.base / "current"
        current.unlink()
        current.symlink_to(self.base)
        with self.assertRaises(g.Rejected):
            self.apply()

    def test_existing_release_collision(self):
        dest = self.base / "releases" / ("git-" + self.sha)
        dest.mkdir()
        (dest / "unrelated").write_text("do not overwrite")
        with self.assertRaises(g.Rejected):
            self.apply()
        self.assertEqual((dest / "unrelated").read_text(), "do not overwrite")


if __name__ == "__main__":
    unittest.main()
