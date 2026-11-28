#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Run the integration tests inside the development container.
# Extra arguments go to PHPUnit, e.g. --filter LifecycleTest
set -euo pipefail
# Git Bash on Windows would rewrite container paths like /var/www/html.
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")"
exec docker compose exec -T -u www-data -w /var/www/html/custom_apps/nctier nextcloud \
	php vendor/bin/phpunit -c tests/phpunit.integration.xml "$@"
