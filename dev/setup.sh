#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Start the development environment and install the app.
set -euo pipefail
# Git Bash on Windows would rewrite container paths like /var/www/html.
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")"

docker compose up -d

occ() { docker compose exec -T -u www-data nextcloud php occ "$@"; }

echo "Waiting for Nextcloud to finish installing..."
installed=no
for _ in $(seq 1 180); do
	if occ status --output=json 2>/dev/null | grep -q '"installed":true'; then
		installed=yes
		break
	fi
	sleep 2
done
if [ "$installed" != yes ]; then
	echo "Nextcloud did not finish installing. Last log lines:" >&2
	docker compose logs --tail 40 nextcloud >&2
	exit 1
fi

occ app:enable nctier
# Circles fails on full file-system setups for users created by the tests.
occ app:disable circles || true
occ background:cron
occ config:system:set nctier.testing --value=true --type=boolean
occ config:system:set loglevel --value=1 --type=integer
occ config:system:set filelocking.enabled --value=true --type=boolean
occ status

echo
echo "Nextcloud: http://localhost:8080 (admin / admin)"
