#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Takes the screenshots of the documentation (docs/screenshots) in the
# development instance, with the browser tests' files (tests/e2e/docs.spec.mjs).
# Use the instance of the newest Nextcloud release, e.g.
#   COMPOSE_PROJECT_NAME=nctier-nc35 NEXTCLOUD_IMAGE=nextcloud:35-apache dev/screenshots.sh
set -euo pipefail
cd "$(dirname "$0")"

NCTIER_SCREENSHOTS=1 ./test-e2e.sh docs.spec.mjs
mkdir -p ../docs/screenshots
cp ../tests/e2e/results/screenshots/*.png ../docs/screenshots/
ls -l ../docs/screenshots
