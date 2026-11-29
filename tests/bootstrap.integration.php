<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Integration tests run inside a real Nextcloud installation, with the app in
// <nextcloud>/custom_apps/nctier or <nextcloud>/apps/nctier.
define('PHPUNIT_RUN', 1);

$serverRoot = getenv('NEXTCLOUD_ROOT') ?: dirname(__DIR__, 3);
if (!is_file($serverRoot . '/lib/base.php')) {
	fwrite(STDERR, "Nextcloud not found at $serverRoot (set NEXTCLOUD_ROOT)\n");
	exit(1);
}
require_once $serverRoot . '/lib/base.php';
require_once __DIR__ . '/../vendor/autoload.php';

if (!\OCP\Server::get(\OCP\App\IAppManager::class)->isEnabledForUser('nctier')) {
	fwrite(STDERR, "The nctier app is not enabled\n");
	exit(1);
}
// The crash-safety tests rely on fault injection, which only works in test mode.
if (!\OCP\Server::get(\OCP\IConfig::class)->getSystemValueBool('nctier.testing', false)) {
	fwrite(STDERR, "config.php must contain 'nctier.testing' => true (occ config:system:set nctier.testing --value=true --type=boolean)\n");
	exit(1);
}
\OC_App::loadApp('nctier');
