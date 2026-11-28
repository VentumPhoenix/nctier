<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

/**
 * The local file changed while nctier was working on it. The operation was
 * abandoned without touching the file; it is retried later.
 */
class ConcurrentModificationException extends \RuntimeException {
}
