<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store;

/**
 * Connection settings of the configured store. Persisted as one sensitive
 * app-config value, which Nextcloud encrypts at rest.
 */
final class StoreConfig {
	public const TYPES = ['local', 'sftp', 's3'];
	private const SECRET_KEYS = ['password', 'privateKey', 'secretKey'];

	/**
	 * @param array<string, string|int|bool> $options
	 */
	public function __construct(
		public readonly string $type,
		public readonly array $options,
	) {
		if (!in_array($type, self::TYPES, true)) {
			throw new \InvalidArgumentException('Unknown store type ' . $type);
		}
	}

	public static function fromJson(string $json): self {
		$data = json_decode($json, true);
		if (!is_array($data) || !is_string($data['type'] ?? null) || !is_array($data['options'] ?? null)) {
			throw new \InvalidArgumentException('Invalid store configuration');
		}
		return new self($data['type'], $data['options']);
	}

	public function toJson(): string {
		return json_encode(['type' => $this->type, 'options' => $this->options], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	}

	public function string(string $key, string $default = ''): string {
		$value = $this->options[$key] ?? $default;
		return is_scalar($value) ? (string)$value : $default;
	}

	public function int(string $key, int $default): int {
		$value = $this->options[$key] ?? $default;
		return is_numeric($value) ? (int)$value : $default;
	}

	public function bool(string $key, bool $default): bool {
		$value = $this->options[$key] ?? $default;
		if (is_bool($value)) {
			return $value;
		}
		return in_array(strtolower((string)$value), ['1', 'yes', 'true', 'on'], true);
	}

	/**
	 * @param array<string, string|int|bool> $changes
	 */
	public function with(array $changes): self {
		return new self($this->type, array_merge($this->options, $changes));
	}

	/**
	 * Options without secrets, for display and logs.
	 *
	 * @return array<string, string|int|bool>
	 */
	public function redacted(): array {
		$options = $this->options;
		foreach (self::SECRET_KEYS as $key) {
			if (isset($options[$key]) && $options[$key] !== '') {
				$options[$key] = '***';
			}
		}
		return $options;
	}
}
