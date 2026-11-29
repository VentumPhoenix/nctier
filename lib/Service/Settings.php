<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\AppInfo\Application;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCP\IAppConfig;

/**
 * Typed access to the app configuration with the defaults from
 * docs/design.md, section 12.
 *
 * Values are stored as strings so that `occ config:app:set nctier <key> --value=…`
 * works without type flags.
 */
class Settings {
	public const MODE_OFF = 'off';
	public const MODE_DRY_RUN = 'dry-run';
	public const MODE_ACTIVE = 'active';

	private const GIB = 1024 * 1024 * 1024;
	private const MIB = 1024 * 1024;

	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}

	public function mode(): string {
		$mode = $this->get('mode', self::MODE_OFF);
		return in_array($mode, [self::MODE_OFF, self::MODE_DRY_RUN, self::MODE_ACTIVE], true) ? $mode : self::MODE_OFF;
	}

	public function setMode(string $mode): void {
		if (!in_array($mode, [self::MODE_OFF, self::MODE_DRY_RUN, self::MODE_ACTIVE], true)) {
			throw new \InvalidArgumentException('Unknown mode ' . $mode);
		}
		$this->set('mode', $mode);
	}

	/** @return list<string> */
	/** @return list<string> MIME types, MIME groups ("image/*") and file name endings ("*.iso") */
	public function mimeTypes(): array {
		return $this->getList('mimetypes', FileTypes::defaultPatterns());
	}

	public function minSizeBytes(): int {
		return max(PlaceholderFormat::MIN_FILE_SIZE, $this->getInt('min_size_kib', 1024) * 1024);
	}

	public function minAgeDays(): int {
		return max(1, $this->getInt('min_age_days', 60));
	}

	/** @return list<string> glob patterns relative to the user's files folder */
	public function excludedPaths(): array {
		return $this->getList('exclude_paths', []);
	}

	/** @return list<string> */
	public function excludedUsers(): array {
		return $this->getList('exclude_users', []);
	}

	/** @return list<string> empty means everybody */
	public function includedGroups(): array {
		return $this->getList('include_groups', []);
	}

	/** @return list<string> */
	public function excludedGroups(): array {
		return $this->getList('exclude_groups', []);
	}

	public function previewsBeforeTiering(): bool {
		return $this->getBool('previews_before_tiering', true);
	}

	/** "HH:MM" or '' for no restriction */
	public function windowStart(): string {
		return $this->getTime('window_start', '01:00');
	}

	public function windowEnd(): string {
		return $this->getTime('window_end', '07:00');
	}

	public function uploadLimitBytesPerSecond(): int {
		return max(0, $this->getInt('upload_kibps', 0)) * 1024;
	}

	public function downloadLimitBytesPerSecond(): int {
		return max(0, $this->getInt('download_kibps', 0)) * 1024;
	}

	public function maxBytesPerRun(): int {
		return max(self::MIB, $this->getInt('max_mib_per_run', 50 * 1024) * self::MIB);
	}

	public function settleSeconds(): int {
		return max(0, $this->getInt('settle_seconds', 900));
	}

	public function recallOnAccess(): bool {
		return $this->getBool('recall_on_access', true);
	}

	public function cacheBudgetBytes(): int {
		return max(0, $this->getInt('cache_budget_mib', 20 * 1024)) * self::MIB;
	}

	public function cacheTtlDays(): int {
		return max(1, $this->getInt('cache_ttl_days', 30));
	}

	public function minFreeBytes(): int {
		return max(0, $this->getInt('min_free_mib', 10 * 1024)) * self::MIB;
	}

	public function gcRetentionDays(): int {
		return max(0, $this->getInt('gc_retention_days', 30));
	}

	public function remoteTrashDays(): int {
		return max(0, $this->getInt('remote_trash_days', 30));
	}

	public function neverDelete(): bool {
		return $this->getBool('never_delete', false);
	}

	/** May users keep their own files and folders local (design §8.5)? */
	public function allowUserPins(): bool {
		return $this->getBool('allow_user_pins', true);
	}

	public function readOnlyStore(): bool {
		return $this->getBool('read_only_store', false);
	}

	public function useFilesystemAtime(): bool {
		return $this->getBool('use_fs_atime', true);
	}

	public function storeId(): ?string {
		$id = $this->get('store_id', '');
		return $id === '' ? null : $id;
	}

	public function setStoreId(?string $storeId): void {
		if ($storeId === null) {
			$this->appConfig->deleteKey(Application::APP_ID, 'store_id');
			return;
		}
		$this->set('store_id', $storeId);
	}

	public function storeConfigJson(): string {
		return $this->appConfig->getValueString(Application::APP_ID, 'store_config', '', true);
	}

	public function setStoreConfigJson(string $json): void {
		$this->appConfig->setValueString(Application::APP_ID, 'store_config', $json, true, true);
	}

	/** Fault injection for tests; only honoured when config.php has 'nctier.testing' => true. */
	public function faultPoints(): string {
		return $this->get('fault_points', '');
	}

	public function get(string $key, string $default): string {
		return $this->appConfig->getValueString(Application::APP_ID, $key, $default);
	}

	public function set(string $key, string $value): void {
		$this->appConfig->setValueString(Application::APP_ID, $key, $value);
	}

	private function getInt(string $key, int $default): int {
		$value = trim($this->get($key, (string)$default));
		return preg_match('/^-?\d+$/', $value) === 1 ? (int)$value : $default;
	}

	private function getBool(string $key, bool $default): bool {
		$value = strtolower(trim($this->get($key, $default ? 'yes' : 'no')));
		return match ($value) {
			'1', 'yes', 'true', 'on' => true,
			'0', 'no', 'false', 'off' => false,
			default => $default,
		};
	}

	private function getTime(string $key, string $default): string {
		$value = trim($this->get($key, $default));
		if ($value === '') {
			return '';
		}
		return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : $default;
	}

	/**
	 * Lists are stored as JSON arrays or comma-separated strings.
	 *
	 * @param list<string> $default
	 * @return list<string>
	 */
	private function getList(string $key, array $default): array {
		$raw = trim($this->get($key, ''));
		if ($raw === '') {
			return $default;
		}
		if ($raw[0] === '[') {
			$decoded = json_decode($raw, true);
			if (is_array($decoded)) {
				return array_values(array_filter(array_map('strval', $decoded), static fn (string $s): bool => trim($s) !== ''));
			}
			return $default;
		}
		return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $s): bool => $s !== ''));
	}
}
