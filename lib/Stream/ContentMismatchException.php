<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Stream;

/**
 * A remote object was read from start to end and its bytes are not the
 * content its placeholder describes. SSH and TLS rule out damage in transit,
 * so the object on the store is damaged.
 */
final class ContentMismatchException extends \RuntimeException {
}
