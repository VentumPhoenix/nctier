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

git archive --format=tar --prefix=nctier/ "$ref" \
	appinfo css img js l10n lib templates \
	tools/nctier-restore.py \
	CHANGELOG.md LICENSE README.md SECURITY.md docs \
	| gzip -9 -n > "$out/$name"

# The archive must hold the app, and nothing from development.
listing="$(tar -tzf "$out/$name")"
for required in nctier/appinfo/info.xml nctier/appinfo/routes.php nctier/lib/AppInfo/Application.php \
	nctier/templates/admin.php nctier/js/admin.js nctier/css/admin.css nctier/img/app.svg \
	nctier/js/nctier-files.js nctier/l10n/de.json nctier/l10n/de.js; do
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
