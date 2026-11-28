<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Placeholder;

/**
 * Encodes and decodes the 4 KiB header block at the start of every placeholder.
 *
 * Layout (format version 1):
 *
 *   MAGIC                      "\x00\xffNCTIER-PLACEHOLDER/1\n"
 *   notice                     human-readable ASCII text, ends with "\n"
 *   "--\n"
 *   JSON line                  compact JSON object, ends with "\n"
 *   "mac:" <64 hex> "\n"       HMAC-SHA256 over every byte before "mac:"
 *   NUL padding                up to HEADER_SIZE
 *
 * The rest of the file (HEADER_SIZE .. size) is a hole and carries no data.
 * See docs/design.md, section 4.
 */
final class PlaceholderFormat {
	public const MAGIC = "\x00\xffNCTIER-PLACEHOLDER/1\n";
	public const HEADER_SIZE = 4096;
	/** Files below this size are never tiered, so they can never be placeholders. */
	public const MIN_FILE_SIZE = 65536;
	public const FORMAT_VERSION = 1;

	private const NOTICE = "This file is a placeholder created by the Nextcloud app \"nctier\".\n"
		. "Its content is kept in cold storage (for example on a NAS) and is safe.\n"
		. "Nextcloud serves the real content while the nctier app is enabled.\n"
		. "Do not edit, copy, move or delete this file outside of Nextcloud.\n"
		. "See https://github.com/VentumPhoenix/nctier for details.\n";
	private const SEPARATOR = "--\n";
	private const MAC_PREFIX = 'mac:';
	/** The JSON line and the notice must fit well inside the header block. */
	private const MAX_SIGNED_LENGTH = 3072;

	private const FIELDS = ['v', 'store', 'key', 'size', 'sha256', 'md5', 'mtime', 'created'];

	public function __construct(
		private readonly string $hmacKey,
	) {
		if (strlen($hmacKey) < 32) {
			throw new \InvalidArgumentException('HMAC key must be at least 32 bytes');
		}
	}

	/**
	 * Does this byte string start with the placeholder magic?
	 * Needs at least strlen(MAGIC) bytes to answer "yes".
	 */
	public static function hasMagic(string $bytes): bool {
		return strncmp($bytes, self::MAGIC, strlen(self::MAGIC)) === 0;
	}

	public static function magicLength(): int {
		return strlen(self::MAGIC);
	}

	/**
	 * @return string exactly HEADER_SIZE bytes
	 */
	public function encode(Placeholder $placeholder): string {
		$json = json_encode([
			'v' => self::FORMAT_VERSION,
			'store' => $placeholder->storeId,
			'key' => $placeholder->objectKey,
			'size' => $placeholder->size,
			'sha256' => $placeholder->sha256,
			'md5' => $placeholder->md5,
			'mtime' => $placeholder->mtime,
			'created' => $placeholder->created,
		], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

		$signed = self::MAGIC . self::NOTICE . self::SEPARATOR . $json . "\n";
		if (strlen($signed) > self::MAX_SIGNED_LENGTH) {
			throw new \LogicException('Placeholder header too long');
		}
		$header = $signed . self::MAC_PREFIX . hash_hmac('sha256', $signed, $this->hmacKey) . "\n";

		return str_pad($header, self::HEADER_SIZE, "\0");
	}

	/**
	 * Parse and authenticate a header block.
	 *
	 * @param string $block the first HEADER_SIZE bytes of the file
	 * @throws InvalidPlaceholderException if the block starts with the magic
	 *                                     but is not a valid, authentic header
	 * @throws \InvalidArgumentException if the block does not start with the magic
	 */
	public function decode(string $block): Placeholder {
		if (!self::hasMagic($block)) {
			throw new \InvalidArgumentException('Not a placeholder');
		}
		if (strlen($block) !== self::HEADER_SIZE) {
			throw new InvalidPlaceholderException('Header block has ' . strlen($block) . ' bytes instead of ' . self::HEADER_SIZE);
		}

		// The notice ends with "\n", so the separator line is "\n--\n".
		$separator = strpos($block, "\n" . self::SEPARATOR, strlen(self::MAGIC) - 1);
		if ($separator === false || $separator > self::MAX_SIGNED_LENGTH) {
			throw new InvalidPlaceholderException('Header separator not found');
		}
		$jsonStart = $separator + 1 + strlen(self::SEPARATOR);
		$jsonEnd = strpos($block, "\n", $jsonStart);
		if ($jsonEnd === false || $jsonEnd > self::MAX_SIGNED_LENGTH) {
			throw new InvalidPlaceholderException('Header metadata line not terminated');
		}
		$signedLength = $jsonEnd + 1;
		$signed = substr($block, 0, $signedLength);

		// Only ASCII text is allowed in the signed part after the magic.
		if (preg_match('/[^\x0a\x20-\x7e]/', substr($signed, strlen(self::MAGIC))) === 1) {
			throw new InvalidPlaceholderException('Header contains unexpected bytes');
		}

		$macLine = substr($block, $signedLength, strlen(self::MAC_PREFIX) + 64 + 1);
		if (preg_match('/^' . self::MAC_PREFIX . '([0-9a-f]{64})\n$/', $macLine, $matches) !== 1) {
			throw new InvalidPlaceholderException('Header MAC line malformed');
		}
		$paddingStart = $signedLength + strlen($macLine);
		if (strspn($block, "\0", $paddingStart) !== self::HEADER_SIZE - $paddingStart) {
			throw new InvalidPlaceholderException('Header padding is not empty');
		}

		$expected = hash_hmac('sha256', $signed, $this->hmacKey);
		if (!hash_equals($expected, $matches[1])) {
			throw new InvalidPlaceholderException('Header MAC does not match (damaged, forged or signed with another key)');
		}

		try {
			$data = json_decode(substr($block, $jsonStart, $jsonEnd - $jsonStart), true, 4, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new InvalidPlaceholderException('Header metadata is not valid JSON', 0, $e);
		}
		if (!is_array($data)) {
			throw new InvalidPlaceholderException('Header metadata is not an object');
		}
		$keys = array_keys($data);
		sort($keys);
		$expectedKeys = self::FIELDS;
		sort($expectedKeys);
		if ($keys !== $expectedKeys) {
			throw new InvalidPlaceholderException('Header metadata has unexpected fields');
		}
		if ($data['v'] !== self::FORMAT_VERSION) {
			throw new InvalidPlaceholderException('Unsupported placeholder format version');
		}
		foreach (['store', 'key', 'sha256', 'md5'] as $field) {
			if (!is_string($data[$field])) {
				throw new InvalidPlaceholderException('Header field ' . $field . ' must be a string');
			}
		}
		foreach (['size', 'mtime', 'created'] as $field) {
			if (!is_int($data[$field])) {
				throw new InvalidPlaceholderException('Header field ' . $field . ' must be an integer');
			}
		}

		try {
			return new Placeholder(
				$data['store'],
				$data['key'],
				$data['size'],
				$data['sha256'],
				$data['md5'],
				$data['mtime'],
				$data['created'],
			);
		} catch (\InvalidArgumentException $e) {
			throw new InvalidPlaceholderException('Header metadata invalid: ' . $e->getMessage(), 0, $e);
		}
	}
}
