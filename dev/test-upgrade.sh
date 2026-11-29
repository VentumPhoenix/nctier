#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Upgrade test: installs a published release (default: the latest one that
# is not this checkout's version) in a
# Nextcloud of its own, makes files cold with it, switches to this checkout,
# runs occ upgrade, and checks that nothing was lost and that the new version
# works on the old data. Uses only commands the old release has.
#
#   dev/test-upgrade.sh [<release tag>]
#
# Needs the GitHub CLI (gh) to download the release. The instance stays up
# for a look (http://localhost:8082); remove it with
#   COMPOSE_PROJECT_NAME=nctier-upgrade docker compose -f dev/docker-compose.yml down -v
set -euo pipefail
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")"
export COMPOSE_PROJECT_NAME=nctier-upgrade NEXTCLOUD_PORT="${NEXTCLOUD_PORT:-8082}"

version="$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' ../appinfo/info.xml | head -n 1)"
tag="${1:-$(gh release list --limit 20 --json tagName --jq "[.[] | select(.tagName != \"v$version\")][0].tagName")}"
release="../build/upgrade/$tag"
rm -rf "$release"
mkdir -p "$release"
gh release download "$tag" --pattern 'nctier-*.tar.gz*' --dir "$release"
(cd "$release" && sha256sum -c nctier-*.tar.gz.sha256)
tar -xzf "$release"/nctier-*.tar.gz -C "$release"

occ() { docker compose exec -T -u www-data nextcloud php occ "$@"; }
# Runs in /var/www/html of the container.
in_nextcloud() { docker compose exec -T -u www-data nextcloud sh -c "$1"; }
fail() {
	echo "UPGRADE TEST FAILED: $*" >&2
	exit 1
}

user=upgrade-user
password=Upgrade-Password-77x
files="data/$user/files"
cold=(Photos/a.jpg Photos/b.jpg Archive/c.zip)

echo "== Nextcloud with nctier $tag"
docker compose down -v --remove-orphans >/dev/null 2>&1 || true
NCTIER_SOURCE="$release/nctier" ./setup.sh
occ app:list --shipped=false | grep -q "nctier: ${tag#v}" || fail "nctier $tag is not the installed version"

echo "== Files made cold with $tag"
docker compose exec -T -u www-data -e OC_PASS="$password" nextcloud php occ user:add --password-from-env "$user"
occ files:scan "$user" >/dev/null
in_nextcloud "mkdir -p $files/Photos $files/Archive
	head -c 300000 /dev/urandom > $files/Photos/a.jpg
	head -c 700000 /dev/urandom > $files/Photos/b.jpg
	head -c 500000 /dev/urandom > $files/Archive/c.zip
	head -c 100000 /dev/urandom > $files/notes.txt"
before="$(in_nextcloud "cd $files && sha256sum ${cold[*]} notes.txt")"
# Old, and not read since: the release counts file system access times as use.
in_nextcloud "touch -d '30 days ago' $files/Photos/* $files/Archive/* $files/notes.txt"
occ files:scan "$user" >/dev/null
in_nextcloud "mkdir -p /srv/nas/upgrade"
occ config:app:set nctier settle_seconds --value=0
occ config:app:set nctier min_age_days --value=1
# The files are smaller than the default minimum of 1 MiB.
occ config:app:set nctier min_size_kib --value=64
occ config:app:set nctier previews_before_tiering --value=no
occ config:app:set nctier mimetypes --value='image/*,video/*,application/zip'
occ nctier:store:configure --type=local --path=/srv/nas/upgrade
occ nctier:store:init
occ config:app:set nctier mode --value=active
occ nctier:tier --force
occ nctier:tier --force
for path in "${cold[@]}"; do
	in_nextcloud "head -c 64 $files/$path | grep -aq NCTIER-PLACEHOLDER" || fail "$path is not cold before the upgrade"
done

echo "== Upgrade to this checkout"
NCTIER_SOURCE= docker compose up -d --force-recreate nextcloud
for _ in $(seq 1 60); do
	if occ status --output=json 2>/dev/null | grep -q '"installed":true'; then
		break
	fi
	sleep 2
done
occ upgrade
occ app:list --shipped=false | grep -q "nctier: $version" || fail "nctier was not upgraded to $version"

echo "== Checks"
[ "$(occ config:app:get nctier mode)" = active ] || fail "the mode was not kept"
[ "$(occ config:app:get nctier mimetypes)" = 'image/*,video/*,application/zip' ] || fail "the file types were not kept"
[ "$(occ config:app:get nctier min_size_kib)" = 64 ] || fail "the minimum size was not kept"
occ nctier:status
for path in "${cold[@]}"; do
	in_nextcloud "head -c 64 $files/$path | grep -aq NCTIER-PLACEHOLDER" || fail "$path is not cold after the upgrade"
done
after="$(in_nextcloud "cd $files && for f in ${cold[*]} notes.txt; do curl -sf -u $user:$password http://localhost/remote.php/dav/files/$user/\$f | sha256sum | sed \"s|-\$|\$f|\"; done")"
[ "$before" = "$after" ] || fail "content changed: $(diff <(echo "$before") <(echo "$after"))"
propfind='<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns"><d:prop><nc:nctier-state/></d:prop></d:propfind>'
states="$(docker compose exec -T -u www-data nextcloud curl -sf -u "$user:$password" -X PROPFIND -H 'Depth: 1' --data "$propfind" "http://localhost/remote.php/dav/files/$user/Photos")"
[ "$(grep -o '<nc:nctier-state>cold</nc:nctier-state>' <<<"$states" | wc -l)" -eq 2 ] || fail "the Files app does not see the cold files: $states"
occ nctier:sweep
occ nctier:audit
echo
echo "Upgrade from $tag to $version: nothing lost, everything works."
