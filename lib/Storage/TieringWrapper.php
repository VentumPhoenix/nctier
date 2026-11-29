<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Storage;

use OC\Files\Filesystem;
use OC\Files\Storage\Local;
use OC\Files\Storage\Wrapper\Encryption;
use OC\Files\Storage\Wrapper\Jail;
use OC\Files\Storage\Wrapper\Wrapper;
use OCA\NcTier\Placeholder\InvalidPlaceholderException;
use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCA\NcTier\Service\TieringContext;
use OCP\Files\Storage\IStorage;

/**
 * Serves placeholders from the remote store (docs/design.md, section 6).
 *
 * Everything that only looks at metadata passes through unchanged: a
 * placeholder already has the original size and mtime. Only operations that
 * read or preserve *content* check whether the file is a placeholder.
 */
class TieringWrapper extends Wrapper {
	private TieringContext $tiering;
	private bool $isRootStorage;

	/**
	 * @param array{storage: IStorage, nctier: TieringContext, nctier_root?: bool} $parameters
	 */
	public function __construct(array $parameters) {
		parent::__construct($parameters);
		$this->tiering = $parameters['nctier'];
		$this->isRootStorage = (bool)($parameters['nctier_root'] ?? false);
	}

	/**
	 * Is the wrapped storage the physical storage itself? Only then may this
	 * wrapper write placeholders directly, because no inner wrapper (quota,
	 * ACL) would be bypassed.
	 */
	public function isDirectlyLocal(): bool {
		return $this->getWrapperStorage() instanceof Local;
	}

	/**
	 * The tiering wrapper below a storage of the Files app (a home folder, a
	 * share, a group folder), and the path in it: no database query.
	 *
	 * @return array{0: TieringWrapper, 1: string}|null
	 */
	public static function below(IStorage $storage, string $path): ?array {
		while ($storage instanceof Wrapper && !$storage instanceof self) {
			if ($storage instanceof Jail) {
				$path = $storage->getUnjailedPath($path);
			}
			$storage = $storage->getWrapperStorage();
		}
		return $storage instanceof self ? [$storage, $path] : null;
	}

	/**
	 * The file's path on the server's file system.
	 */
	public function physicalPath(string $path): string {
		$physical = $this->getWrapperStorage()->getLocalFile($path);
		if (!is_string($physical) || $physical === '') {
			throw new \RuntimeException('No local path for ' . $path);
		}
		return $physical;
	}

	/**
	 * @throws InvalidPlaceholderException for a damaged placeholder
	 */
	public function probe(string $path): ?Placeholder {
		if ($this->isExcludedPath($path)) {
			return null;
		}
		$inner = $this->getWrapperStorage();
		$size = $inner->filesize($path);
		if (!is_int($size) || $size < PlaceholderFormat::MIN_FILE_SIZE) {
			return null;
		}
		$handle = $inner->fopen($path, 'r');
		if (!is_resource($handle)) {
			return null;
		}
		try {
			return $this->tiering->placeholders()->readFromHandle($handle, $size);
		} finally {
			fclose($handle);
		}
	}

	public function fopen(string $path, string $mode) {
		$plain = str_replace(['b', 't'], '', $mode);
		if ($plain === 'r') {
			return $this->openForReading($path, $mode);
		}
		if (in_array($plain, ['w', 'w+', 'x', 'x+'], true)) {
			// The content is replaced; a placeholder disappears naturally.
			return parent::fopen($path, $mode);
		}
		// r+, a, a+, c, c+ keep existing bytes: a partial write must never
		// land in a placeholder, so bring the content back first.
		$placeholder = $this->probeOrReport($path);
		if ($placeholder === false) {
			return false;
		}
		if ($placeholder !== null && !$this->tiering->recallNow($this, $path, $placeholder)) {
			return false;
		}
		return parent::fopen($path, $mode);
	}

	public function file_get_contents(string $path): string|false {
		$placeholder = $this->probeOrReport($path);
		if ($placeholder === false) {
			return false;
		}
		if ($placeholder === null) {
			return parent::file_get_contents($path);
		}
		$handle = $this->tiering->openCold($this, $path, $placeholder);
		if (!is_resource($handle)) {
			return false;
		}
		$data = stream_get_contents($handle);
		fclose($handle);
		if (!is_string($data) || strlen($data) !== $placeholder->size) {
			return false;
		}
		return $data;
	}

	public function hash(string $type, string $path, bool $raw = false): string|false {
		$placeholder = $this->probeOrReport($path);
		if ($placeholder === false) {
			return false;
		}
		if ($placeholder === null) {
			return parent::hash($type, $path, $raw);
		}
		$known = match (strtolower($type)) {
			'sha256' => $placeholder->sha256,
			'md5' => $placeholder->md5,
			default => null,
		};
		if ($known !== null) {
			return $raw ? (string)hex2bin($known) : $known;
		}
		$handle = $this->tiering->openCold($this, $path, $placeholder);
		if (!is_resource($handle)) {
			return false;
		}
		$context = hash_init($type);
		$length = hash_update_stream($context, $handle);
		fclose($handle);
		if ($length !== $placeholder->size) {
			return false;
		}
		return hash_final($context, $raw);
	}

	public function getLocalFile(string $path): string|false {
		$placeholder = $this->probeOrReport($path);
		if ($placeholder === false) {
			return false;
		}
		if ($placeholder === null) {
			return parent::getLocalFile($path);
		}
		// Callers read the returned path directly, so it must hold real content.
		// A preview only needs to read it once: it gets a temporary copy, and
		// the file stays cold.
		if (!$this->tiering->isPreviewRequest() && $this->tiering->recallNow($this, $path, $placeholder)) {
			return parent::getLocalFile($path);
		}
		return $this->tiering->temporaryCopy($this, $path, $placeholder);
	}

	public function copy(string $source, string $target): bool {
		$inner = $this->getWrapperStorage();
		if (!$this->isDirectlyLocal()) {
			// Inner wrappers enforce quota/permissions; let them do the copy.
			// Placeholders are copied byte for byte and stay valid (design §6.3).
			return parent::copy($source, $target);
		}
		if ($inner->is_dir($source)) {
			return $this->copyDirectory($source, $target);
		}
		$placeholder = $this->probeOrReport($source);
		if ($placeholder === false) {
			return false;
		}
		if ($placeholder === null) {
			return parent::copy($source, $target);
		}
		return $this->tiering->copyOnWrite($this->physicalPath($source), $this->physicalPath($target), $placeholder, $this, $target);
	}

	public function copyFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath, bool $preserveMtime = false): bool {
		if ($sourceStorage === $this) {
			return $this->copy($sourceInternalPath, $targetInternalPath);
		}
		$sourcePhysical = $this->isDirectlyLocal() ? self::rawSourcePath($sourceStorage, $sourceInternalPath) : null;
		if ($sourcePhysical === null) {
			// A stream copy that reads through the source's wrappers, which
			// serve placeholders correctly.
			return $this->getWrapperStorage()->copyFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath, $preserveMtime);
		}
		// Local would copy the physical file directly. Do the same, but keep
		// placeholders sparse instead of writing gigabytes of zeros.
		return $this->copyPhysical($sourcePhysical, $targetInternalPath);
	}

	/**
	 * Mirrors Common::copy() for directories, recursing through this wrapper
	 * so nested placeholders are copied as placeholders.
	 */
	private function copyDirectory(string $source, string $target): bool {
		$inner = $this->getWrapperStorage();
		if ($inner->file_exists($target)) {
			$removed = $inner->is_dir($target) ? $inner->rmdir($target) : $inner->unlink($target);
			if (!$removed) {
				return false;
			}
		}
		$handle = $inner->opendir($source);
		if (!is_resource($handle)) {
			return false;
		}
		try {
			if (!$inner->mkdir($target)) {
				return false;
			}
			while (($entry = readdir($handle)) !== false) {
				if (Filesystem::isIgnoredDir($entry)) {
					continue;
				}
				if (!$this->copy($source . '/' . $entry, $target . '/' . $entry)) {
					return false;
				}
			}
		} finally {
			closedir($handle);
		}
		return true;
	}

	/**
	 * Mirrors Local::copyFromStorage()'s direct copy (Local('/')->copy()).
	 */
	private function copyPhysical(string $sourcePhysical, string $targetPath): bool {
		// Same test as Local::copy() (follows symlinks like Local does).
		if (is_dir($sourcePhysical)) {
			return $this->copyPhysicalDirectory($sourcePhysical, $targetPath);
		}

		try {
			$placeholder = $this->tiering->placeholders()->readFromPath($sourcePhysical);
		} catch (InvalidPlaceholderException $e) {
			$this->tiering->reportDamaged($this, $sourcePhysical, $e);
			return false;
		}
		$targetPhysical = $this->physicalPath($targetPath);
		if ($placeholder !== null) {
			return $this->tiering->copyOnWrite($sourcePhysical, $targetPhysical, $placeholder, $this, $targetPath);
		}
		return $this->tiering->rawCopy($sourcePhysical, $targetPhysical);
	}

	private function copyPhysicalDirectory(string $sourcePhysical, string $targetPath): bool {
		$inner = $this->getWrapperStorage();
		if ($inner->file_exists($targetPath)) {
			$removed = $inner->is_dir($targetPath) ? $inner->rmdir($targetPath) : $inner->unlink($targetPath);
			if (!$removed) {
				return false;
			}
		}
		$entries = scandir($sourcePhysical);
		if ($entries === false || !$inner->mkdir($targetPath)) {
			return false;
		}
		foreach ($entries as $entry) {
			if (Filesystem::isIgnoredDir($entry)) {
				continue;
			}
			if (!$this->copyPhysical($sourcePhysical . '/' . $entry, $targetPath . '/' . $entry)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The physical source path, if and only if Local::copyFromStorage() would
	 * copy the physical file directly (see Local::canDoCrossStorageMove() in
	 * Nextcloud 31). Returns null where Local would do a stream copy.
	 */
	private static function rawSourcePath(IStorage $sourceStorage, string $sourcePath): ?string {
		if (!$sourceStorage->instanceOfStorage(Local::class)
			|| $sourceStorage->instanceOfStorage('OCA\GroupFolders\ACL\ACLStorageWrapper')
			|| $sourceStorage->instanceOfStorage('OCA\FilesAccessControl\StorageWrapper')
			|| $sourceStorage->instanceOfStorage(Encryption::class)) {
			return null;
		}
		while ($sourceStorage->instanceOfStorage(Jail::class)) {
			/** @var Jail $sourceStorage */
			$sourcePath = $sourceStorage->getUnjailedPath($sourcePath);
			$sourceStorage = $sourceStorage->getUnjailedStorage();
		}
		/** @var Local $sourceStorage */
		return $sourceStorage->getSourcePath($sourcePath);
	}

	/**
	 * @return resource|false
	 */
	private function openForReading(string $path, string $mode) {
		$handle = parent::fopen($path, $mode);
		if (!is_resource($handle) || $this->isExcludedPath($path)) {
			return $handle;
		}
		$stat = fstat($handle);
		if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] < PlaceholderFormat::MIN_FILE_SIZE) {
			return $handle;
		}
		try {
			$placeholder = $this->tiering->placeholders()->readFromHandle($handle, (int)$stat['size']);
		} catch (InvalidPlaceholderException $e) {
			fclose($handle);
			$this->tiering->reportDamaged($this, $path, $e);
			return false;
		}
		if ($placeholder === null) {
			if (fseek($handle, 0) === 0) {
				return $handle;
			}
			fclose($handle);
			return parent::fopen($path, $mode);
		}
		fclose($handle);
		return $this->tiering->openCold($this, $path, $placeholder);
	}

	/**
	 * @return Placeholder|null|false false if the file is a damaged placeholder
	 */
	private function probeOrReport(string $path): Placeholder|null|false {
		try {
			return $this->probe($path);
		} catch (InvalidPlaceholderException $e) {
			$this->tiering->reportDamaged($this, $path, $e);
			return false;
		}
	}

	private function isExcludedPath(string $path): bool {
		// Previews, avatars and app data never become placeholders.
		return $this->isRootStorage && str_starts_with($path, 'appdata_');
	}
}
