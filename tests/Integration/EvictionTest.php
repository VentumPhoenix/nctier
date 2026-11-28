<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Db\FileIndex;
use OCA\NcTier\Db\FileState;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Service\AuditService;
use OCA\NcTier\Service\HealthService;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\TieringRunner;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Replacing the local copy by a placeholder: the one step after which the
 * content exists only on the NAS (design §5.4, §7.2; principle P1).
 *
 * These tests use a settle period, as production does: the other
 * integration tests set it to zero.
 */
final class EvictionTest extends IntegrationTestCase {
	private const SETTLE = 900;

	protected function setUp(): void {
		parent::setUp();
		$this->settings->set('settle_seconds', (string)self::SETTLE);
	}

	public function testNothingIsReplacedBeforeTheUploadHasSettled(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);

		// Upload and eviction in one run, as the tiering job does it.
		$this->tier();
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame(FileState::CACHED, Server::get(FileIndex::class)->get($file->getId())?->state);

		$this->uploadVerifiedSecondsAgo($file->getId(), self::SETTLE - 60);
		$this->evictOnly();
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));

		$this->uploadVerifiedSecondsAgo($file->getId(), self::SETTLE + 60);
		$this->evictOnly();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
		self::assertGreaterThan(time() - 60, $this->objectOfFile($file->getId())->verifiedAt, 'The object must have been verified again right before the swap');
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function damage(): array {
		return [
			'object deleted' => ['delete'],
			'object truncated' => ['truncate'],
			'same size, different bytes' => ['bitrot'],
		];
	}

	/**
	 * The NAS loses the upload during the settle period, for example in a
	 * power cut before ZFS committed it (design §14, first row).
	 */
	#[DataProvider('damage')]
	public function testUploadLostDuringTheSettlePeriodKeepsTheFileLocal(string $damage): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->uploadOnly();
		$object = $this->objectOfFile($file->getId());
		$path = $this->objectPathOfKey($object->objectKey);
		match ($damage) {
			'delete' => unlink($path),
			'truncate' => self::truncate($path, 1000),
			'bitrot' => self::flipByte($path, 150_000),
		};

		$this->uploadVerifiedSecondsAgo($file->getId(), self::SETTLE + 60);
		$report = $this->evictOnly();

		self::assertCount(1, $report->errors, 'The failed verification must be reported');
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
		self::assertNull(Server::get(FileIndex::class)->get($file->getId()), 'The file must be hot again');
		self::assertSame(ObjectState::MISSING, Server::get(ObjectRepository::class)->find($object->id)?->state);
		self::assertArrayHasKey('objects-missing', Server::get(HealthService::class)->problems(false));

		// A store that loses data gets no further files, not even with --force.
		$uploads = Server::get(TieringRunner::class)->runUploads(new RunOptions(false, true));
		self::assertStringContainsString('missing', (string)$uploads->notRun);

		// The way out (design §9.5): nothing refers to the lost upload, so the
		// administrator acknowledges it and tiering resumes with a new upload.
		$audit = Server::get(AuditService::class);
		self::assertNotSame([], $audit->audit()->problems);
		[$sweep] = $this->sweepAndCollect();
		self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
		self::assertSame([$object->objectKey], $audit->forgetLost()['forgotten']);
		self::assertArrayNotHasKey('objects-missing', Server::get(HealthService::class)->problems(false));

		$this->settings->set('settle_seconds', '0');
		$this->tier();
		$placeholder = $this->assertPlaceholder($this->file($uid, 'a.jpg'));
		self::assertNotSame($object->objectKey, $placeholder->objectKey, 'A fresh object, never the damaged one');
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	/**
	 * A change that keeps size and mtime (an in-place edit followed by
	 * touch, or a tool that restores timestamps) is caught by the hash.
	 */
	public function testContentChangedWithoutChangingSizeOrMtimeStaysLocal(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(300_000));
		$this->age($file);
		$this->uploadOnly();
		$this->uploadVerifiedSecondsAgo($file->getId(), self::SETTLE + 60);

		$physical = $this->physicalPath($file);
		clearstatcache();
		$mtime = filemtime($physical);
		$changed = self::randomContent(300_000);
		$handle = fopen($physical, 'r+b');
		fwrite($handle, $changed);
		fclose($handle);
		touch($physical, $mtime, $mtime);
		clearstatcache();
		self::assertSame(300_000, filesize($physical));
		self::assertSame($mtime, filemtime($physical));

		$this->evictOnly();
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($changed, file_get_contents($physical));
		self::assertNull(Server::get(FileIndex::class)->get($file->getId()), 'The file must be hot again');

		// The next run uploads what the file holds now.
		$this->settings->set('settle_seconds', '0');
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($changed, $this->file($uid, 'a.jpg')->getContent());
	}

	/**
	 * Pretend the upload of a file's object was verified $seconds ago.
	 */
	private function uploadVerifiedSecondsAgo(int $fileId, int $seconds): void {
		$object = $this->objectOfFile($fileId);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('nctier_objects')
			->set('verified_at', $qb->createNamedParameter(time() - $seconds, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($object->id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	private static function truncate(string $path, int $size): void {
		$handle = fopen($path, 'r+b');
		ftruncate($handle, $size);
		fclose($handle);
	}

	private static function flipByte(string $path, int $offset): void {
		$handle = fopen($path, 'r+b');
		fseek($handle, $offset);
		$byte = fread($handle, 1);
		fseek($handle, $offset);
		fwrite($handle, chr(ord($byte) ^ 0xff));
		fclose($handle);
	}
}
