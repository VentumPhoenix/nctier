<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Store\ObjectPaths;
use OCA\NcTier\Store\RemoteStore;
use OCP\IConfig;

/**
 * Detects a second Nextcloud instance using the same store under the same
 * identity, typically a clone of production (design §9.6). Its garbage
 * collector would delete objects production still needs.
 *
 * Every garbage-collection run writes a random nonce to the store and
 * remembers it. Finding a nonce we did not write means somebody else is
 * writing too.
 */
class InstanceHeartbeat {
	private const SETTING = 'heartbeat_nonce';

	public function __construct(
		private readonly Settings $settings,
		private readonly IConfig $config,
	) {
	}

	/**
	 * @return string|null null if fine, otherwise why garbage collection must not run
	 */
	public function conflict(RemoteStore $store): ?string {
		$raw = $store->readFile($this->path());
		if ($raw === null) {
			return null;
		}
		$data = json_decode($raw, true);
		$theirs = is_array($data) && is_string($data['nonce'] ?? null) ? $data['nonce'] : '';
		$ours = $this->settings->get(self::SETTING, '');
		if ($ours !== '' && hash_equals($ours, $theirs)) {
			return null;
		}
		return sprintf(
			'Another Nextcloud instance with the same identity is using this store (heartbeat from %s at %s). '
			. 'If this instance was cloned or its database restored, confirm with "occ nctier:sweep --confirm-instance".',
			is_array($data) ? (string)($data['host'] ?? '?') : '?',
			is_array($data) ? (string)($data['at'] ?? '?') : '?',
		);
	}

	public function beat(RemoteStore $store): void {
		$nonce = bin2hex(random_bytes(16));
		$store->writeFile($this->path(), json_encode([
			'nonce' => $nonce,
			'at' => gmdate('c'),
			'host' => gethostname() ?: '?',
		], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
		$this->settings->set(self::SETTING, $nonce);
	}

	private function path(): string {
		$instance = preg_replace('/[^A-Za-z0-9_-]/', '', $this->config->getSystemValueString('instanceid', 'unknown'));
		return ObjectPaths::INSTANCES . '/' . ($instance === '' ? 'unknown' : $instance) . '.json';
	}
}
