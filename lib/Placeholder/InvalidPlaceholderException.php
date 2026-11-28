<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Placeholder;

/**
 * A file starts with the placeholder magic but its header is not valid:
 * damaged, truncated, forged, or signed with a different key.
 *
 * Callers must fail closed: never serve such a file's raw bytes as content,
 * and never treat its object as unreferenced.
 */
class InvalidPlaceholderException extends \RuntimeException {
}
