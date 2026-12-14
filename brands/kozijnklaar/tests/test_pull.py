import hashlib
import importlib.util
import io
from pathlib import Path
import tarfile
import unittest
from unittest.mock import patch

root = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("pull", root / "deploy/pull-test.py")
p = importlib.util.module_from_spec(spec)
spec.loader.exec_module(p)
gspec = importlib.util.spec_from_file_location("gateway", root / "deploy/gateway.py")
g = importlib.util.module_from_spec(gspec)
gspec.loader.exec_module(g)
SHA = "a" * 40


def run(workflow, event="push", **changes):
    repo = {"id": p.REPO_ID, "full_name": p.REPO}
    return {"workflow_id": workflow[0], "path": workflow[1], "head_branch": "develop",
            "head_sha": SHA, "event": event, "status": "completed", "conclusion": "success",
            "repository": repo, "head_repository": dict(repo), **changes}


class PullTest(unittest.TestCase):
    def test_gateway_pin_and_inventory(self):
        self.assertEqual(p.GATEWAY_HASH, hashlib.sha256((root / "deploy/gateway.py").read_bytes()).hexdigest())
        self.assertEqual(p.FILES, g.FILES)
        self.assertEqual(p.MAX_ARCHIVE, g.MAX_ARCHIVE)

    def test_head(self):
        with patch.object(p, "api", return_value={"ref": "refs/heads/develop",
                          "object": {"type": "commit", "sha": SHA}}) as get:
            self.assertEqual(p.head(), SHA)
            get.assert_called_once_with("/git/ref/heads/develop")
        with patch.object(p, "api", return_value={"ref": "refs/heads/main",
                          "object": {"type": "commit", "sha": SHA}}):
            with self.assertRaises(p.Rejected):
                p.head()

    def test_ci_identity_and_success(self):
        valid = run(p.SITE_WORKFLOW)
        with patch.object(p, "api", return_value={"workflow_runs": [valid]}) as get:
            self.assertTrue(p.approved(SHA, p.SITE_WORKFLOW, ("push", "workflow_dispatch")))
            self.assertIn("head_sha=" + SHA, get.call_args.args[0])
            self.assertIn("branch=develop", get.call_args.args[0])
        for key, value in [("head_sha", "b"*40), ("head_branch", "main"), ("event", "pull_request"),
                           ("path", ".github/workflows/other.yml"), ("workflow_id", 1),
                           ("head_repository", {"id": 99, "full_name": p.REPO})]:
            with self.subTest(key=key):
                with patch.object(p, "api", return_value={"workflow_runs": [{**valid, key: value}]}):
                    with self.assertRaises(p.Rejected):
                        p.approved(SHA, p.SITE_WORKFLOW, ("push", "workflow_dispatch"))
        for status, conclusion in [("queued", None), ("in_progress", None), ("completed", "failure"),
                                   ("completed", "cancelled"), ("completed", "skipped")]:
            with patch.object(p, "api", return_value={"workflow_runs": [{**valid, "status": status, "conclusion": conclusion}]}):
                self.assertFalse(p.approved(SHA, p.SITE_WORKFLOW, ("push", "workflow_dispatch")))
        with patch.object(p, "api", return_value={"workflow_runs": []}):
            self.assertFalse(p.approved(SHA, p.SITE_WORKFLOW, ("push", "workflow_dispatch")))
        with patch.object(p, "api", return_value={"workflow_runs": [run(p.BOUNDARY_WORKFLOW)]}) as get:
            self.assertTrue(p.approved(SHA, p.BOUNDARY_WORKFLOW, ("push",)))
            self.assertIn("event=push", get.call_args.args[0])

    def test_bundle_and_rejections(self):
        files = {name: ("bytes " + name).encode() for name in p.FILES}
        files["SHA256SUMS"] = "".join(hashlib.sha256(files[n]).hexdigest() + "  " + n + "\n" for n in p.FILES).encode()
        with patch.object(p, "raw", side_effect=lambda sha, name, limit: files[name]):
            payload = p.bundle(SHA)
            self.assertEqual(g.read_bundle(payload), files)
        with patch.object(p, "raw", side_effect=lambda sha, name, limit: b"bad" if name == p.FILES[0] else files[name]):
            with self.assertRaises(p.Rejected):
                p.bundle(SHA)
        for manifest in (files["SHA256SUMS"] + b"0"*64 + b"  public/extra.php\n",
                         files["SHA256SUMS"] + files["SHA256SUMS"],
                         b"0"*64 + b"  public/../private\n"):
            with patch.object(p, "raw", return_value=manifest):
                with self.assertRaises(p.Rejected):
                    p.bundle(SHA)

    def test_sync_never_activates_unapproved_or_moved_head(self):
        cases = [
            ("git-"+SHA, [True, True], [SHA], False),
            ("bootstrap", [False], [SHA], False),
            ("bootstrap", [True, False], [SHA], False),
            ("bootstrap", [True, True], [SHA, "b"*40], False),
            ("bootstrap", [True, True], [SHA, SHA], True),
        ]
        for current, approvals, heads, expected in cases:
            with self.subTest(current=current, approvals=approvals, heads=heads):
                with patch.object(p, "head", side_effect=heads), patch.object(p, "current", return_value=current), \
                     patch.object(p, "approved", side_effect=approvals), patch.object(p, "bundle", return_value=b"bundle"), \
                     patch.object(p, "deploy") as deploy:
                    p.sync()
                    if expected:
                        deploy.assert_called_once_with(SHA, b"bundle")
                    else:
                        deploy.assert_not_called()

    def test_gateway_invocation_has_no_ssh_or_credentials(self):
        from subprocess import CompletedProcess
        marker = ("KOZIJNKLAAR_TEST_DEPLOY_OK=" + SHA + "\n").encode()
        with patch.object(p.subprocess, "run", return_value=CompletedProcess([], 0, marker, b"")) as call:
            p.deploy(SHA, b"bundle")
            self.assertEqual(call.call_args.args[0], ["/usr/bin/python3", "-I", str(p.GATEWAY)])
            self.assertEqual(call.call_args.kwargs["env"], {
                "PATH": "/usr/bin:/bin", "LANG": "C.UTF-8", "SSH_ORIGINAL_COMMAND": "kozijnklaar-deploy " + SHA})
        with patch.object(p.subprocess, "run", return_value=CompletedProcess([], 1, b"", b"sensitive error")):
            with self.assertRaisesRegex(p.Rejected, "^GATEWAY_REJECTED$"):
                p.deploy(SHA, b"bundle")

    def test_no_redirect(self):
        with self.assertRaises(p.Rejected):
            p.NoRedirect().redirect_request(None, None, 302, "", {}, "https://example.org/")


if __name__ == "__main__":
    unittest.main()
