<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Store\StoreConfig;
use OCP\IDBConnection;
use OCP\Server;

/**
 * Whatever goes wrong, no file may lose data and no read may return wrong
 * bytes (design §2, P1 and P5; §14).
 */
final class FailureModesTest extends IntegrationTestCase {
	public function testOfflineStoreFailsCleanlyAndKeepsEverything(): void {
		$uid = $this->createUser();
		$content = self::randomContent(400_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$entry = $this->cacheEntry($this->file($uid, 'a.jpg'));
		$config = $this->stores->config();

		// The NAS disappears.
		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		$this->stores->markUp();

		self::assertNotSame($content, $this->tryRead($uid, 'a.jpg'));
		$handle = $this->file($uid, 'a.jpg')->getStorage()->fopen($file->getInternalPath(), 'r');
		self::assertFalse($handle, 'Opening a cold file without the NAS must fail, not return placeholder bytes');
		self::assertSame($entry, $this->cacheEntry($this->file($uid, 'a.jpg')), 'The file must stay in the file cache');

		// Uploads keep working while the NAS is offline.
		$this->writeFile($uid, 'new.jpg', 'uploaded while offline');
		self::assertSame('uploaded while offline', $this->file($uid, 'new.jpg')->getContent());

		// The NAS comes back.
		$this->stores->saveConfig($config);
		$this->stores->markUp();
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	public function testCorruptObjectIsNeverServedInFull(): void {
		$uid = $this->createUser();
		$content = self::randomContent(700_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$placeholder = $this->assertPlaceholder($this->file($uid, 'a.jpg'));

		$object = $this->objectPath($placeholder);
		$handle = fopen($object, 'r+b');
		fseek($handle, 123_456);
		fwrite($handle, 'CORRUPTED');
		fclose($handle);

		self::assertNotSame($content, $this->tryRead($uid, 'a.jpg'));
		$stream = $this->file($uid, 'a.jpg')->fopen('r');
		$received = '';
		while (!feof($stream)) {
			$chunk = @fread($stream, 8192);
			if ($chunk === false || $chunk === '') {
				break;
			}
			$received .= $chunk;
		}
		fclose($stream);
		self::assertLessThan(strlen($content), strlen($received), 'A corrupt object must never be delivered completely');

		// Recall refuses corrupt data and leaves the placeholder alone.
		$outcome = Server::get(RecallService::class)->recallFile($file->getId(), false);
		self::assertFalse($outcome->isDone());
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$this->assertNoTempFiles(dirname($this->physicalPath($file)));
	}

	public function testDamagedPlaceholderIsNeverServedAsContent(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(300_000));
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$physical = $this->physicalPath($file);
		$handle = fopen($physical, 'r+b');
		fseek($handle, 300);
		fwrite($handle, 'X');
		fclose($handle);

		$read = $this->tryRead($uid, 'a.jpg');
		self::assertTrue($read === null || !str_starts_with($read, PlaceholderFormat::MAGIC), 'Raw placeholder bytes must never be served');
		self::assertFalse($this->file($uid, 'a.jpg')->getStorage()->fopen($file->getInternalPath(), 'r'));
	}

	public function testFileChangedAfterUploadStaysLocal(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(300_000));
		$this->age($file);
		$this->uploadOnly();
		self::assertSame(FileState::CACHED, Server::get(FileIndex::class)->get($file->getId())?->state);

		$changed = self::randomContent(300_000);
		$this->file($uid, 'a.jpg')->putContent($changed);
		$this->age($this->file($uid, 'a.jpg'));
		$this->evictOnly();

		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($changed, $this->file($uid, 'a.jpg')->getContent());
		self::assertNull(Server::get(FileIndex::class)->get($file->getId()), 'The file must be hot again');
	}

	public function testCrashBeforeSwapLeavesOriginal(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->uploadOnly();

		foreach (['evict.temp_created', 'evict.before_rename'] as $point) {
			$this->injectFault($point);
			$this->evictOnly();
			$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
			self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
			$this->assertNoTempFiles(dirname($this->physicalPath($file)));
		}

		$this->injectFault('');
		$this->evictOnly();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	public function testCrashAfterSwapIsCompletedLater(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->uploadOnly();

		$this->injectFault('evict.after_rename');
		$this->evictOnly();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame(FileState::CACHED, Server::get(FileIndex::class)->get($file->getId())?->state, 'Bookkeeping did not happen');
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());

		$this->injectFault('');
		$this->evictOnly();
		self::assertSame(FileState::COLD, Server::get(FileIndex::class)->get($file->getId())?->state);
	}

	public function testCrashDuringRecallLeavesPlaceholder(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();

		$this->injectFault('recall.downloaded');
		$outcome = Server::get(RecallService::class)->recallFile($file->getId(), false);
		self::assertFalse($outcome->isDone());
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$this->assertNoTempFiles(dirname($this->physicalPath($file)));

		$this->injectFault('');
		self::assertTrue(Server::get(RecallService::class)->recallFile($file->getId(), false)->isDone());
		self::assertSame($content, file_get_contents($this->physicalPath($this->file($uid, 'a.jpg'))));
	}

	public function testLostDatabaseIndexIsHarmless(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();

		// Simulate a database restored from before the file was tiered.
		$db = Server::get(IDBConnection::class);
		$db->getQueryBuilder()->delete('nctier_files')->executeStatement();
		$db->getQueryBuilder()->delete('nctier_objects')->executeStatement();

		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
		$this->file($uid, 'a.jpg')->copy($this->userFolder($uid)->getPath() . '/copy.jpg');
		self::assertSame($content, $this->file($uid, 'copy.jpg')->getContent());
		self::assertTrue(Server::get(RecallService::class)->recallFile($file->getId(), false)->isDone());
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	private function tryRead(string $uid, string $path): ?string {
		try {
			$data = $this->file($uid, $path)->getContent();
			return is_string($data) ? $data : null;
		} catch (\Throwable) {
			return null;
		}
	}
}
