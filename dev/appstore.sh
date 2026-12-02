#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# The maintainer's steps for the Nextcloud App Store (docs/releasing.md). The
# key and the certificate live in ~/.nextcloud/certificates/, where the App
# Store documentation puts them; the key never leaves that folder.
#
#   dev/appstore.sh request            create the key and the certificate request (nctier.csr)
#   dev/appstore.sh register           check the certificate Nextcloud signed (nctier.crt) and
#                                      print what https://apps.nextcloud.com/developer/apps/new asks for
#   dev/appstore.sh release <version>  check a published release and print the download link and
#                                      signature that https://apps.nextcloud.com/developer/apps/releases/new
#                                      asks for; with APPSTORE_TOKEN set, upload it instead
set -euo pipefail

app=nctier
repository=VentumPhoenix/nctier
dir="${NCTIER_CERTIFICATES:-$HOME/.nextcloud/certificates}"
key="$dir/$app.key"
csr="$dir/$app.csr"
crt="$dir/$app.crt"

fail() {
	echo "$*" >&2
	exit 1
}

needKey() {
	[ -f "$key" ] || fail "No key at $key: run dev/appstore.sh request first"
}

case "${1:-}" in
request)
	[ -e "$key" ] && fail "$key exists already; it is not replaced"
	mkdir -p "$dir"
	chmod 700 "$dir" 2>/dev/null || true
	# Git Bash on Windows would take /CN=… for a path.
	if ! (umask 077 && MSYS2_ARG_CONV_EXCL=/CN= openssl req -nodes -newkey rsa:4096 -keyout "$key" -out "$csr" -subj "/CN=$app" 2>"$dir/openssl.log"); then
		cat "$dir/openssl.log" >&2
		rm -f "$key" "$csr" "$dir/openssl.log"
		fail "openssl could not create the key and the request"
	fi
	rm -f "$dir/openssl.log"
	echo "Key:                 $key"
	echo "                     secret: whoever has it can publish releases of $app. Keep a copy somewhere safe."
	echo "Certificate request: $csr"
	echo "                     goes to https://github.com/nextcloud/app-certificate-requests as $app/$app.csr"
	;;
register)
	needKey
	[ -f "$crt" ] || fail "No certificate at $crt: save the one Nextcloud signed there"
	[ "$(openssl x509 -in "$crt" -noout -pubkey)" = "$(openssl pkey -in "$key" -pubout)" ] \
		|| fail "$crt does not belong to $key"
	openssl x509 -in "$crt" -noout -subject | grep -Eq "CN ?= ?$app\$" || fail "$crt is not issued for $app"
	echo "Certificate (paste all of it):"
	cat "$crt"
	echo
	echo "Signature:"
	printf '%s' "$app" | openssl dgst -sha512 -sign "$key" | openssl base64
	;;
release)
	version="${2:-}"
	[ -n "$version" ] || fail "Which version? For example: dev/appstore.sh release 0.1.0-beta.6"
	needKey
	archive="$app-$version.tar.gz"
	download="https://github.com/$repository/releases/download/v$version/$archive"
	work="$(mktemp -d)"
	trap 'rm -rf "$work"' EXIT
	gh release download "v$version" --repo "$repository" --pattern "$archive*" --dir "$work" >/dev/null \
		|| fail "No release v$version with $archive on GitHub"
	(cd "$work" && sha256sum --quiet -c "$archive.sha256") || fail "$archive does not match its published SHA-256"
	(cd "$work" && tar -xzf "$archive" "$app/appinfo/info.xml")
	grep -q "<version>$version</version>" "$work/$app/appinfo/info.xml" || fail "$archive is not version $version"
	if [ -f "$crt" ]; then
		[ "$(openssl x509 -in "$crt" -noout -pubkey)" = "$(openssl pkey -in "$key" -pubout)" ] \
			|| fail "$crt does not belong to $key"
	fi
	signature="$(openssl dgst -sha512 -sign "$key" "$work/$archive" | openssl base64 -A)"
	if [ -z "${APPSTORE_TOKEN:-}" ]; then
		echo "Download:  $download"
		echo "Nightly:   no"
		echo "Signature: $signature"
		exit 0
	fi
	status="$(curl -sS -o "$work/answer" -w '%{http_code}' -X POST https://apps.nextcloud.com/api/v1/apps/releases \
		-H "Authorization: Token $APPSTORE_TOKEN" -H "Content-Type: application/json" \
		--data "{\"download\": \"$download\", \"signature\": \"$signature\", \"nightly\": false}")"
	case "$status" in
	200 | 201) echo "Version $version is in the App Store." ;;
	*) fail "The App Store answered $status: $(cat "$work/answer")" ;;
	esac
	;;
*)
	sed -n '5,14p' "$0" | sed 's/^# \{0,1\}//'
	exit 1
	;;
esac
