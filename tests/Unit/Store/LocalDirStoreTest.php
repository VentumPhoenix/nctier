<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit\Store;

use OCA\NcTier\Store\Local\LocalDirStore;
use OCA\NcTier\Store\ObjectPaths;
use OCA\NcTier\Store\StoreException;
use OCA\NcTier\Store\StoreUnavailableException;
use OCA\NcTier\Store\UploadSource;
use OCA\NcTier\Store\VerificationFailedException;
use OCA\NcTier\Stream\ObjectReadStream;
use OCA\NcTier\Stream\SourceChangedException;
use OCA\NcTier\Tests\Unit\TempDirTrait;
use PHPUnit\Framework\TestCase;

final class LocalDirStoreTest extends TestCase {
	use TempDirTrait;

	private LocalDirStore $store;
	private string $source;

	protected function setUp(): void {
		$root = $this->tempDir() . '/nas';
		mkdir($root);
		$this->store = new LocalDirStore($root);
		$this->store->initializeLayout();
		$this->source = $this->tempDir() . '/source.bin';
	}

	protected function tearDown(): void {
		$this->removeTempDir();
	}

	public function testUploadVerifyAndRead(): void {
		$sha = $this->writeRandomFile($this->source, 2_500_000);
		$key = ObjectPaths::newKey();

		$result = $this->store->upload($key, new UploadSource($this->source, 2_500_000, ['path' => 'alice/files/a.jpg']));

		self::assertSame($sha, $result->sha256);
		self::assertSame(md5_file($this->source), $result->md5);
		self::assertSame(2_500_000, $this->store->stat($key)?->size);
		$this->store->verify($key, 2_500_000, $sha, $result->md5, true);

		$stream = ObjectReadStream::open($this->store->rangeReader($key), 2_500_000, $sha);
		self::assertSame(file_get_contents($this->source), stream_get_contents($stream));
		fclose($stream);

		$meta = json_decode((string)$this->store->readFile(ObjectPaths::meta($key)), true);
		self::assertSame('alice/files/a.jpg', $meta['path']);
		self::assertSame([], glob($this->store->root() . '/tmp/*'), 'No temporary files may remain');
	}

	public function testExistingObjectIsNeverOverwritten(): void {
		$this->writeRandomFile($this->source, 100_000);
		$key = ObjectPaths::newKey();
		$this->store->upload($key, new UploadSource($this->source, 100_000));
		$before = hash_file('sha256', $this->store->root() . '/' . ObjectPaths::object($key));

		$this->writeRandomFile($this->source, 100_000);
		try {
			$this->store->upload($key, new UploadSource($this->source, 100_000));
			self::fail('Second upload under the same key must fail');
		} catch (StoreException) {
		}
		self::assertSame($before, hash_file('sha256', $this->store->root() . '/' . ObjectPaths::object($key)));
	}

	public function testChangedSourceLeavesNothingBehind(): void {
		$this->writeRandomFile($this->source, 100_000);
		$key = ObjectPaths::newKey();
		try {
			// Claim a different size: the reader notices the mismatch.
			$this->store->upload($key, new UploadSource($this->source, 150_000));
			self::fail('Expected SourceChangedException');
		} catch (SourceChangedException) {
		}
		self::assertNull($this->store->stat($key));
		self::assertSame([], glob($this->store->root() . '/tmp/*'));
	}

	public function testVerifyDetectsCorruption(): void {
		$sha = $this->writeRandomFile($this->source, 100_000);
		$key = ObjectPaths::newKey();
		$result = $this->store->upload($key, new UploadSource($this->source, 100_000));
		$path = $this->store->root() . '/' . ObjectPaths::object($key);
		// Invert the byte: a fixed one would change nothing in 1 of 256 runs,
		// where the random content holds it there already.
		$handle = fopen($path, 'r+b');
		fseek($handle, 500);
		$byte = fread($handle, 1);
		fseek($handle, 500);
		fwrite($handle, chr(ord($byte) ^ 0xff));
		fclose($handle);
		self::assertNotSame($sha, hash_file('sha256', $path), 'The object must be damaged');

		$this->store->verify($key, 100_000, $sha, $result->md5, false);
		$this->expectException(VerificationFailedException::class);
		$this->store->verify($key, 100_000, $sha, $result->md5, true);
	}

	public function testVerifyDetectsMissingObject(): void {
		$this->expectException(VerificationFailedException::class);
		$this->store->verify(ObjectPaths::newKey(), 1, str_repeat('0', 64), str_repeat('0', 32), false);
	}

	public function testTrashRestoreAndPurge(): void {
		$sha = $this->writeRandomFile($this->source, 100_000);
		$key = ObjectPaths::newKey();
		$this->store->upload($key, new UploadSource($this->source, 100_000, ['path' => 'x']));

		$this->store->moveToTrash($key, '2026-11-28');
		self::assertNull($this->store->stat($key));
		self::assertFileExists($this->store->root() . '/' . ObjectPaths::trashed($key, '2026-11-28'));

		$this->store->restoreFromTrash($key, '2026-11-28');
		$this->store->verify($key, 100_000, $sha, md5_file($this->source), true);
		self::assertNotNull($this->store->readFile(ObjectPaths::meta($key)));

		$this->store->moveToTrash($key, '2026-11-28');
		$this->store->purgeTrashed($key, '2026-11-28');
		self::assertFileDoesNotExist($this->store->root() . '/' . ObjectPaths::trashed($key, '2026-11-28'));
	}

	public function testIterateObjects(): void {
		$keys = [];
		for ($i = 0; $i < 5; $i++) {
			$this->writeRandomFile($this->source, 70_000 + $i);
			$key = ObjectPaths::newKey();
			$this->store->upload($key, new UploadSource($this->source, 70_000 + $i, ['n' => $i]));
			$keys[$key] = 70_000 + $i;
		}
		$found = [];
		foreach ($this->store->iterateObjects() as $stat) {
			$found[$stat->key] = $stat->size;
		}
		ksort($keys);
		ksort($found);
		self::assertSame($keys, $found);
	}

	public function testControlFiles(): void {
		self::assertNull($this->store->readFile('nctier.json'));
		$this->store->writeFile('nctier.json', '{"a":1}');
		$this->store->writeFile('nctier.json', '{"a":2}');
		self::assertSame('{"a":2}', $this->store->readFile('nctier.json'));
		self::assertContains('nctier.json', $this->store->listRoot());
	}

	public function testPathTraversalIsRejected(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->store->writeFile('../escape.txt', 'x');
	}

	public function testCleanupTemporary(): void {
		$old = $this->store->root() . '/tmp/' . ObjectPaths::newKey() . '.abc.upload';
		touch($old, time() - 7200);
		$fresh = $this->store->root() . '/tmp/' . ObjectPaths::newKey() . '.def.upload';
		touch($fresh);
		self::assertSame(1, $this->store->cleanupTemporary(3600));
		self::assertFileDoesNotExist($old);
		self::assertFileExists($fresh);
	}

	public function testMissingRootIsUnavailable(): void {
		$store = new LocalDirStore($this->tempDir() . '/not-mounted');
		$this->expectException(StoreUnavailableException::class);
		$store->ping();
	}
}
