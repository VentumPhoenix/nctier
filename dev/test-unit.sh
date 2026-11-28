#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Run the unit tests in a clean PHP container (default PHP 8.1, the lowest
# version Nextcloud 31 supports): PHP_VERSION=8.3 dev/test-unit.sh
set -euo pipefail
# Git Bash on Windows would rewrite container paths.
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.."

root="$(pwd)"
if command -v cygpath >/dev/null 2>&1; then
	root="$(cygpath -m "$root")"
fi

if [ ! -d vendor ]; then
	docker run --rm -v "$root:/app" -w /app composer:2 install --no-interaction --no-progress
fi

# Tests run on a copy inside the container: sparse-file checks need a Linux
# file system, not a host bind mount.
docker run --rm -v "$root:/src:ro" "php:${PHP_VERSION:-8.1}-cli" \
	sh -c 'cp -r /src /tmp/app && cd /tmp/app && php vendor/bin/phpunit -c tests/phpunit.unit.xml "$@"' -- "$@"
