#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Build the release archive from a committed state:
# build/artifacts/nctier-<version>.tar.gz, with the single top-level folder
# nctier/ that the App Store requires, plus its SHA-256. Only what Nextcloud
# needs at runtime goes in: no tests, no development environment, no
# Composer packages (Nextcloud autoloads the app from lib/).
#
#   dev/build-release.sh [<git ref>]        default: HEAD
#
# With NCTIER_SIGNING_KEY=<path of the App Store private key> it also writes
# the signature the App Store expects (<archive>.sig, base64 SHA-512).
#
# The App Store shows the release notes from CHANGELOG.md in the archive: for
# a version like 1.2.0 the section "## 1.2.0", for a pre-release like
# 1.2.0-beta.1 the section "## [Unreleased]". The archive of a pre-release
# therefore carries its section under that heading, with its version and date
# as the first line; the repository keeps "## <version> — <date>". The build
# stops if the App Store would show other notes than the release's.
set -euo pipefail
cd "$(dirname "$0")/.."

ref="${1:-HEAD}"
version="$(git show "$ref:appinfo/info.xml" | sed -n 's:.*<version>\(.*\)</version>.*:\1:p' | head -n 1)"
if [ -z "$version" ]; then
	echo "No <version> in appinfo/info.xml at $ref" >&2
	exit 1
fi

out=build/artifacts
name="nctier-$version.tar.gz"
mkdir -p "$out"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

# The release notes: the section "## <version> — <date>" of CHANGELOG.md.
git show "$ref:CHANGELOG.md" > "$work/CHANGELOG.repo.md"
released="$(awk -v v="$version" 'index($0, "## " v " ") == 1 { print $NF; exit }' "$work/CHANGELOG.repo.md")"
awk -v v="$version" '
	index($0, "## " v " ") == 1 { found = 1; next }
	found && /^## / { exit }
	found { print }
' "$work/CHANGELOG.repo.md" > "$work/notes.md"
if [ -z "$released" ] || ! grep -q '[^[:space:]]' "$work/notes.md"; then
	echo "CHANGELOG.md has no section \"## $version — <date>\"" >&2
	exit 1
fi

mkdir "$work/archive"
case "$version" in
*-*)
	awk -v v="$version" -v released="$released" '
		!done && index($0, "## " v " ") == 1 {
			print "## [Unreleased]"
			print ""
			print "Version " v ", released " released "."
			done = 1
			next
		}
		{ print }
	' "$work/CHANGELOG.repo.md" > "$work/archive/CHANGELOG.md"
	{ echo "Version $version, released $released."; cat "$work/notes.md"; } > "$work/expected.md"
	shown=Unreleased
	;;
*)
	cp "$work/CHANGELOG.repo.md" "$work/archive/CHANGELOG.md"
	cp "$work/notes.md" "$work/expected.md"
	shown="$version"
	;;
esac

# What the App Store shows, read the way its parser reads the file
# (parse_changelog() in nextcloud/appstore): a line "## [Unreleased]", or
# "## " followed by a version number, opens a section; every other line
# belongs to the section opened last.
awk -v want="$shown" '
	/^## \[Unreleased\]/ { current = "Unreleased"; next }
	match($0, /^## \[?v?[0-9]+\.[0-9]+(\.[0-9]+)?/) {
		current = substr($0, RSTART, RLENGTH)
		sub(/^## \[?v?/, "", current)
		next
	}
	current == want { print }
' "$work/archive/CHANGELOG.md" > "$work/shown.md"
trim() { sed -e '/[^[:space:]]/,$!d' "$1" | tac | sed -e '/[^[:space:]]/,$!d' | tac; }
if ! diff <(trim "$work/expected.md") <(trim "$work/shown.md") > "$work/difference"; then
	echo "The App Store would not show the release notes of $version as they are:" >&2
	cat "$work/difference" >&2
	exit 1
fi

git archive --format=tar --prefix=nctier/ --add-file="$work/archive/CHANGELOG.md" "$ref" \
	appinfo css img js l10n lib templates \
	tools/nctier-restore.py \
	LICENSE README.md SECURITY.md docs \
	| gzip -9 -n > "$out/$name"

# The archive must hold the app, and nothing from development.
listing="$(tar -tzf "$out/$name")"
for required in nctier/appinfo/info.xml nctier/appinfo/routes.php nctier/lib/AppInfo/Application.php \
	nctier/templates/admin.php nctier/js/admin.js nctier/css/admin.css nctier/img/app.svg \
	nctier/js/nctier-files.js nctier/l10n/de.json nctier/l10n/de.js nctier/CHANGELOG.md; do
	if ! grep -qx "$required" <<<"$listing"; then
		echo "Missing in the archive: $required" >&2
		exit 1
	fi
done
if grep -E '^nctier/(tests|dev|vendor|legacy|\.github)/' <<<"$listing"; then
	echo "Development files ended up in the archive" >&2
	exit 1
fi

(
	cd "$out"
	if command -v sha256sum >/dev/null 2>&1; then
		sha256sum "$name" > "$name.sha256"
	else
		shasum -a 256 "$name" > "$name.sha256"
	fi
)

if [ -n "${NCTIER_SIGNING_KEY:-}" ]; then
	openssl dgst -sha512 -sign "$NCTIER_SIGNING_KEY" "$out/$name" | openssl base64 -A > "$out/$name.sig"
fi

echo "$out/$name"
