#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Run the integration tests inside the development container.
# Extra arguments go to PHPUnit, e.g. --filter LifecycleTest
# NCTIER_MODEL_SEED and NCTIER_MODEL_STEPS are passed on to the model-based test,
# NCTIER_OPTIONAL_GROUPFOLDERS=1 skips the group folder tests without the app,
# NCTIER_ENCRYPTION=1 runs EncryptionTest, which switches encryption on for good.
set -euo pipefail
# Git Bash on Windows would rewrite container paths like /var/www/html.
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")"

env_args=()
for var in NCTIER_MODEL_SEED NCTIER_MODEL_STEPS NCTIER_OPTIONAL_GROUPFOLDERS NCTIER_ENCRYPTION; do
	if [ -n "${!var:-}" ]; then
		env_args+=(-e "$var=${!var}")
	fi
done

exec docker compose exec -T ${env_args[@]+"${env_args[@]}"} -u www-data -w /var/www/html/custom_apps/nctier nextcloud \
	php vendor/bin/phpunit -c tests/phpunit.integration.xml "$@"
