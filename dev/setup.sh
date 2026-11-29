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

# The entrypoint keeps writing config.php for a moment after the
# installation finished; it is done once Apache answers.
for _ in $(seq 1 60); do
	if docker compose exec -T nextcloud curl -fsS http://localhost/status.php 2>/dev/null | grep -q '"installed":true'; then
		break
	fi
	sleep 2
done

# The tests make OpenSSH penalise the Nextcloud container (sftp-no-penalties.sh).
docker compose exec -T sftp-shell sh -s /config/sshd/sshd_config 'pkill -HUP -x sshd.pam' < sftp-no-penalties.sh
docker compose exec -T sftp-jail sh -s /etc/ssh/sshd_config 'kill -HUP 1' < sftp-no-penalties.sh

# Test settings live in their own config file (Nextcloud merges
# config/*.config.php). Adding a file cannot race with the entrypoint's
# rewrites of config.php.
docker compose cp nctier-dev.config.php nextcloud:/var/www/html/config/nctier-dev.config.php
docker compose exec -T nextcloud chown www-data:www-data /var/www/html/config/nctier-dev.config.php

# appinfo/info.xml names the Nextcloud releases nctier is tested with; the
# early-warning runs against newer ones enable it all the same.
if ! occ app:enable nctier; then
	echo "nctier does not declare support for this Nextcloud release; enabling it anyway for testing"
	occ app:enable --force nctier
fi
# Trust the CA of the HTTPS front of the S3 server (Caddy creates it at start).
for _ in $(seq 1 30); do
	if docker compose exec -T s3-tls test -f /data/caddy/pki/authorities/local/root.crt; then
		break
	fi
	sleep 1
done
docker compose exec -T s3-tls cat /data/caddy/pki/authorities/local/root.crt | docker compose exec -T nextcloud sh -c 'cat > /tmp/s3-tls-root.crt'
occ security:certificates:import /tmp/s3-tls-root.crt
# Local external storages are wrapped and swept too; the tests mount some.
occ app:enable files_external
# Group folders: cold files moved or copied into one must keep working. For a
# development release of Nextcloud the app may not exist yet.
if ! { occ app:install groupfolders || occ app:enable groupfolders; }; then
	if [ "${NCTIER_OPTIONAL_GROUPFOLDERS:-0}" != 1 ]; then
		echo "Group folders could not be installed" >&2
		exit 1
	fi
	echo "Group folders are not available; their tests will be skipped"
fi
# Circles fails on full file-system setups for users created by the tests.
occ app:disable circles || true
occ background:cron
occ config:system:get nctier.testing
occ status

echo
echo "Nextcloud: http://localhost:${NEXTCLOUD_PORT:-8080} (admin / admin)"
