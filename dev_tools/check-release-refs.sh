#!/bin/bash
# Check the public release announcements against the version built by the Dockerfile.
# For a prerelease the README may still announce the previous stable release as Latest.
case "${1:-}" in
    ""|--prerelease) ;;
    *) echo "usage: $0 [--prerelease]" >&2; exit 2 ;;
esac

cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." || exit 1
exec python3 - "${1:-}" <<'PY'
from pathlib import Path
import re
import sys


def read(path):
    try:
        return Path(path).read_text(encoding="utf-8")
    except OSError as error:
        sys.exit(f"FAIL  {error}")


def page(path):
    # Commented-out announcements and fenced examples are not displayed callouts.
    return re.sub(r"<!--.*?-->|^(`{3,}|~{3,})[^\n]*\n.*?^\1[ \t]*$", "",
                  read(path), flags=re.MULTILINE | re.DOTALL)


def markdown_links(text):
    prose = re.sub(r"(`+)[^\n]*?\1", "", text)
    return re.findall(r"(?<![!\\\\])\[([^\]\n]+)\]\(([^)\n]+)\)", prose)


def check(label, passed):
    if not passed:
        failures.append(label)
    print(f"{'PASS' if passed else 'FAIL'}  {label}")


setting = re.search(r"""^ENV[ \t]+phvalheimVersion=["']?([^"'\s]+)["']?[ \t]*$""",
                    read("Dockerfile"), re.MULTILINE)
if not setting:
    sys.exit("FAIL  could not read phvalheimVersion from Dockerfile")
version = setting[1]
notes_base = "https://github.com/brianmiller/phvalheim-server/releases/tag/v"
notes_url = notes_base + version
prerelease = sys.argv[1] == "--prerelease"
readme = page("README.md")
landing = page("website/docs/index.md")
guide = page("website/docs/host/updating.md")
failures = []

if prerelease:
    correct_notes = sum(url == notes_url for _, url in markdown_links(readme)) == 1
else:
    latest = re.findall(r"^>[ \t]*\*\*Latest:([^\n]*)", readme, re.MULTILINE)
    callout = latest[0] if len(latest) == 1 else ""
    heading = re.match(r"\s*(\S+)\s+—\s+([^*\s].*?)\*\*", callout)
    check(f"README.md Latest callout announces {version} with a release summary",
          heading and heading[1] == version)
    correct_notes = [url for label, url in markdown_links(callout)
                     if label.lower() == "release notes"] == [notes_url]
check(f"README.md links the v{version} release notes", correct_notes)

badges = re.findall(r'^<span class="phv-release">New in ([^\s<]+)(?=\s|</span>)',
                   landing, re.MULTILINE)
check(f"landing page carries a 'New in {version}' callout",
      badges == [version] and len(re.findall(r"\bNew in [0-9]", landing)) == 1)
notes_links = [(label, url) for label, url in markdown_links(landing)
               if re.search(r"\b(?:pre)?release notes\b", label, re.I) or url.startswith(notes_base)]
kind = r"(?:pre)?release" if prerelease else "release"
notes_label = rf"(?:read the )?(?:{re.escape(version)} )?{kind} notes"
check(f"landing page links the v{version} release notes",
      len(notes_links) == 1 and notes_links[0][1] == notes_url
      and re.fullmatch(notes_label, notes_links[0][0], re.I))

image = "theoriginalbrian/phvalheim-server"
if prerelease:
    tag = "rc"
    examples = re.findall(r"`([^`\n]*)`", guide)
    correct_example = sum(example in {":rc", image + ":rc"} for example in examples) == 1
else:
    tag = version
    # Match the example at the point where the guide tells operators which tag to use.
    examples = re.findall(r"^Use (?:`theoriginalbrian/phvalheim-server:latest`[^\n`]*?such as )?"
                          r"`((?:theoriginalbrian/phvalheim-server)?:[^`\n]+)`", guide, re.MULTILINE)
    correct_example = len(examples) == 1 and examples[0] in {":" + tag, image + ":" + tag}
check(f"updating guide uses :{tag} as its example tag", correct_example)

operator_notes = re.findall(r"^\*\*For ([^:\n]+):\*\*", guide, re.MULTILINE)
check(f"updating guide has a 'For {version}:' note for operators",
      operator_notes[:1] == [version] and operator_notes.count(version) == 1)

if failures:
    sys.exit(f"FAIL  update the public references for {version} before releasing")
print(f"OK    public references all name {version}")
PY
