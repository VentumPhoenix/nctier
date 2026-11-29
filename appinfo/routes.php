<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
	'routes' => [
		['name' => 'admin#status', 'url' => '/api/status', 'verb' => 'GET'],
		['name' => 'admin#saveSettings', 'url' => '/api/settings', 'verb' => 'POST'],
		['name' => 'admin#saveStore', 'url' => '/api/store', 'verb' => 'POST'],
		['name' => 'admin#testStore', 'url' => '/api/store/test', 'verb' => 'POST'],
		['name' => 'admin#hostKey', 'url' => '/api/store/host-key', 'verb' => 'POST'],
		['name' => 'admin#keyPair', 'url' => '/api/store/key-pair', 'verb' => 'POST'],
		['name' => 'admin#initStore', 'url' => '/api/store/init', 'verb' => 'POST'],
		['name' => 'admin#dryRun', 'url' => '/api/dry-run', 'verb' => 'POST'],
		['name' => 'files#state', 'url' => '/api/files/{fileId}', 'verb' => 'GET', 'requirements' => ['fileId' => '\d+']],
		['name' => 'files#setPinned', 'url' => '/api/files/{fileId}/pin', 'verb' => 'PUT', 'requirements' => ['fileId' => '\d+']],
		['name' => 'files#recall', 'url' => '/api/files/{fileId}/recall', 'verb' => 'POST', 'requirements' => ['fileId' => '\d+']],
	],
];
