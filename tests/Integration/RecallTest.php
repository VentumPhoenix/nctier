<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Service\AuditService;
use OCA\NcTier\Service\FaultInjector;
use OCA\NcTier\Service\HealthService;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Service\RunOptions;
use OCA\NcTier\Service\TieringRunner;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Bringing a cold file back (design §7.3): the placeholder is replaced only
 * by verified content, only when there is room for it, and never when the
 * file changed meanwhile.
 */
final class RecallTest extends IntegrationTestCase {
	public function testRecallNeedsFreeSpaceAndLeavesThePlaceholderAlone(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		// More free space than any disk has.
		$this->settings->set('min_free_mib', (string)(1024 ** 3));

		$outcome = Server::get(RecallService::class)->recallFile($file->getId(), false);
		self::assertFalse($outcome->isDone());
		self::assertStringContainsString('free', (string)$outcome->reason);
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$this->assertNoTempFiles(dirname($this->physicalPath($file)));
		self::assertArrayHasKey('disk-low', Server::get(HealthService::class)->problems(false));

		// Reading needs no local space.
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
		// An append needs the content locally first: refused, and nothing is
		// written into the placeholder.
		$storage = $this->file($uid, 'a.jpg')->getStorage();
		self::assertFalse($storage->fopen($file->getInternalPath(), 'a'));
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		// Callers of getLocalFile get a verified temporary copy instead.
		$local = $storage->getLocalFile($file->getInternalPath());
		self::assertIsString($local);
		self::assertNotSame($this->physicalPath($file), $local);
		self::assertSame($content, file_get_contents($local));
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));

		$this->settings->set('min_free_mib', '0');
		self::assertTrue(Server::get(RecallService::class)->recallFile($file->getId(), false)->isDone());
		self::assertSame($content, file_get_contents($this->physicalPath($this->file($uid, 'a.jpg'))));
	}

	public function testOverTheCacheBudgetFilesAreReadButNotBroughtBack(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$this->settings->set('cache_budget_mib', '0');

		$outcome = Server::get(RecallService::class)->recallFile($file->getId(), true);
		self::assertFalse($outcome->isDone());
		self::assertStringContainsString('budget', (string)$outcome->reason);
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	/**
	 * Files opened in the web are brought back in the background. While the
	 * NAS is offline the requests wait, with growing delays, and are served
	 * once it is back (design §10.2).
	 */
	public function testQueuedRecallsWaitWhileTheNasIsOffline(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg', $content = self::randomContent(200_000));
		$fileId = $this->file($uid, 'a.jpg')->getId();
		$queue = Server::get(\OCA\NcTier\Db\RecallQueue::class);
		$queue->request($fileId, time());
		$online = $this->stores->config();

		$this->stores->saveConfig(new \OCA\NcTier\Store\StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		$this->stores->markUp();
		try {
			$this->runRecallJob();
			self::assertSame(1, $queue->attempts($fileId));
			self::assertNotContains($fileId, $queue->due(time() + 60, 100), 'The next attempt waits');
			$this->runRecallJob();
			self::assertSame(1, $queue->attempts($fileId), 'Nothing is tried while the NAS is known to be offline');
		} finally {
			$this->stores->saveConfig($online);
			$this->stores->markUp();
		}
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));

		// Later: the delay has passed and the NAS is back.
		$queue->defer($fileId, 'test: due now', time());
		$this->runRecallJob();
		self::assertSame(0, $queue->count());
		self::assertSame($content, file_get_contents($this->physicalPath($this->file($uid, 'a.jpg'))));
	}

	private function runRecallJob(): void {
		$job = Server::get(\OCA\NcTier\BackgroundJob\RecallJob::class);
		$method = new \ReflectionMethod($job, 'run');
		$method->invoke($job, null);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function readers(): array {
		return ['recall' => ['recall'], 'download' => ['download']];
	}

	/**
	 * The NAS returns wrong bytes for an object (bit rot, a faulty disk). The
	 * object counts as missing until it is repaired (design §5.5, §7.3, §9.5).
	 */
	#[DataProvider('readers')]
	public function testDamagedObjectPausesTieringUntilItIsRepaired(string $reader): void {
		$uid = $this->createUser();
		$content = self::randomContent(700_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$placeholder = $this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$waiting = $this->writeFile($uid, 'waiting.jpg', self::randomContent(200_000));
		$this->age($waiting);
		self::flipByte($this->objectPath($placeholder), 123_456);

		if ($reader === 'recall') {
			self::assertFalse(Server::get(RecallService::class)->recallFile($file->getId(), false)->isDone());
		} else {
			$stream = $this->file($uid, 'a.jpg')->fopen('r');
			$received = '';
			while (!feof($stream) && is_string($chunk = @fread($stream, 65536)) && $chunk !== '') {
				$received .= $chunk;
			}
			fclose($stream);
			self::assertLessThan(strlen($content), strlen($received), 'A damaged object must never arrive complete');
		}

		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		$object = Server::get(ObjectRepository::class)->findByKey($placeholder->storeId, $placeholder->objectKey);
		self::assertSame(ObjectState::MISSING, $object?->state);
		self::assertArrayHasKey('objects-missing', Server::get(HealthService::class)->problems(false));
		$uploads = Server::get(TieringRunner::class)->runUploads(new RunOptions(false, true));
		self::assertStringContainsString('missing', (string)$uploads->notRun);
		$report = Server::get(AuditService::class)->audit();
		self::assertSame([$uid . '/files/a.jpg'], $report->affectedFiles[$placeholder->objectKey] ?? null);
		self::assertStringContainsString('damaged', implode("\n", $report->problems));

		// The administrator restores the object from a NAS snapshot.
		self::flipByte($this->objectPath($placeholder), 123_456);
		self::assertSame(1, Server::get(AuditService::class)->audit()->foundAgain);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'waiting.jpg'));
		self::assertTrue(Server::get(RecallService::class)->recallFile($file->getId(), false)->isDone());
		self::assertSame($content, file_get_contents($this->physicalPath($this->file($uid, 'a.jpg'))));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function changes(): array {
		return [
			'overwritten by the user' => ['overwrite'],
			'replaced by another cold file' => ['replace'],
		];
	}

	/**
	 * Between the download and the swap, the file changes. The recall must
	 * notice and keep what is there now (design §7.3 step 4).
	 */
	#[DataProvider('changes')]
	public function testFileChangedDuringTheDownloadIsLeftAlone(string $change): void {
		$uid = $this->createUser();
		$this->loginAsUser($uid);
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(300_000));
		$otherContent = self::randomContent(250_000);
		$other = $this->writeFile($uid, 'b.jpg', $otherContent);
		$this->age($file);
		$this->age($other);
		$this->tier();
		$otherPlaceholder = $this->assertPlaceholder($this->file($uid, 'b.jpg'));

		FaultInjector::onNext('recall.downloaded', function () use ($uid, $change): void {
			if ($change === 'overwrite') {
				$this->file($uid, 'a.jpg')->putContent('edited during the download');
			} else {
				$this->file($uid, 'a.jpg')->delete();
				$this->file($uid, 'b.jpg')->move($this->userFolder($uid)->getPath() . '/a.jpg');
			}
		});
		$outcome = Server::get(RecallService::class)->recallFile($file->getId(), false);

		self::assertFalse($outcome->isDone(), 'The recall must give up');
		$this->assertNoTempFiles(dirname($this->physicalPath($this->file($uid, 'a.jpg'))));
		if ($change === 'overwrite') {
			$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
			self::assertSame('edited during the download', $this->file($uid, 'a.jpg')->getContent());
		} else {
			self::assertTrue($this->assertPlaceholder($this->file($uid, 'a.jpg'))->sameObjectAs($otherPlaceholder));
			self::assertSame($otherContent, $this->file($uid, 'a.jpg')->getContent());
		}
	}
}
