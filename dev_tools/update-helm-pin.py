#!/usr/bin/env python3
"""Update the Helm chart's stable image pin and bump its patch version on change."""

import argparse
import fcntl
import os
from pathlib import Path
import re
import stat
import tempfile


CHART = Path(__file__).resolve().parents[1] / "helm" / "phvalheim" / "Chart.yaml"
STABLE = r"[0-9]+(?:\.[0-9]+){1,2}"
DIGEST = r"sha256:[0-9a-f]{64}"
NUMBER = r"(?:0|[1-9][0-9]*)"
PATCH_VERSION = rf"{NUMBER}\.{NUMBER}\.{NUMBER}"
DIGEST_KEY = "phvalheim.org/image-digest"


def unique_field(lines, indices, indent, key):
    name = re.escape(key)
    prefix = re.compile(rf"""{' ' * indent}(?:{name}|"{name}"|'{name}')[ \t]*:""")
    fields = [(i, match.end()) for i in indices if (match := prefix.match(lines[i]))]
    if len(fields) != 1:
        raise ValueError(f"expected exactly one {key} field in Chart.yaml")
    return fields[0]


def scalar(lines, field, pattern, key):
    index, offset = field
    indent = len(lines[index]) - len(lines[index].lstrip(" "))
    for following in lines[index + 1:]:
        if not following.strip() or following.lstrip().startswith("#"):
            continue
        if following.startswith(" " * (indent + 1)):
            raise ValueError(f"expected a single-line {key} in Chart.yaml")
        break
    value = re.fullmatch(
        rf"""[ \t]+(?P<quote>["']?)(?P<value>{pattern})(?P=quote)(?:[ \t]+\#.*)?[ \t]*""",
        lines[index][offset:].rstrip("\r\n"),
    )
    if not value:
        raise ValueError(f"invalid {key} in Chart.yaml")
    start, end = value.span("value")
    return value["value"], (index, offset + start, offset + end)


def version_parts(version):
    parts = tuple(map(int, version.split(".")))
    return parts + (0,) * (3 - len(parts))


def updated_chart(original, version, digest):
    lines = original.splitlines(keepends=True)
    content = [line for line in lines if line.strip() and not line.lstrip().startswith("#")]
    for i, line in enumerate(content):
        marker = re.fullmatch(r"(---|\.\.\.)(?:[ \t]+#.*)?[ \t]*", line.rstrip("\r\n"))
        if marker and i != (0 if marker[1] == "---" else len(content) - 1):
            raise ValueError("expected one YAML document in Chart.yaml")

    indices = range(len(lines))
    header, offset = unique_field(lines, indices, 0, "annotations")
    if not re.fullmatch(r"(?:[ \t]+#.*)?[ \t]*", lines[header][offset:].rstrip("\r\n")):
        raise ValueError("expected a block mapping for annotations in Chart.yaml")

    children = []
    for i in range(header + 1, len(lines)):
        line = lines[i]
        if not line.strip() or line.lstrip().startswith("#"):
            continue
        if not line.startswith(" "):
            break
        children.append(i)
    if not children:
        raise ValueError("empty annotations in Chart.yaml")
    indent = len(lines[children[0]]) - len(lines[children[0]].lstrip(" "))
    if any(not lines[i].startswith(" " * indent) for i in children):
        raise ValueError("inconsistent indentation in Chart.yaml annotations")

    pin = unique_field(lines, children, indent, DIGEST_KEY)
    old_digest, digest_span = scalar(lines, pin, DIGEST, DIGEST_KEY)
    app = unique_field(lines, indices, 0, "appVersion")
    old_version, app_span = scalar(lines, app, STABLE, "appVersion")
    chart = unique_field(lines, indices, 0, "version")
    chart_version, chart_span = scalar(lines, chart, PATCH_VERSION, "version")

    if version_parts(version) < version_parts(old_version):
        raise ValueError(f"refusing to downgrade from {old_version} to {version}")
    if (version, digest) == (old_version, old_digest):
        return original

    base, patch = chart_version.rsplit(".", 1)
    next_chart = f"{base}.{int(patch) + 1}"
    for (line, start, end), replacement in (
        (app_span, version), (digest_span, digest), (chart_span, next_chart)
    ):
        lines[line] = lines[line][:start] + replacement + lines[line][end:]
    return "".join(lines)


def update(path, version, digest):
    if not re.fullmatch(STABLE, version):
        raise ValueError("VERSION must contain two or three dot-separated decimal numbers")
    if not re.fullmatch(DIGEST, digest):
        raise ValueError("DIGEST must be sha256: followed by 64 lowercase hex digits")

    # The chart inode changes on replacement. Lock the directory across read and write.
    directory = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
    try:
        fcntl.flock(directory, fcntl.LOCK_EX)
        original = path.read_bytes().decode("utf-8")
        updated = updated_chart(original, version, digest)
        if updated == original:
            return
        mode = stat.S_IMODE(path.stat().st_mode)
        with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as staged:
            try:
                staged.write(updated.encode("utf-8"))
                staged.flush()
                os.fchmod(staged.fileno(), mode)
                os.replace(staged.name, path)
            finally:
                Path(staged.name).unlink(missing_ok=True)
    finally:
        os.close(directory)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("version", metavar="VERSION", help="stable image tag, e.g. 2.63")
    parser.add_argument("digest", metavar="DIGEST", help="published sha256 manifest digest")
    args = parser.parse_args()
    try:
        update(CHART, args.version, args.digest)
    except (OSError, ValueError) as error:
        parser.exit(1, f"{parser.prog}: {error}\n")


if __name__ == "__main__":
    main()
