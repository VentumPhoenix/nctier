<?php

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Extra Nextcloud configuration for the development and test environment.
 * dev/setup.sh copies it to config/nctier-dev.config.php once the
 * installation is complete; as a separate file it cannot be lost to a
 * concurrent rewrite of config.php by the container's entrypoint.
 */
$CONFIG = [
	// Enables fault injection for the crash-safety tests. Never set this in production.
	'nctier.testing' => true,
	'loglevel' => 1,
	'filelocking.enabled' => true,
];
