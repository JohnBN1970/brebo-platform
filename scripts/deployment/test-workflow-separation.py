"""Verify deployment boundaries without network access, SSH keys or real deployment."""
from pathlib import Path
import re
import yaml

root = Path(__file__).resolve().parents[2]
workflows = root / ".github" / "workflows"
legacy = {
    "website-deploy.yml",
    "seo-runtime.yml",
    "project-node-diagnostic.yml",
    "project-runtime-diagnostic.yml",
}


def require(condition, message):
    if not condition:
        raise AssertionError(message)


def parse(path):
    # BaseLoader keeps GitHub's "on" key and if-expressions as strings.
    return yaml.load(path.read_text(encoding="utf-8"), Loader=yaml.BaseLoader)


for name in legacy:
    path = workflows / name
    require(path.is_file(), f"Missing legacy workflow: {name}")
    workflow = parse(path)
    require(set(workflow["on"]) == {"workflow_dispatch"}, f"Unexpected trigger: {name}")
    require(workflow["jobs"], f"Missing historical job: {name}")
    for job in workflow["jobs"].values():
        require(job.get("if") == "${{ false }}", f"Production job not locked: {name}")

dev_path = workflows / "dev-platform-deploy.yml"
dev = parse(dev_path)
require(dev["on"]["push"]["branches"] == ["develop"], "Dev push branch must be develop")
require(dev["on"]["workflow_dispatch"]["inputs"]["mode"]["default"] == "plan", "Manual default is plan")
job = dev["jobs"]["deploy"]
require(job["environment"] == "dev-platform", "Dedicated dev environment")
require("github.ref == 'refs/heads/develop'" in job["if"], "Exact dev branch required")
require("vars.BREBO_DEV_DEPLOY_ENABLED == 'true'" in job["if"], "Automatic deployment must be opt-in")
require(job["env"]["DEV_SSH_KEY"] == "${{ secrets.BREBO_DEV_DEPLOY_SSH_KEY }}", "Dedicated dev SSH credential")
require(job["env"]["DEV_KNOWN_HOSTS"] == "${{ secrets.BREBO_DEV_SSH_KNOWN_HOSTS }}", "Dedicated host-key pinning")
require(job["env"]["EXACT_SHA"] == "${{ github.sha }}", "Exact triggering commit")
source = dev_path.read_text(encoding="utf-8")
for guard in [
    'StrictHostKeyChecking=yes',
    'IdentitiesOnly=yes',
    'brebo-dev-platform-deploy',
    '"$DEV_SSH_USER" != u213420663',
    '"$DEV_SSH_USER" != root',
    '"$DEV_ENABLED" != true',
    'DEV_PLATFORM_DEPLOY_OK=$EXACT_SHA',
    'DEV_PLATFORM_PLAN_OK=$EXACT_SHA',
]:
    require(guard in source, f"Missing dev guard: {guard}")
require("StrictHostKeyChecking=accept-new" not in source, "Dev cannot trust new SSH keys automatically")


# Kozijn Klaar now pulls only verified static test releases from the VPS.
kk_path = workflows / "kozijnklaar-ci.yml"
kk = parse(kk_path)
require(set(kk["on"]) == {"pull_request", "push", "workflow_dispatch"}, "Unexpected Kozijn Klaar trigger")
require(kk["on"]["push"]["branches"] == ["develop"], "Brand push only on develop")
require(kk["on"]["pull_request"]["branches"] == ["develop"], "Brand PR only on develop")
require(set(kk["jobs"]) == {"verify"}, "Brand must have verify-only CI")
require(kk["permissions"] == {"contents": "read"}, "Brand CI cannot write")
kk_source = kk_path.read_text(encoding="utf-8")
require("secrets." not in kk_source and "environment:" not in kk_source, "Brand CI must not receive deploy credentials")
require("sha256sum --strict -c SHA256SUMS" in kk_source, "Brand manifest verification")
require("python -m unittest discover" in kk_source and "python tests/browser.py" in kk_source
        and "python tests/http_browser.py" in kk_source, "Brand regression gates")
require("domains/brebobv.nl/public_html" not in kk_source, "Brand cannot target production")
pull = (root / "brands/kozijnklaar/deploy/pull-test.py").read_text(encoding="utf-8")
for guard in [
    'REPO = "JohnBN1970/brebo-platform"', 'BRANCH = "develop"',
    'BASE = Path("/srv/brebo/kozijnklaar/test")',
    'ACCOUNT = "kozijnklaar_deploy"', 'SITE_WORKFLOW = (454120079,',
    'BOUNDARY_WORKFLOW = (452169335,', 'and run.get("conclusion") == "success"',
    'if head() != sha:', '"/usr/bin/python3", "-I", str(GATEWAY)',
    'hashlib.sha256(content).hexdigest() == manifest[name]',
    'KOZIJNKLAAR_TEST_DEPLOY_OK=', 'NoRedirect',
]:
    require(guard in pull, "Missing brand pull guard: " + guard)

# The four archived jobs are the only exceptions allowed to retain the old
# production SSH credential and known production filesystem target.
for path in sorted(workflows.glob("*.y*ml")):
    if path.name in legacy or path == dev_path:
        continue
    text = path.read_text(encoding="utf-8")
    require(not re.search(r"secrets\s*\.\s*DEPLOY_SSH_KEY\b", text), f"Legacy SSH credential reachable in {path.name}")
    require("domains/brebobv.nl/public_html" not in text, f"Production path reachable in {path.name}")
    # Prevent a new direct SSH deployment path from bypassing the gateway.
    require(not re.search(r"(?m)^\s*(?:sudo\s+)?(?:ssh|scp|sftp|rsync)\s", text),
            f"Unreviewed remote transport in {path.name}")
    workflow = parse(path)
    if path.name == "europakozijn-address-smoke.yml":
        public_steps = [
            step for j in workflow["jobs"].values() for step in j.get("steps", [])
            if "https://brebobv.nl/" in step.get("run", "")
        ]
        require(public_steps and all(s.get("if") == "github.event_name == 'workflow_dispatch'" for s in public_steps),
                "Public address smoke must be manual")

print("DEPLOYMENT_SEPARATION_CONTRACT=PASS")
