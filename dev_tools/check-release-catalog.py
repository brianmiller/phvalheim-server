#!/usr/bin/env python3
"""Check a release issue's four catalog receipts before building or promoting the stable image."""
import argparse
import json
import re
import subprocess
import sys

REPO = 'brianmiller/phvalheim-server'
DIGEST_PATTERN = r'sha256:[0-9a-f]{64}'
CATALOGS = ('Portainer', 'TrueNAS', 'Unraid Community Apps', 'Helm / Kubernetes')
HEADER = ('catalog', 'target / final manifest', 'owner', 'evidence and remaining action')


def cells(line):
    return [part.strip() for part in re.split(r'(?<!\\)\|', line.strip().removeprefix('|').removesuffix('|'))]


def receipt_rows(body):
    # A pasted example in a code fence or an HTML comment is not a receipt.
    body = re.sub(r'<!--.*?(?:-->|\Z)', '', body, flags=re.S)
    lines = body.splitlines()
    fence = None
    tables = []
    for i, line in enumerate(lines):
        marker = re.match(r'^ {0,3}(`{3,}|~{3,})(.*)$', line)
        if marker:
            run, tail = marker.groups()
            if fence is None:
                fence = run
            elif run.startswith(fence) and not tail.strip():
                fence = None
            continue
        if fence or tuple(c.casefold() for c in cells(line)) != HEADER:
            continue
        if i + 1 >= len(lines):
            continue
        separator = cells(lines[i + 1])
        if len(separator) != 4 or not all(re.fullmatch(r':?-{3,}:?', c) for c in separator):
            continue
        rows = []
        for row in lines[i + 2:]:
            if '|' not in row:
                break
            rows.append(cells(row))
        tables.append(rows)
    if len(tables) != 1:
        raise ValueError('include exactly one Markdown receipt table with the header and divider from issue #163')
    return tables[0]


def substantive(evidence):
    if re.search(r'https?://[^\s)>]+|(?<!\w)#[1-9][0-9]*\b', evidence):
        return True
    words = set(re.findall(r'[a-z0-9]+', evidence.lower()))
    filler = {'a', 'acceptance', 'action', 'after', 'an', 'and', 'available', 'awaiting',
              'be', 'build', 'confirmed', 'determined', 'digest', 'done', 'evidence',
              'final', 'in', 'later', 'n', 'na', 'no', 'none', 'not', 'pending',
              'placeholder', 'provided', 'started', 'status', 'tba', 'tbd', 'the',
              'to', 'todo', 'unknown', 'upstream', 'yet'}
    return len(words) >= 2 and bool(words - filler)


def check(body, version, digest=None):
    seen = set()
    expected_digest = digest
    target_pattern = re.escape(version) + rf'(?:\s*[/@]\s*(?:({DIGEST_PATTERN})|(?i:pending(?: final digest)?)))?'
    for row in receipt_rows(body):
        if len(row) != 4:
            raise ValueError('use four cells per receipt and escape literal pipes as \\|')
        catalog, target, owner, evidence = row
        if catalog not in CATALOGS:
            raise ValueError(f'use a separate row named exactly for each catalog: {", ".join(CATALOGS)}')
        if catalog in seen:
            raise ValueError(f'{catalog}: combine the duplicate receipts into one row')
        seen.add(catalog)
        # GitHub renders inline code around the version or digest in the model table.
        target = re.sub(r'`([^`]+)`', r'\1', target)
        match = re.fullmatch(target_pattern, target)
        if not match:
            raise ValueError(f'{catalog}: set the target to {version}, optionally followed by / Pending final digest or / sha256:<64 hex digits>')
        pinned = match.group(1)
        if pinned is not None:
            if expected_digest is not None and pinned != expected_digest:
                raise ValueError(f'{catalog}: receipt pins {pinned}, expected {expected_digest}')
            expected_digest = pinned
        if not re.fullmatch(r'@(?=[a-zA-Z0-9-]{1,39}$)[a-zA-Z0-9]+(?:-[a-zA-Z0-9]+)*', owner):
            raise ValueError(f'{catalog}: name the responsible GitHub user as @login')
        if not substantive(evidence):
            raise ValueError(f'{catalog}: describe a specific planned action, record validation evidence, or link the relevant PR')
    missing = [catalog for catalog in CATALOGS if catalog not in seen]
    if missing:
        raise ValueError(f'add a receipt row for {", ".join(missing)}')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('version', metavar='VERSION')
    parser.add_argument('issue', metavar='ISSUE')
    parser.add_argument('--digest', metavar='sha256:HEX',
                        help='check pinned receipts against the candidate manifest immediately before live promotion. '
                             'Fill missing or pending digests with the published manifest digest after publication.')
    args = parser.parse_args()
    if args.digest is not None and not re.fullmatch(DIGEST_PATTERN, args.digest):
        parser.error('--digest requires sha256: followed by 64 lowercase hex digits')
    if not re.fullmatch(r'[0-9]+(?:\.[0-9]+)+', args.version):
        parser.error('supply the bare numeric release version, e.g. 2.63')
    if not re.fullmatch(r'[1-9][0-9]*', args.issue):
        parser.error('supply a positive GitHub issue number, e.g. 163')

    url = f'https://github.com/{REPO}/issues/{args.issue}'
    try:
        output = subprocess.check_output(
            ['gh', 'issue', 'view', args.issue, '--repo', f'github.com/{REPO}', '--json', 'url,body'],
            timeout=30, encoding='utf-8',
        )
        issue = json.loads(output)
        if not isinstance(issue, dict) or issue.get('url') != url or not isinstance(issue.get('body'), str):
            raise ValueError('check the issue number and confirm gh returned the canonical issue URL and body')
        check(issue['body'], args.version, args.digest)
    except (OSError, subprocess.SubprocessError):
        sys.exit(f'Cannot read {url}. Check that gh is installed, GitHub is reachable, and gh has access to the issue.')
    except (UnicodeError, json.JSONDecodeError):
        sys.exit(f'Invalid response for {url}. Check gh access and retry.')
    except ValueError as error:
        sys.exit(f'{url}: {error}.')
    print(f'{REPO}#{args.issue}: all four catalog receipts present for {args.version}')


if __name__ == '__main__':
    main()
