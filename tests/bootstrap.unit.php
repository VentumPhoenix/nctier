<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Unit tests run without Nextcloud: only code that does not depend on the
// server (placeholder format, streams, stores, pure policy logic) is tested here.
require_once __DIR__ . '/../vendor/autoload.php';

error_reporting(E_ALL);
