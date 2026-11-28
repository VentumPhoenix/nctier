<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Stream;

/**
 * The local file changed while it was being read for upload.
 * The upload must be discarded; the file is simply tried again later.
 */
class SourceChangedException extends \RuntimeException {
}
