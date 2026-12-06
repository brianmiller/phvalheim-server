#!/usr/bin/env python3
"""Run the Helm pin proposal step against an offline registry and GitHub fixture."""

import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
import textwrap
import unittest


ROOT = Path(__file__).resolve().parents[1]
CHART = Path("helm/phvalheim/Chart.yaml")
HELPER = Path("dev_tools/update-helm-pin.py")
REPO = "brianmiller/phvalheim-server"
IMAGE = "theoriginalbrian/phvalheim-server"
OLD = b'{"schemaVersion":2,"annotations":{"build":"old"}}\n'
NEW = OLD.replace(b"old", b"new")


def digest(data):
    return "sha256:" + hashlib.sha256(data).hexdigest()


def scalar(chart, key):
    return re.search(rf'^ *{re.escape(key)}: +"?([^"\s#]+)', chart, re.M)[1]


def workflow_step(name):
    workflow = (ROOT / ".github/workflows/update-helm-pin.yml").read_text()
    steps = re.split(r"^      - ", workflow, flags=re.M)
    step, = [item for item in steps if item.splitlines()[0] == "name: " + name]
    config, body = step.split("        run: |\n")
    return config, textwrap.dedent(body)


def git(*args, **kwargs):
    return subprocess.check_output(["git", *args], text=True, timeout=10, **kwargs).strip()


def record(action, *values):
    with (Path(os.environ["FIXTURE"]) / "calls").open("a") as log:
        print(json.dumps([action, *values]), file=log)


def fake_command(tool, args):
    state = Path(os.environ["FIXTURE"])
    release = json.loads((state / "release").read_text())
    if tool == "docker":
        prefix = ["buildx", "imagetools", "inspect", "--raw"]
        assert args[:-1] == prefix
        tag = args[-1].removeprefix(IMAGE + ":")
        assert tag in ("latest", release["tag_name"].lstrip("v"))
        record("inspect", tag)
        sys.stdout.buffer.write((state / ("latest" if tag == "latest" else "numbered")).read_bytes())
        return
    if tool == "helm":
        if args == ["lint", str(CHART.parent)]:
            return
        assert args == ["template", "phvalheim", str(CHART.parent), "--show-only", "templates/deployment.yaml"]
        chart = CHART.read_text()
        print(f'image: {IMAGE}:{scalar(chart, "appVersion")}@{scalar(chart, "phvalheim.org/image-digest")}')
        print("imagePullPolicy: IfNotPresent")
        return

    if args[:2] == ["pr", "create"]:
        opts = dict(zip(args[2::2], args[3::2]))
        assert opts["--repo"] == REPO and opts["--body-file"] == "-"
        record("create-pr", opts["--base"], opts["--head"], sys.stdin.read())
        with (state / "pr").open("x") as pr:
            print(json.dumps([opts["--base"], opts["--head"]]), file=pr)
        return

    assert args[0] == "api"
    args = args[1:]
    method = None
    if args[:1] == ["--method"]:
        method, args = args[1], args[2:]
    endpoint = args[0].removeprefix(f"repos/{REPO}/")
    assert endpoint != args[0]
    fields = dict(arg.split("=", 1) for flag, arg in zip(args[1:], args[2:]) if flag in ("-f", "-F"))
    payload = json.load(sys.stdin) if "--input" in args and args[args.index("--input") + 1] == "-" else None
    method = method or ("POST" if fields or payload is not None else "GET")
    record(method, endpoint)
    if (method, endpoint) == ("GET", "releases/latest"):
        print(json.dumps(release))
    elif (method, endpoint) == ("GET", "git/ref/heads/master"):
        print(git("rev-parse", "master"))
    elif method == "GET" and endpoint.startswith("git/matching-refs/heads/"):
        ref = endpoint.removeprefix("git/matching-")
        rows = git("for-each-ref", "--format=%(refname) %(objectname)", ref).splitlines()
        print(json.dumps([{"ref": name, "object": {"sha": sha}} for name, sha in map(str.split, rows)]))
    elif (method, endpoint) == ("POST", "git/trees"):
        assert payload == {"base_tree": git("rev-parse", "master^{tree}"),
                           "tree": [{"path": str(CHART), "content": CHART.read_text(), "mode": "100644", "type": "blob"}]}
        index_env = dict(os.environ, GIT_INDEX_FILE=str(state / "index"))
        git("read-tree", payload["base_tree"], env=index_env)
        git("add", str(CHART), env=index_env)
        print(git("write-tree", env=index_env))
    elif (method, endpoint) == ("POST", "git/commits"):
        print(git("commit-tree", fields["tree"], "-p", fields["parents[]"], "-m", fields["message"]))
    elif (method, endpoint) == ("POST", "git/refs"):
        git("update-ref", fields["ref"], fields["sha"], "")
    elif method == "GET" and endpoint.startswith("compare/"):
        base, head = endpoint.removeprefix("compare/").split("...")
        changes = git("diff", "--name-status", base, head).splitlines()
        files = [{"filename": path, "status": "modified" if status == "M" else status,
                  "sha": git("rev-parse", f"{head}:{path}")} for status, path in map(str.split, changes)]
        print(json.dumps({"ahead_by": int(git("rev-list", "--count", f"{base}..{head}")), "files": files}))
    elif (method, endpoint) == ("GET", "pulls"):
        assert fields["state"] == "open"
        owner, branch = fields["head"].split(":")
        assert owner == REPO.split("/")[0]
        if (state / "pr").exists() and json.loads((state / "pr").read_text()) == [fields["base"], branch]:
            print("https://example.invalid/pull/1")
    else:
        raise AssertionError(f"unexpected GitHub request {method} {endpoint}")


class HelmPinWorkflow(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.state = Path(temp.name)
        self.repo = self.state / "repo"
        self.repo.mkdir()
        bins = self.state / "bin"
        bins.mkdir()
        for name in ("bash", "git", "jq", "env", "awk", "sha256sum", "python3", "helm"):
            if real := shutil.which(name):
                (bins / name).symlink_to(real)
            elif name != "helm":
                self.fail(f"missing required command: {name}")
        for name in ("gh", "docker", "helm"):
            if not (bins / name).exists():
                shutil.copyfile(__file__, bins / name)
                (bins / name).chmod(0o755)
        self.env = {"PATH": str(bins), "HOME": temp.name, "FIXTURE": temp.name, "IMAGE": IMAGE,
                    "GH_REPO": REPO, "GITHUB_EVENT_NAME": "release", "GITHUB_EVENT_PATH": str(self.state / "event"),
                    "GITHUB_OUTPUT": str(self.state / "outputs"), "GITHUB_RUN_ID": "42",
                    "GITHUB_SERVER_URL": "https://example.invalid", "GITHUB_REPOSITORY": REPO,
                    "GIT_CONFIG_NOSYSTEM": "1", "GIT_ALLOW_PROTOCOL": "", "LC_ALL": "C"}
        shutil.copytree(ROOT / CHART.parent, self.repo / CHART.parent)
        (self.repo / HELPER.parent).mkdir()
        shutil.copy2(ROOT / HELPER, self.repo / HELPER)
        self.chart = self.repo / CHART
        original = self.chart.read_text()
        self.version = scalar(original, "appVersion")
        self.original = original.replace(scalar(original, "phvalheim.org/image-digest"), digest(OLD))
        self.chart.write_text(self.original)
        self.git("init", "-q", "-b", "master")
        self.git("config", "user.name", "Fixture")
        self.git("config", "user.email", "fixture@example.invalid")
        self.git("add", ".")
        self.git("commit", "-qm", "fixture")
        self.base = self.git("rev-parse", "master")
        self.release = {"id": 17, "tag_name": "v" + self.version, "draft": False,
                        "prerelease": False, "published_at": "2026-01-01T00:00:00Z"}
        (self.state / "release").write_text(json.dumps(self.release))
        (self.state / "numbered").write_bytes(NEW)
        (self.state / "latest").write_bytes(NEW)

    def git(self, *args):
        return git(*args, cwd=self.repo, env=self.env)

    def run_event(self, *, action="published", release=None, success=True):
        (self.state / "event").write_text(json.dumps({"action": action, "release": release or self.release}))
        log = self.state / "calls"
        log.write_text("")
        outputs = self.state / "outputs"
        outputs.write_text("")
        _, prepare = workflow_step("Prepare the stable chart pin")
        config, propose = workflow_step("Verify the release and propose its chart pin")

        def run(script, env):
            return subprocess.run(["bash", "-e", "-o", "pipefail", "-c", script],
                                  cwd=self.repo, env=env, capture_output=True, text=True, timeout=30)

        result = run(prepare, self.env)
        values = dict(line.split("=", 1) for line in outputs.read_text().splitlines())
        self.assertIn("if: steps.prepare.outputs.blob != ''", config)
        if result.returncode == 0 and values.get("blob"):
            bindings = re.findall(r"^ +([a-z_]+): \$\{\{ steps\.prepare\.outputs\.(\w+) \}\}", config, re.M)
            result = run(propose, dict(self.env, **{var: values[key] for var, key in bindings}))
        self.calls = [json.loads(line) for line in log.read_text().splitlines()]
        self.assertFalse(any(row[0] == "unexpected" for row in self.calls), self.calls)
        self.assertEqual(result.returncode == 0, success, result.stderr)
        self.assertIn(["GET", "releases/latest"], self.calls)
        self.assertEqual(self.git("rev-parse", "master"), self.base)
        self.assertEqual(self.git("symbolic-ref", "--short", "HEAD"), "master")

    def assert_no_writes(self):
        self.assertTrue(all(row[0] in ("GET", "inspect") for row in self.calls), self.calls)
        self.assertEqual(self.git("for-each-ref", "--format=%(refname)"), "refs/heads/master")
        self.assertFalse((self.state / "pr").exists())
        self.assertEqual(self.git("status", "--porcelain"), "")

    def test_published_recut_and_duplicate(self):
        self.run_event()
        pin = self.chart.read_text()
        major_minor, patch = scalar(self.original, "version").rsplit(".", 1)
        self.assertEqual(scalar(pin, "version"), f"{major_minor}.{int(patch) + 1}")
        self.assertEqual(scalar(pin, "phvalheim.org/image-digest"), digest(NEW))
        self.assertEqual(scalar(pin, "appVersion"), self.version)
        blob = self.git("hash-object", str(CHART))
        branch = f"automation/helm-pin/{self.version}-{digest(NEW)[7:]}-{blob}"
        self.assertEqual(self.git("for-each-ref", "--format=%(refname:short)").splitlines(), [branch, "master"])
        self.assertEqual(self.git("rev-parse", branch + "^"), self.base)
        self.assertEqual(self.git("diff", "--name-only", "master", branch), str(CHART))
        self.assertEqual(self.git("rev-parse", f"{branch}:{CHART}"), blob)
        writes = [row[:2] for row in self.calls if row[0] not in ("GET", "inspect")]
        self.assertEqual(writes, [["POST", "git/trees"], ["POST", "git/commits"],
                                  ["POST", "git/refs"], ["create-pr", "master"]])
        self.assertEqual(json.loads((self.state / "pr").read_text()), ["master", branch])
        head = self.git("rev-parse", branch)

        self.git("restore", str(CHART))  # Next release event starts from a fresh master checkout.
        self.run_event()
        self.assertIn(["GET", f"compare/{self.base}...{head}"], self.calls)
        self.assertIn(["GET", "pulls"], self.calls)
        self.assertTrue(all(row[0] in ("GET", "inspect") for row in self.calls), self.calls)
        self.assertEqual(self.git("rev-parse", branch), head)

    def test_released_promotion_creates_pr(self):
        workflow = (ROOT / ".github/workflows/update-helm-pin.yml").read_text()
        self.assertIn("\non:\n  release:\n    types: [published, released, edited]\n", workflow)
        guard = re.search(r"^  propose:\n    if: >-\n((?:      [^\n]+\n)+)", workflow, re.M)
        self.assertIsNotNone(guard, "missing propose job condition")
        self.assertIn("github.event_name == 'release' && !github.event.release.draft && "
                      "!github.event.release.prerelease", " ".join(guard[1].split()))

        self.run_event(action="released")
        base, head = json.loads((self.state / "pr").read_text())
        self.assertEqual(base, "master")
        self.assertEqual(self.git("diff", "--name-only", base, head), str(CHART))

    def test_outdated_event(self):
        self.run_event(release=dict(self.release, id=16))
        self.assert_no_writes()
        self.assertNotIn("inspect", [row[0] for row in self.calls])

    def test_mismatched_tags(self):
        (self.state / "latest").write_bytes(OLD)
        self.run_event(success=False)
        self.assert_no_writes()
        self.assertEqual([row[1] for row in self.calls if row[0] == "inspect"], [self.version, "latest"])

    def test_current_pin(self):
        for tag in ("numbered", "latest"):
            (self.state / tag).write_bytes(OLD)
        self.run_event()
        self.assert_no_writes()
        self.assertEqual([row[1] for row in self.calls if row[0] == "inspect"], [self.version, "latest"])


if __name__ == "__main__":
    name = Path(sys.argv[0]).name
    if name in ("docker", "gh", "helm"):
        try:
            fake_command(name, sys.argv[1:])
        except Exception:
            record("unexpected", name, *sys.argv[1:])
            raise
    else:
        unittest.main()
