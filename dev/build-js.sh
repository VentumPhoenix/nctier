#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Rebuild js/nctier-files.js (the Files app integration) from src/ with the
# locked dependencies, in a Node container: nothing to install locally.
set -euo pipefail
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")/.."
repo=$(pwd -W 2>/dev/null || pwd)
docker run --rm -v "$repo:/app" -w /app node:22-alpine \
	sh -c 'npm ci --no-audit --no-fund && npm run build'
