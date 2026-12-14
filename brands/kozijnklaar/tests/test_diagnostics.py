import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location(
    "diagnostics", Path(__file__).resolve().parents[1] / "deploy" / "classify-ssh-error.py")
d = importlib.util.module_from_spec(spec)
spec.loader.exec_module(d)


class DiagnosticTest(unittest.TestCase):
    def test_transport(self):
        for message, expected in [
            ("ssh: connect to host test port 22: Connection timed out", "TCP_TIMEOUT"),
            ("Connection refused", "TCP_REFUSED"),
            ("Permission denied (publickey).", "SSH_AUTH_FAILURE"),
            ("Host key verification failed.", "HOST_KEY_FAILURE"),
            ("Could not resolve hostname example.invalid", "DNS_FAILURE"),
        ]:
            with self.subTest(message=message):
                self.assertEqual(d.classify(message), expected)

    def test_allowlisted_gateway_reason(self):
        self.assertEqual(d.classify("notice\nKOZIJNKLAAR_TEST_DEPLOY_BLOCKED=ARCHIVE_SIZE\n"), "GATEWAY_ARCHIVE_SIZE")

    def test_no_arbitrary_error_output(self):
        for value in ["secret example", "KOZIJNKLAAR_TEST_DEPLOY_BLOCKED=UNKNOWN_SECRET", "KOZIJNKLAAR_TEST_DEPLOY_BLOCKED=ARCHIVE_SIZE extra"]:
            self.assertEqual(d.classify(value), "UNKNOWN")


if __name__ == "__main__":
    unittest.main()
