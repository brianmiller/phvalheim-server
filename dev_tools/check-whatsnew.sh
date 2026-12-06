#!/bin/bash
# Release gate: the version being shipped MUST have release notes for the admin UI's
# "What's New" modal.
#
# Without this, the modal silently shows nothing on an upgrade -- the operator gets no
# indication anything changed, which is the exact failure the modal exists to prevent.
# A missing entry is invisible at runtime, so it has to be caught here.
#
# Run: ./dev_tools/check-whatsnew.sh [--stable]

if [[ $# -gt 1 || ( $# -eq 1 && $1 != --stable ) ]]; then
	echo "Usage: $0 [--stable]" >&2
	exit 2
fi

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
NOTES="$REPO/container/nginx/www/includes/whatsnew.php"
DOCKERFILE="$REPO/Dockerfile"

version=$(grep -oP 'ENV phvalheimVersion=\K.*' "$DOCKERFILE" | tr -d '"' | tr -d "'" | head -1)
if [ -z "$version" ]; then
	echo "FAIL  could not read phvalheimVersion from $DOCKERFILE"
	exit 1
fi

if [ ! -f "$NOTES" ]; then
	echo "FAIL  $NOTES is missing"
	exit 1
fi

if ! php -l "$NOTES" > /dev/null 2>&1; then
	echo "FAIL  $NOTES is not valid PHP"
	php -l "$NOTES"
	exit 1
fi

# Check the entry and the first-upgrade modal against the same version.
php /dev/stdin "$NOTES" "$version" "$@" <<'PHP'
<?php
require $argv[1];
$version = $argv[2];
$notes = whatsNewNotes();
if (!isset($notes[$version])) {
	fwrite(STDERR, "FAIL  no What's New entry for v$version\n");
	fwrite(STDERR, "      Add one to $argv[1] before releasing:\n");
	fwrite(STDERR, "          '$version' => ['What changed, in one sentence an operator can act on.'],\n");
	exit(1);
}

$items = array_filter(array_map("trim", (array)$notes[$version]), function ($item) {
	return $item !== "";
});
$count = count($items);
if ($count === 0) {
	fwrite(STDERR, "FAIL  the What's New entry for v$version is empty\n");
	exit(1);
}

$shown = whatsNewSince("", $version);
if (!isset($shown[$version])) {
	fwrite(STDERR, "FAIL  whatsNewSince() does not surface v$version to a first-time upgrader\n");
	exit(1);
}

if (($argv[3] ?? '') === '--stable') {
	$unstable = '~: (?:dev|rc) \b
		| \b (?:dev(?:elopment)?|unstable) [\s-]+ (?:build|image|release|version) s? \b
		| \b (?:build|image|release|version) \s+ is \s+ unstable \b
		| \b not \s+ (?:a \s+)? stable \b
		| \b (?:pre[\s-]?release|release[\s-]+candidate) s? \b ~ixu';
	foreach ($shown[$version] as $item) {
		$text = html_entity_decode(strip_tags($item), ENT_QUOTES | ENT_HTML5, "UTF-8");
		if (preg_match($unstable, $text, $match)) {
			fwrite(STDERR, "FAIL  v$version stable release notes contain \"$match[0]\"\n");
			exit(1);
		}
	}
}

echo "PASS  v$version has $count What's New item(s), and they render on upgrade\n";
PHP
