<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Stream;

/**
 * Opens sequential read streams on one remote object at arbitrary offsets.
 */
interface RangeReader {
	/**
	 * @return resource a stream that yields the object's bytes from $offset to the end
	 * @throws \OCA\NcTier\Store\StoreException
	 */
	public function openAt(int $offset);
}
