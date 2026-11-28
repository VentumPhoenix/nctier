<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Placeholder;

/**
 * Identity of the remote object a placeholder stands for.
 *
 * Every field is covered by the header HMAC (see PlaceholderFormat). An
 * instance can only be constructed with valid values, so code holding a
 * Placeholder never has to re-validate it.
 */
final class Placeholder {
	public const STORE_ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
	public const OBJECT_KEY_PATTERN = '/^[0-9a-f]{32}$/';

	public function __construct(
		public readonly string $storeId,
		public readonly string $objectKey,
		public readonly int $size,
		public readonly string $sha256,
		public readonly string $md5,
		public readonly int $mtime,
		public readonly int $created,
	) {
		if (preg_match(self::STORE_ID_PATTERN, $storeId) !== 1) {
			throw new \InvalidArgumentException('Invalid store id');
		}
		if (preg_match(self::OBJECT_KEY_PATTERN, $objectKey) !== 1) {
			throw new \InvalidArgumentException('Invalid object key');
		}
		if ($size < PlaceholderFormat::MIN_FILE_SIZE) {
			throw new \InvalidArgumentException('File too small for a placeholder: ' . $size);
		}
		if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
			throw new \InvalidArgumentException('Invalid SHA-256');
		}
		if (preg_match('/^[0-9a-f]{32}$/', $md5) !== 1) {
			throw new \InvalidArgumentException('Invalid MD5');
		}
		if ($mtime < 0 || $created < 0) {
			throw new \InvalidArgumentException('Invalid timestamp');
		}
	}

	public function sameObjectAs(Placeholder $other): bool {
		return $this->storeId === $other->storeId
			&& $this->objectKey === $other->objectKey
			&& $this->size === $other->size
			&& $this->sha256 === $other->sha256;
	}
}
