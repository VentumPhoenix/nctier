#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Browser tests (tests/e2e) against the development instance: prepares files
# with tests/Integration/E2eFixtureTest.php, runs Playwright in a container on
# the same Docker network, and removes the test user again.
set -euo pipefail
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")"

PLAYWRIGHT_IMAGE=mcr.microsoft.com/playwright:v1.49.1-noble
occ() { docker compose exec -T -u www-data nextcloud php occ "$@"; }

# The welcome wizard would cover the page of a user's first login.
occ app:disable firstrunwizard >/dev/null 2>&1 || true

cleanup() {
	for user in e2e-user e2e-user-de; do
		occ user:delete "$user" >/dev/null 2>&1 || true
	done
}
trap cleanup EXIT

NCTIER_E2E=1 docker compose exec -T -e NCTIER_E2E=1 -u www-data -w /var/www/html/custom_apps/nctier nextcloud \
	php vendor/bin/phpunit -c tests/phpunit.integration.xml --filter E2eFixtureTest

network=$(docker inspect --format '{{range $name, $_ := .NetworkSettings.Networks}}{{$name}} {{end}}' "$(docker compose ps -q nextcloud)" | awk '{print $1}')
repo=$(cd .. && pwd -W 2>/dev/null || pwd)
docker run --rm --network "$network" -e NC_URL=http://nextcloud -e NCTIER_SCREENSHOTS="${NCTIER_SCREENSHOTS:-}" \
	-v "$repo/tests/e2e:/e2e" -w /e2e "$PLAYWRIGHT_IMAGE" \
	sh -c 'npm install --no-audit --no-fund --silent && npx playwright test "$@"' -- "$@"
