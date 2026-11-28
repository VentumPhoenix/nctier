<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store;

/** The store cannot be reached right now (network, NAS offline, authentication). */
class StoreUnavailableException extends StoreException {
}
