<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\BackgroundJob\MaintenanceJob;
use OCA\NcTier\BackgroundJob\RecallJob;
use OCA\NcTier\Db\PinRepository;
use OCA\NcTier\Db\RecallQueue;
use OCA\NcTier\Service\FileStateService;
use OCP\Constants;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * Users see whether a file is cold, and keep files and folders local
 * (design §8.5).
 */
final class KeepLocalTest extends IntegrationTestCase {
	use HttpClient;

	protected function tearDown(): void {
		$this->settings->set('allow_user_pins', 'yes');
		parent::tearDown();
	}

	public function testAFileKeptLocalIsNeverMovedToColdStorage(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		Server::get(FileStateService::class)->setPinned($file, $uid, true);

		$this->tier();
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));

		Server::get(FileStateService::class)->setPinned($file, $uid, false);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	public function testAFolderKeptLocalKeepsEverythingInsideLocal(): void {
		$uid = $this->createUser();
		$names = ['Keep/a.jpg' => false, 'Keep/deeper/b.jpg' => false, 'Keeper/c.jpg' => true, 'outside.jpg' => true];
		foreach (array_keys($names) as $path) {
			$this->age($this->writeFile($uid, $path, self::randomContent(150_000)));
		}
		Server::get(FileStateService::class)->setPinned($this->userFolder($uid)->get('Keep'), $uid, true);

		$this->tier();

		foreach ($names as $path => $cold) {
			self::assertSame($cold, $this->placeholderOf($this->file($uid, $path)) !== null, $path . ($cold ? ' should be cold' : ' should stay local'));
		}
	}

	/**
	 * Keeping a cold file local brings it back, whatever the cache budget,
	 * and it then stays local.
	 */
	public function testKeepingAColdFileLocalBringsItBackForGood(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg', $content = self::randomContent(200_000));
		$this->settings->set('cache_budget_mib', '0');

		Server::get(FileStateService::class)->setPinned($this->file($uid, 'a.jpg'), $uid, true);
		$this->runJob(RecallJob::class);

		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($content, file_get_contents($this->physicalPath($this->file($uid, 'a.jpg'))));
		$this->evictOnly();
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'), 'Over the budget, but kept local');
	}

	public function testKeepingAFolderLocalBringsBackTheColdFilesInIt(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'Album/a.jpg');
		$this->coldFile($uid, 'Album/2020/b.jpg');
		$this->coldFile($uid, 'other.jpg');

		Server::get(FileStateService::class)->setPinned($this->userFolder($uid)->get('Album'), $uid, true);
		$this->runJob(RecallJob::class);

		$this->assertNotPlaceholder($this->file($uid, 'Album/a.jpg'));
		$this->assertNotPlaceholder($this->file($uid, 'Album/2020/b.jpg'));
		$this->assertPlaceholder($this->file($uid, 'other.jpg'));
	}

	public function testTheSidebarApiShowsTheStateAndKeepsFilesLocal(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'cold.jpg');
		$hot = $this->writeFile($uid, 'hot.jpg', self::randomContent(200_000));
		$text = $this->writeFile($uid, 'notes.txt', self::randomContent(200_000));
		$cold = $this->file($uid, 'cold.jpg');

		$state = $this->appApi('GET', '/api/files/' . $cold->getId(), $uid);
		self::assertSame(200, $state['status'], $state['body']);
		self::assertSame('cold', $state['json']['state']);
		self::assertFalse($state['json']['pinned']);
		self::assertTrue($state['json']['canPin']);
		self::assertTrue($state['json']['eligible']);
		self::assertSame('hot', $this->appApi('GET', '/api/files/' . $hot->getId(), $uid)['json']['state']);
		$textState = $this->appApi('GET', '/api/files/' . $text->getId(), $uid)['json'];
		self::assertFalse($textState['eligible']);
		self::assertSame('type', $textState['notEligibleBecause'], 'The tab can say why a file stays');
		self::assertSame('folder', $this->appApi('GET', '/api/files/' . $this->userFolder($uid)->getId(), $uid)['json']['state']);

		$recall = $this->appApi('POST', '/api/files/' . $cold->getId() . '/recall', $uid);
		self::assertSame(200, $recall['status'], $recall['body']);
		self::assertTrue($recall['json']['recalling']);

		$pinned = $this->appApi('PUT', '/api/files/' . $hot->getId() . '/pin', $uid, ['pinned' => true]);
		self::assertSame(200, $pinned['status'], $pinned['body']);
		self::assertTrue($pinned['json']['pinned']);
		self::assertTrue(Server::get(PinRepository::class)->isPinned($hot->getId()));
		self::assertFalse($this->appApi('PUT', '/api/files/' . $hot->getId() . '/pin', $uid, ['pinned' => false])['json']['pinned']);
	}

	public function testOnlyUsersWhoMayChangeAFileKeepItLocal(): void {
		$owner = $this->createUser();
		$reader = $this->createUser();
		$stranger = $this->createUser();
		$file = $this->writeFile($owner, 'shared.jpg', self::randomContent(200_000));
		$this->loginAsUser($owner);
		$shares = Server::get(IShareManager::class);
		$share = $shares->newShare();
		$share->setNode($file)->setShareType(IShare::TYPE_USER)->setSharedWith($reader)->setSharedBy($owner)->setPermissions(Constants::PERMISSION_READ);
		$shares->createShare($share);
		$this->logout();
		$path = '/api/files/' . $file->getId();

		$asReader = $this->appApi('GET', $path, $reader);
		self::assertSame(200, $asReader['status'], 'A share recipient sees the state');
		self::assertFalse($asReader['json']['canPin']);
		self::assertSame(403, $this->appApi('PUT', $path . '/pin', $reader, ['pinned' => true])['status'], 'Read-only: may not keep it local');
		self::assertSame(404, $this->appApi('GET', $path, $stranger)['status'], 'Somebody else\'s file is not even visible');
		self::assertSame(404, $this->appApi('PUT', $path . '/pin', $stranger, ['pinned' => true])['status']);
		self::assertFalse(Server::get(PinRepository::class)->isPinned($file->getId()));

		$this->settings->set('allow_user_pins', 'no');
		self::assertSame(403, $this->appApi('PUT', $path . '/pin', $owner, ['pinned' => true])['status'], 'The administrator switched it off');
		self::assertFalse($this->appApi('GET', $path, $owner)['json']['canPin']);
	}

	/**
	 * The Files app lists a folder with one PROPFIND and shows which files are
	 * cold and which are kept local.
	 */
	public function testFolderListingsCarryTheStateOfEveryFile(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'Album/cold.jpg');
		$this->coldFile($uid, 'Album/cached.jpg');
		$this->assertTrue(Server::get(\OCA\NcTier\Service\RecallService::class)->recallFile($this->file($uid, 'Album/cached.jpg')->getId(), false)->isDone());
		$this->writeFile($uid, 'Album/hot.jpg', self::randomContent(1000));
		$this->writeFile($uid, 'Album/pinned.jpg', self::randomContent(1000));
		$this->userFolder($uid)->newFolder('Album/Sub');
		Server::get(FileStateService::class)->setPinned($this->file($uid, 'Album/pinned.jpg'), $uid, true);

		$body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns"><d:prop><nc:nctier-state/><nc:nctier-pinned/></d:prop></d:propfind>';
		$response = $this->dav('PROPFIND', $uid, 'Album', $body, ['Depth' => '1', 'Content-Type' => 'application/xml']);
		self::assertSame(207, $response['status'], $response['body']);

		$document = new \DOMDocument();
		self::assertTrue($document->loadXML($response['body']));
		$xpath = new \DOMXPath($document);
		$xpath->registerNamespace('d', 'DAV:');
		$xpath->registerNamespace('nc', 'http://nextcloud.org/ns');
		$seen = [];
		foreach ($xpath->query('//d:response') as $entry) {
			$name = basename(rawurldecode((string)$xpath->evaluate('string(d:href)', $entry)));
			$seen[$name] = [
				(string)$xpath->evaluate('string(.//nc:nctier-state)', $entry),
				(string)$xpath->evaluate('string(.//nc:nctier-pinned)', $entry),
			];
		}
		self::assertSame(['folder', 'false'], $seen['Album']);
		self::assertSame(['cold', 'false'], $seen['cold.jpg']);
		self::assertSame(['cached', 'false'], $seen['cached.jpg']);
		self::assertSame(['hot', 'false'], $seen['hot.jpg']);
		self::assertSame(['hot', 'true'], $seen['pinned.jpg']);
		self::assertSame(['folder', 'false'], $seen['Sub'], 'Folders are always hot');
	}

	public function testTheFilesAppLoadsTheColdStorageScript(): void {
		$uid = $this->createUser();
		$page = $this->request('GET', self::$base . '/index.php/apps/files/', $uid);
		self::assertSame(200, $page['status']);
		self::assertStringContainsString('nctier/js/nctier-files', $page['body']);
	}

	public function testPinsOfDeletedFilesAreForgotten(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(1000));
		Server::get(FileStateService::class)->setPinned($file, $uid, true);
		$this->deletePermanently($uid, 'a.jpg');

		$this->runJob(MaintenanceJob::class);

		self::assertFalse(Server::get(PinRepository::class)->isPinned($file->getId()));
		self::assertSame(0, Server::get(RecallQueue::class)->attempts($file->getId()));
	}

	/**
	 * @param class-string<\OCP\BackgroundJob\IJob> $class
	 */
	private function runJob(string $class): void {
		$job = Server::get($class);
		$method = new \ReflectionMethod($job, 'run');
		$method->invoke($job, null);
	}
}
