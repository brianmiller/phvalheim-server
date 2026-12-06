#!/usr/bin/env python3
"""Exercise detached release publication with a local upstream and recording CLIs.

Red control: python3 dev_tools/test-release-publication.py --builder-ref 0187a877
Builders with fixed host /tmp paths need those paths relocated in the fixture.
The verifier payload is copied verbatim. The fake CLI models its exit status.
"""
import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
BUILDER = "dev_tools/buildRcDetached.sh"
CANONICAL = "https://github.com/brianmiller/phvalheim-server.git"
IMAGE = "theoriginalbrian/phvalheim-server"
VERSION = "7.41"
ISSUE = "163"
CONFIG = "sha256:" + "1" * 64
OTHER = "sha256:" + "3" * 64
CARD = "container/nginx/www/includes/whatsnew.php"
LANDING = "website/docs/index.md"
GUIDE = "website/docs/host/updating.md"


def event(kind, *values):
    with Path(os.environ["EVENTS"]).open("a") as stream:
        print(json.dumps([kind, *values]), file=stream)


def manifest(config):
    return json.dumps({"schemaVersion": 2, "mediaType": "application/vnd.oci.image.manifest.v1+json",
                       "config": {"digest": config}, "layers": []}, separators=(",", ":"))


def digest(raw):
    return "sha256:" + hashlib.sha256(raw.encode()).hexdigest()


def fake_gh(args):
    if args != ["issue", "view", ISSUE, "--repo", "github.com/brianmiller/phvalheim-server",
                "--json", "url,body"]:
        raise ValueError(args)
    catalogs = ["Portainer", "TrueNAS", "Unraid Community Apps", "Helm / Kubernetes"]
    if os.environ["CASE"] == "missing-catalog":
        catalogs.pop()
    body = ["| Catalog | Target / final manifest | Owner | Evidence and remaining action |",
            "| --- | --- | --- | --- |"]
    target = f"{VERSION} / {OTHER}" if os.environ["CASE"] == "wrong-catalog-pin" else VERSION
    body.extend(f"| {name} | {target} | @tester | Check manifest before submission |" for name in catalogs)
    print(json.dumps({"url": CANONICAL[:-4] + "/issues/" + ISSUE, "body": "\n".join(body)}))


def fake_docker(args, local, remote):
    case = os.environ["CASE"]
    if args[:2] == ["buildx", "build"]:
        tag = args[args.index("-t") + 1]
        commit = subprocess.check_output(["git", "-C", args[-1], "rev-parse", "HEAD"], text=True, timeout=5).strip()
        event("build", tag, commit)
        local[tag] = local[CONFIG] = CONFIG
        if "--push" in args:
            event("write", tag, CONFIG)
            raise ValueError("unexpected build with publication")
    elif args[:2] == ["image", "inspect"] and args[2:4] == ["--format", "{{.Id}}"]:
        print(local[args[4]])
    elif args[0] == "run":
        entry = args.index("--entrypoint")
        command, image = args[entry + 1:entry + 3]
        config = local[image]
        if command == "apt-config":
            print("retries='0'")
        elif command == "sh" and args[-1] == "/phvalheim-verify.sh":
            mount = args[args.index("-v") + 1]
            path, target, mode = mount.split(":")
            if target != args[-1] or mode != "ro" or "IMAGE VERIFY FAILED" not in Path(path).read_text():
                raise ValueError("verifier payload missing")
            event("verify", image, config)
            if case == "failed-verifier":
                print("IMAGE VERIFY FAILED")
                sys.exit(1)
            print("IMAGE VERIFY OK")
            if case == "incomplete-verifier":
                print("fixture verifier did not finish")
        elif command != "sha256sum":
            raise ValueError(args)
    elif args[:2] == ["scout", "version"]:
        print("fixture scanner")
    elif args[:2] == ["scout", "cves"]:
        if "--output" in args:
            Path(args[args.index("--output") + 1]).write_text(json.dumps(
                {"runs": [{"tool": {"driver": {"rules": []}}, "results": []}]}))
    elif args[0] == "tag":
        local[args[2]] = local[args[1]]
    elif args[0] == "push":
        tag = args[1]
        event("write", tag, local[tag])
        raw = manifest(OTHER if case == "bad-config" else local[tag])
        remote[tag] = remote[f"{IMAGE}@{digest(raw)}"] = raw
        print(f"{tag}: digest: {digest(raw)} size: {len(raw)}")
    elif args[:4] == ["buildx", "imagetools", "inspect", "--raw"]:
        ref = args[4]
        raw = remote[ref]
        if case == "bad-manifest" and "@" in ref:
            raw += " "
        sys.stdout.write(raw)
    elif args[:3] == ["buildx", "imagetools", "create"]:
        source = args[-1]
        tags = [args[i + 1] for i, value in enumerate(args[:-1]) if value in {"-t", "--tag"}]
        if not tags:
            raise ValueError(args)
        for tag in tags:
            event("write", tag, source)
            raw = remote[source]
            if "--prefer-index=false" not in args:
                raw = json.dumps({"schemaVersion": 2, "manifests": [{"digest": digest(raw)}]})
            remote[tag] = raw
    elif args[0] == "inspect":  # Legacy builder.
        print(f"{IMAGE}@{digest(remote[args[-1]])}")
    else:
        raise ValueError(args)


def fake(tool, args):
    event(tool, *args)
    try:
        if tool == "gh":
            fake_gh(args)
        else:
            state = Path(os.environ["REGISTRY"])
            local, remote = json.loads(state.read_text())
            fake_docker(args, local, remote)
            state.write_text(json.dumps([local, remote]))
    except (ValueError, KeyError, IndexError) as error:
        event("unsupported", tool, *args)
        sys.exit(f"{tool}: {error}")


def run(args, cwd, env, check=True):
    return subprocess.run(args, cwd=cwd, env=env, text=True, stdout=subprocess.PIPE,
                          stderr=subprocess.STDOUT, check=check, timeout=20)


def put(repo, name, content):
    path = repo / name
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(content)


def isolated_builder(builder):
    # Older builders ignore TMPDIR for their shared log, lock, scanner and verifier.
    # Preserve the exact in-image script between the quoted heredoc delimiters.
    if "\nLOG=/tmp/phvalheim-rc-build.log\n" not in builder:
        return builder
    opening = "cat > \"$VERIFY_SH\" <<'PHVVERIFYEOF'\n"
    closing = "\nPHVVERIFYEOF\n"
    before, payload = builder.split(opening, 1)
    payload, after = payload.split(closing, 1)
    # Use TMPDIR at runtime so a temp directory containing spaces works as well.
    def relocate(text):
        text = text.replace('"/tmp/phvalheim-', '"$TMPDIR/phvalheim-')
        return text.replace("/tmp/phvalheim-", '"$TMPDIR"/phvalheim-')
    return relocate(before) + opening + payload + closing + relocate(after)


def scenario(base, case, builder):
    repo = base / "checkout"
    repo.mkdir()
    scratch = base / "tmp"
    scratch.mkdir()
    bin_dir = base / "bin"
    bin_dir.mkdir()
    for tool in ("awk", "bash", "cat", "cmp", "cut", "date", "dirname", "flock", "git", "grep",
                 "head", "jq", "mktemp", "php", "realpath", "rm", "sed", "sha256sum", "tr", "wc"):
        executable = shutil.which(tool)
        if not executable:
            sys.exit(f"Missing test dependency: {tool}")
        (bin_dir / tool).symlink_to(executable)
    (bin_dir / "python3").symlink_to(sys.executable)
    for tool in ("docker", "gh"):
        # Invoke this same file in CLI-fixture mode without exposing the host's binaries.
        shutil.copyfile(__file__, bin_dir / tool)
        (bin_dir / tool).chmod(0o755)
    events = base / "events"
    events.touch()
    registry = base / "registry"
    registry.write_text("[{}, {}]")
    env = {"PATH": str(bin_dir), "HOME": str(base), "TMPDIR": str(scratch), "LC_ALL": "C",
           "GIT_CONFIG_NOSYSTEM": "1", "GIT_CONFIG_GLOBAL": str(base / "gitconfig"),
           "GIT_ALLOW_PROTOCOL": "file", "GIT_TERMINAL_PROMPT": "0",
           "DOCKER_HOST": f"unix://{base}/no-docker-daemon.sock",
           "GIT_AUTHOR_NAME": "Fixture", "GIT_AUTHOR_EMAIL": "fixture@example.invalid",
           "GIT_COMMITTER_NAME": "Fixture", "GIT_COMMITTER_EMAIL": "fixture@example.invalid",
           "EVENTS": str(events), "CASE": case, "PHV_BUILD_REPO": str(repo), "TAG": "rc",
           "REGISTRY": str(registry), "PHV_RELEASE_ISSUE": ISSUE, "EXTRA_TAGS": f"{VERSION} latest"}

    def git(*args):
        return run(["git", *args], repo, env).stdout.strip()

    remote = base / "upstream.git"
    git("init", "-q", "--bare", "-b", "master", str(remote))
    git("config", "--global", f"url.{remote.as_uri()}.insteadOf", CANONICAL)
    git("init", "-q", "-b", "master")
    git("remote", "add", "origin", CANONICAL)
    for name in ("dev_tools/check-whatsnew.sh", "dev_tools/check-release-refs.sh",
                 "dev_tools/check-release-catalog.py", "docs/security/remote-access-binaries.sha256",
                 "docs/security/remote-access.vex.json"):
        (repo / name).parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(ROOT / name, repo / name)
    put(repo, BUILDER, builder)
    put(repo, "Dockerfile", f"ENV phvalheimVersion={VERSION}\n")
    key = "6.41" if case == "missing-card" else VERSION
    note = f"<b>{VERSION} stable:</b> Fixture release."
    if case == "stale-card":
        note = f"<b>{VERSION} development build (:dev).</b> This is not a stable release."
    put(repo, CARD, f"<?php\nfunction whatsNewNotes() {{ return ['{key}' => ['{note}']]; }}\n"
                    "function whatsNewSince($from, $to) { return array_intersect_key(whatsNewNotes(), [$to => true]); }\n")
    notes_url = f"{CANONICAL[:-4]}/releases/tag/v{VERSION}"
    for path, contents, mutation in (
        ("README.md", f"> **Latest: {VERSION} — Fixture.** [Release notes]({notes_url})", "stale-readme"),
        (LANDING, f'<span class="phv-release">New in {VERSION} · Fixture.</span>\n[Release notes]({notes_url})',
         "stale-landing"),
        (GUIDE, f"Use `:{VERSION}`\n**For {VERSION}:** upgrade", "stale-guide"),
    ):
        if case == mutation:
            contents = contents.replace(VERSION, "6.41")
        put(repo, path, contents + "\n")
    git("add", ".")
    git("commit", "-qm", "Fixture release")
    git("push", "-q", "origin", "HEAD:master")
    upstream = git("--git-dir", str(remote), "rev-parse", "master")
    if case == "unmerged":
        git("commit", "--allow-empty", "-qm", "Local only")
        # A local tracking ref can claim the commit was merged. The bare upstream did not move.
        git("update-ref", "refs/remotes/origin/master", "HEAD")
    if case == "wrong-version":
        env["EXTRA_TAGS"] = "7.42 latest"
    if case == "stable-only":
        env.update(TAG="latest", EXTRA_TAGS=VERSION)
    if case == "stable-with-dev":
        env["EXTRA_TAGS"] += " dev"
    result = run(["bash", BUILDER], repo, env, check=False)
    log = result.stdout + "".join(p.read_text() for p in scratch.rglob("*.log"))
    records = [json.loads(line) for line in events.read_text().splitlines()]
    return result.returncode, log, records, json.loads(registry.read_text())[1], upstream


# Each rejection must reach its own gate, even if every other gate fails closed.
CASES = {
    "stable": "",
    "stable-with-dev": "",
    "stable-only": "",
    "unmerged": "differs from canonical master",
    "stale-card": f'v{VERSION} stable release notes contain "development build"',
    "missing-card": f"no What's New entry for v{VERSION}",
    "stale-readme": f"FAIL  README.md links the v{VERSION} release notes",
    "stale-landing": f"FAIL  landing page carries a 'New in {VERSION}' callout",
    "stale-guide": f"FAIL  updating guide uses :{VERSION} as its example tag",
    "wrong-version": "Unauthorized extra tag '7.42'",
    "missing-catalog": "add a receipt row for Helm / Kubernetes",
    "bad-manifest": "Registry returned different manifest bytes",
    "bad-config": "differs from tested image",
    "failed-verifier": "IMAGE VERIFY FAILED",
    "incomplete-verifier": "Missing final IMAGE VERIFY OK line",
    "wrong-catalog-pin": f"receipt pins {OTHER}, expected {digest(manifest(CONFIG))}",
}


def check(case, result):
    status, log, records, remote, upstream = result
    writes = [r for r in records if r[0] == "write"]
    candidates = [r for r in writes if r[1].startswith(f"{IMAGE}:candidate-")]
    live = [r for r in writes if r not in candidates]
    checks = [r for r in records if r[0] == "verify"]
    builds = [r for r in records if r[0] == "build"]
    expected = CASES[case]
    if expected and live:
        raise AssertionError(f"{expected!r} should block publication; wrote " + ", ".join(row[1] for row in live))
    unknown = [r for r in records if r[0] == "unsupported"]
    assert not unknown, f"unknown fixture invocation: {unknown}"
    if expected:
        assert status != 0, f"expected rejection for {expected!r}, got success"
        assert expected in log, f"expected {expected!r}; got {log[-1200:]}"
        if case in {"bad-manifest", "bad-config", "wrong-catalog-pin"}:
            assert len(candidates) == 1, f"expected remote candidate for digest check, saw {writes}"
            assert checks == [["verify", CONFIG, CONFIG]], f"expected tested image ID, saw {checks}"
        elif case in {"failed-verifier", "incomplete-verifier"}:
            assert checks == [["verify", CONFIG, CONFIG]], checks
        else:
            assert not builds, f"built before preflight rejection: {builds}"
        return
    assert status == 0, log[-1500:]
    assert len(candidates) == 1, f"expected one candidate push, saw {writes}"
    assert builds == [["build", candidates[0][1], upstream]], f"unexpected source or build tag: {builds}"
    assert checks == [["verify", CONFIG, CONFIG]], checks
    raw = manifest(checks[0][2])
    pinned = f"{IMAGE}@{digest(raw)}"
    tags = {f"{IMAGE}:{VERSION}", f"{IMAGE}:latest"}
    if case != "stable-only":
        tags.add(f"{IMAGE}:rc")
    if case == "stable-with-dev":
        tags.add(f"{IMAGE}:dev")
    assert sorted(r[1] for r in live) == sorted(tags), live
    for row in live:
        assert records.index(checks[0]) < records.index(candidates[0]) < records.index(row), f"expected verifier, candidate push, then live write: {row}"
        assert row[2] == pinned and remote[row[1]] == raw, f"wrong manifest for {row}"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--builder-ref", help="exercise the builder from this Git revision")
    options = parser.parse_args()
    if options.builder_ref:
        read_env = {**os.environ, "GIT_CONFIG_NOSYSTEM": "1", "GIT_CONFIG_GLOBAL": os.devnull,
                    "GIT_ALLOW_PROTOCOL": "file", "GIT_NO_LAZY_FETCH": "1"}
        builder = run(["git", "show", f"{options.builder_ref}:{BUILDER}"], ROOT, read_env).stdout
    else:
        builder = (ROOT / BUILDER).read_text()
    builder = isolated_builder(builder)
    failures = 0
    for case in CASES:
        with tempfile.TemporaryDirectory(prefix=f"release-{case}-") as temp:
            try:
                check(case, scenario(Path(temp), case, builder))
            except AssertionError as error:
                print(f"FAIL {case}: {error}", flush=True)
                failures += 1
            else:
                detail = CASES[case] or "all authorized tags match the verified manifest"
                print(f"PASS {case}: {detail}", flush=True)
    return int(bool(failures))


if __name__ == "__main__":
    name = Path(sys.argv[0]).name
    if name in {"docker", "gh"}:
        fake(name, sys.argv[1:])
    else:
        sys.exit(main())
