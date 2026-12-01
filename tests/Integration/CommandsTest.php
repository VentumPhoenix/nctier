<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Command\Audit;
use OCA\NcTier\Command\Evict;
use OCA\NcTier\Command\Inspect;
use OCA\NcTier\Command\Recall;
use OCA\NcTier\Command\Status;
use OCA\NcTier\Command\StoreConfigure;
use OCA\NcTier\Command\StoreTest;
use OCA\NcTier\Command\Sweep;
use OCA\NcTier\Command\Tier;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCP\Server;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What administrators type (design §10.3): every occ command does what its
 * help says and tells the truth about what happened.
 */
final class CommandsTest extends IntegrationTestCase {
	public function testStatusShowsStoreFilesAndProblems(): void {
		$uid = $this->createUser();
		$placeholder = $this->coldFile($uid, 'a.jpg');

		[$code, $json] = $this->occCommand(Status::class, ['--output' => 'json']);
		self::assertSame(0, $code);
		$status = json_decode($json, true);
		self::assertSame('active', $status['mode']);
		self::assertTrue($status['storeReachable']);
		self::assertTrue($status['markerOk']);
		self::assertSame($this->settings->storeId(), $status['storeId']);
		self::assertGreaterThanOrEqual(1, $status['files']['cold']['count']);

		unlink($this->objectPath($placeholder));
		Server::get(\OCA\NcTier\Service\AuditService::class)->audit();
		[, $plain] = $this->occCommand(Status::class);
		self::assertStringContainsString('Reachable:     yes', $plain);
		self::assertStringContainsString('Needs attention:', $plain);
		self::assertStringContainsString('objects are missing', $plain);
	}

	public function testStoreConfigureSavesWithoutShowingSecretsAndKeepsWhatIsNotGiven(): void {
		[$code, $output] = $this->occCommand(StoreConfigure::class, ['--type' => 'sftp', '--host' => 'nas.example', '--user' => 'nas', '--password' => 'very-secret-1', '--host-key' => 'SHA256:abc']);
		self::assertSame(0, $code, $output);
		self::assertStringNotContainsString('very-secret-1', $output, 'Secrets are never printed');
		self::assertSame('very-secret-1', $this->stores->config()->string('password'));

		[$code, $output] = $this->occCommand(StoreConfigure::class, ['--keep' => true, '--host' => 'nas2.example']);
		self::assertSame(0, $code, $output);
		self::assertSame('nas2.example', $this->stores->config()->string('host'));
		self::assertSame('very-secret-1', $this->stores->config()->string('password'), '--keep keeps what is not given');

		[$code] = $this->occCommand(StoreConfigure::class, ['--type' => 'ftp']);
		self::assertSame(1, $code);
	}

	/**
	 * Secrets given on the command line end up in the process list, the
	 * shell history and Nextcloud's audit log: they can come from a file, or
	 * from standard input, instead.
	 */
	public function testStoreConfigureReadsSecretsFromFiles(): void {
		$file = tempnam(sys_get_temp_dir(), 'nctier-secret');
		file_put_contents($file, "very-secret-2\n");
		try {
			[$code, $output] = $this->occCommand(StoreConfigure::class, ['--type' => 's3', '--endpoint' => 'https://s3.example', '--bucket' => 'b', '--access-key' => 'a', '--secret-key-file' => $file]);
			self::assertSame(0, $code, $output);
			self::assertSame('very-secret-2', $this->stores->config()->string('secretKey'), 'Without the line break the file ends in');
			self::assertStringNotContainsString('process list', $output);

			[$code, $output] = $this->occCommand(StoreConfigure::class, ['--keep' => true, '--secret-key' => 'x', '--secret-key-file' => $file]);
			self::assertSame(1, $code, 'Not both at once');

			[$code, $output] = $this->occCommand(StoreConfigure::class, ['--keep' => true, '--secret-key' => 'on-the-command-line']);
			self::assertSame(0, $code, $output);
			self::assertStringContainsString('--secret-key-file does not', $output, 'A secret on the command line is pointed out');
		} finally {
			unlink($file);
		}
	}

	public function testStoreTestMakesARoundTrip(): void {
		[$code, $output] = $this->occCommand(StoreTest::class);
		self::assertSame(0, $code, $output);
		self::assertStringContainsString('reachable: yes', $output);
		self::assertStringContainsString('marker: matches', $output);
		self::assertStringContainsString('round trip: ok', $output);
	}

	public function testTierCommandOptions(): void {
		$uid = $this->createUser();
		$other = $this->createUser();
		$first = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$second = $this->writeFile($uid, 'b.jpg', self::randomContent(200_000));
		$theirs = $this->writeFile($other, 'c.jpg', self::randomContent(200_000));
		foreach ([$first, $second, $theirs] as $file) {
			$this->age($file);
		}

		[$code, $output] = $this->occCommand(Tier::class, ['--dry-run' => true]);
		self::assertSame(0, $code, $output);
		self::assertStringContainsString('Dry run:', $output);
		self::assertStringContainsString('3 candidates', $output);
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));

		$this->settings->set('mode', 'off');
		[, $output] = $this->occCommand(Tier::class);
		self::assertStringContainsString('not run (tiering is switched off)', $output);
		$this->settings->set('mode', 'active');

		[$code, $output] = $this->occCommand(Tier::class, ['--force' => true, '--user' => $other, '--uploads-only' => true]);
		self::assertSame(0, $code, $output);
		self::assertStringContainsString('Uploads: done 1', $output);
		self::assertStringNotContainsString('Evictions', $output);
		[$code, $output] = $this->occCommand(Evict::class, ['--force' => true]);
		self::assertSame(0, $code, $output);
		$this->assertPlaceholder($this->file($other, 'c.jpg'));
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));

		[$code, $output] = $this->occCommand(Tier::class, ['--force' => true, '--max-files' => '1']);
		self::assertSame(0, $code, $output);
		self::assertStringContainsString('Uploads: done 1', $output);
	}

	public function testRecallByPathAndByFileId(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg', $contentA = self::randomContent(200_000));
		$this->coldFile($uid, 'b.jpg', $contentB = self::randomContent(200_000));

		[$code, $output] = $this->occCommand(Recall::class, ['path' => [$uid . '/files/a.jpg']]);
		self::assertSame(0, $code, $output);
		self::assertSame($contentA, file_get_contents($this->physicalPath($this->file($uid, 'a.jpg'))));
		[$code, $output] = $this->occCommand(Recall::class, ['--file-id' => [(string)$this->file($uid, 'b.jpg')->getId()]]);
		self::assertSame(0, $code, $output);
		self::assertSame($contentB, file_get_contents($this->physicalPath($this->file($uid, 'b.jpg'))));

		[$code, $output] = $this->occCommand(Recall::class, ['path' => [$uid . '/files/no-such.jpg']]);
		self::assertSame(1, $code);
		self::assertStringContainsString('Not found', $output);
	}

	public function testSweepDryRunReportsWithoutDeleting(): void {
		$this->settings->set('gc_retention_days', '0');
		$this->settings->set('remote_trash_days', '1');
		$uid = $this->createUser();
		$gone = $this->coldFile($uid, 'gone.jpg');
		$this->deletePermanently($uid, 'gone.jpg');
		$this->sweepAndCollect();
		usleep(1_100_000);

		[$code, $output] = $this->occCommand(Sweep::class, ['--gc' => true, '--dry-run' => true]);
		self::assertSame(0, $code, $output);
		self::assertStringContainsString('Sweep complete', $output);
		self::assertStringContainsString('Garbage collection (dry run): 1 trashed', $output);
		self::assertFileExists($this->objectPath($gone));
		self::assertSame(ObjectState::PRESENT, Server::get(ObjectRepository::class)->findByKey($gone->storeId, $gone->objectKey)?->state);

		usleep(1_100_000);
		[$code, $output] = $this->occCommand(Sweep::class, ['--gc' => true]);
		self::assertSame(0, $code, $output);
		self::assertStringContainsString('Garbage collection: 1 trashed', $output);
		self::assertFileDoesNotExist($this->objectPath($gone));
	}

	public function testAuditNamesTheAffectedFilesAndTheWayOut(): void {
		$this->settings->set('gc_retention_days', '0');
		$uid = $this->createUser();
		$lost = $this->coldFile($uid, 'lost.jpg');
		unlink($this->objectPath($lost));

		[$code, $output] = $this->occCommand(Audit::class);
		self::assertSame(1, $code);
		self::assertStringContainsString($lost->objectKey . ' is needed by: ' . $uid . '/files/lost.jpg', $output);
		self::assertStringContainsString('occ nctier:audit --forget-lost', $output);

		$this->deletePermanently($uid, 'lost.jpg');
		$this->sweepAndCollect();
		[$code, $output] = $this->occCommand(Audit::class, ['--forget-lost' => true]);
		self::assertSame(0, $code, $output);
		self::assertStringContainsString('Forgot lost object ' . $lost->objectKey, $output);
		[$code] = $this->occCommand(Audit::class);
		self::assertSame(0, $code);
	}

	public function testInspectShowsWhatAFileIs(): void {
		$uid = $this->createUser();
		$placeholder = $this->coldFile($uid, 'a.jpg');
		$this->writeFile($uid, 'hot.jpg', 'x');

		[$code, $output] = $this->occCommand(Inspect::class, ['path' => $uid . '/files/a.jpg']);
		self::assertSame(0, $code);
		self::assertStringContainsString('PLACEHOLDER for object ' . $placeholder->objectKey, $output);
		self::assertStringContainsString('Index:     cold', $output);
		self::assertStringContainsString('evicted', $output);

		[, $output] = $this->occCommand(Inspect::class, ['path' => $uid . '/files/hot.jpg']);
		self::assertStringContainsString('local (not a placeholder)', $output);
		self::assertStringContainsString('hot (no entry)', $output);
	}

	/**
	 * @param class-string<Command> $class
	 * @param array<string, mixed> $input
	 * @return array{0: int, 1: string} exit code and output
	 */
	private function occCommand(string $class, array $input = []): array {
		$tester = new CommandTester(Server::get($class));
		$code = $tester->execute($input);
		return [$code, $tester->getDisplay()];
	}
}
