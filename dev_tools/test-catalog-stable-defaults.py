#!/usr/bin/env python3
"""Offline regression tests for the Portainer stable channel and Helm release pin."""

import json
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import textwrap
import unittest


ROOT = Path(__file__).resolve().parents[1]
CHART = Path("helm/phvalheim")
METADATA = CHART / "Chart.yaml"
UPDATER = Path("dev_tools/update-helm-pin.py")
STACK = Path("portainer/docker-compose.yml")
IMAGE = "theoriginalbrian/phvalheim-server"
DIGEST_KEY = "phvalheim.org/image-digest"


def scalar(document, *keys):
    """Read a scalar from the block mappings used by these checked-in YAML files."""
    for key in keys[:-1]:
        blocks = re.findall(
            rf"^{re.escape(key)}:[ \t]*(?:#.*)?\n((?:^[ \t].*\n|^\n)*)",
            document, re.MULTILINE,
        )
        if len(blocks) != 1:
            raise AssertionError(f"expected one {key} mapping, found {len(blocks)}")
        document = textwrap.dedent(blocks[0])
    key = keys[-1]
    matches = re.findall(rf"^{re.escape(key)}:[ \t]+(.*)$", document, re.MULTILINE)
    if len(matches) != 1:
        raise AssertionError(f"expected one {'.'.join(keys)} field, found {len(matches)}")
    value = matches[0].split(" #", 1)[0].strip()
    if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
        return value[1:-1]
    return value


def pin(chart_file):
    document = chart_file.read_text()
    return (scalar(document, "version"), scalar(document, "appVersion"),
            scalar(document, "annotations", DIGEST_KEY))


def increment(version):
    base, tail = version.rsplit(".", 1)
    return f"{base}.{int(tail) + 1}"


class CatalogDefaults(unittest.TestCase):
    def test_portainer(self):
        feed = json.loads((ROOT / "portainer/templates.json").read_text())
        entries = [entry for entry in feed["templates"]
                   if entry.get("repository", {}).get("stackfile") == str(STACK)]
        self.assertEqual(len(entries), 1, f"expected a single feed entry for {STACK}")
        entry = entries[0]
        self.assertEqual(entry["type"], 3)
        self.assertIn("latest", entry["note"])
        compose = (ROOT / STACK).read_text()
        self.assertEqual(scalar(compose, "services", "phvalheim", "image"), f"{IMAGE}:latest")

        # Ignore the Compose schema version and the loopback address in the SSH example.
        release = r"(?<![\w.])v?[0-9]+\.[0-9]+(?:\.[0-9]+)?\b(?!\.[0-9])"
        comments = "\n".join(line.partition("#")[2] for line in compose.splitlines())
        for content in (json.dumps(entry), comments):
            self.assertNotRegex(content, release)
            self.assertNotRegex(content, r"sha256:[0-9a-fA-F]{64}")

    def test_chart_defaults(self):
        chart_version, version, digest = pin(ROOT / METADATA)
        self.assertRegex(chart_version, r"^[0-9]+\.[0-9]+\.[0-9]+$")
        self.assertRegex(version, r"^[0-9]+(?:\.[0-9]+){1,2}$")
        self.assertRegex(digest, r"^sha256:[0-9a-f]{64}$")
        values = (ROOT / CHART / "values.yaml").read_text()
        self.assertEqual(scalar(values, "image", "repository"), IMAGE)
        self.assertEqual(scalar(values, "image", "tag"), "")
        self.assertEqual(scalar(values, "image", "pullPolicy"), "IfNotPresent")

    def check_original(self, path, contents):
        self.assertEqual((ROOT / path).read_bytes(), contents, str(path))

    def test_update_helm_pin(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            for path in (UPDATER, METADATA):
                original = (ROOT / path).read_bytes()
                self.addCleanup(self.check_original, path, original)
                (root / path).parent.mkdir(parents=True)
                (root / path).write_bytes(original)
            chart = root / METADATA

            def update(version, digest, valid=True):
                result = subprocess.run(["python3", str(UPDATER), version, digest], cwd=root,
                                        capture_output=True, text=True, timeout=10)
                self.assertEqual(result.returncode == 0, valid,
                                 f"update {version} {digest} exited {result.returncode}\n{result.stderr}")

            patch, version, digest = pin(chart)
            original = chart.read_bytes()
            update(version, digest)
            self.assertEqual(chart.read_bytes(), original)

            next_version = increment(version)
            new_digest = "sha256:" + ("b" if digest.endswith("a") else "a") * 64
            update(next_version, new_digest)
            patch = increment(patch)
            self.assertEqual(pin(chart), (patch, next_version, new_digest))

            recut = "sha256:" + "c" * 64
            update(next_version, recut)
            self.assertEqual(pin(chart), (increment(patch), next_version, recut))
            accepted = chart.read_bytes()
            update(next_version, recut)
            self.assertEqual(chart.read_bytes(), accepted)

            for tag, candidate in [
                ("latest", new_digest), ("2.0-rc1", recut),
                (increment(next_version), "sha256:" + "a" * 63),
                (increment(next_version), "sha256:" + "z" * 64),
                (version, new_digest),
            ]:
                with self.subTest(version=tag, digest=candidate):
                    update(tag, candidate, valid=False)
                    self.assertEqual(chart.read_bytes(), accepted)

    @unittest.skipUnless(shutil.which("helm"), "helm unavailable")
    def test_helm_render(self):
        _, version, digest = pin(ROOT / METADATA)
        mirror = "registry.example.test/games/phvalheim"
        explicit = "operator@sha256:" + "e" * 64
        cases = [
            ({}, f"{IMAGE}:{version}@{digest}", "IfNotPresent"),
            ({"image.tag": "operator"}, f"{IMAGE}:operator", "IfNotPresent"),
            ({"image.tag": explicit}, f"{IMAGE}:{explicit}", "IfNotPresent"),
            ({"image.repository": mirror, "image.pullPolicy": "Always"},
             f"{mirror}:{version}@{digest}", "Always"),
        ]
        for overrides, image, policy in cases:
            with self.subTest(overrides=overrides):
                args = ["helm", "template", "catalog-test", str(CHART),
                        "--show-only", "templates/deployment.yaml"]
                for key, value in overrides.items():
                    args.extend(["--set-string", f"{key}={value}"])
                result = subprocess.run(args, cwd=ROOT, capture_output=True, text=True, timeout=15)
                self.assertEqual(result.returncode, 0, result.stderr)
                for field, expected in [("image", image), ("imagePullPolicy", policy)]:
                    lines = re.findall(rf"^\s*({field}:[^\n]+)$", result.stdout, re.MULTILINE)
                    self.assertEqual(scalar("\n".join(lines), field), expected)


if __name__ == "__main__":
    unittest.main(verbosity=2)
