<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\Files_Trashbin\Trash\ITrashManager;
use OCA\Files_Versions\Versions\IVersionManager;
use OCA\NcTier\BackgroundJob\RecallJob;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Db\RecallQueue;
use OCA\NcTier\Service\FaultInjector;
use OCA\NcTier\Service\HealthService;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Store\StoreConfig;
use OCP\App\IAppManager;
use OCP\Constants;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;

/**
 * What sync clients, browsers and share recipients see over HTTP, through
 * the full Nextcloud stack: WebDAV, public links, the web server process
 * (design §6, §10.1 and §13; principles P5 and P6).
 *
 * The test talks to the Apache server inside the development container, so
 * reads happen in a web request, not on the command line.
 */
final class WebDavTest extends IntegrationTestCase {
	use HttpClient;

	private const BASE = 'http://localhost';
	private const PROPFIND = '<?xml version="1.0"?>'
		. '<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop>'
		. '<d:getetag/><d:getcontentlength/><d:getlastmodified/><oc:fileid/><oc:size/>'
		. '</d:prop></d:propfind>';

	public function testSyncClientsSeeNoChangeThroughTheWholeLifecycle(): void {
		$uid = $this->createUser();
		$content = self::randomContent(900_000);
		self::assertSame(201, $this->dav('MKCOL', $uid, 'Holiday')['status']);
		self::assertSame(201, $this->dav('PUT', $uid, 'Holiday/beach.jpg', $content)['status']);
		$this->age($this->file($uid, 'Holiday/beach.jpg'));
		$before = $this->snapshot($uid, ['', 'Holiday', 'Holiday/beach.jpg']);

		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'Holiday/beach.jpg'));
		self::assertSame($before, $this->snapshot($uid, ['', 'Holiday', 'Holiday/beach.jpg']), 'Tiering must not change what clients see');

		$response = $this->dav('GET', $uid, 'Holiday/beach.jpg');
		self::assertSame(200, $response['status']);
		self::assertSame((string)strlen($content), $response['headers']['content-length'] ?? null);
		self::assertTrue($content === $response['body'], 'A cold file must download byte for byte');

		// Opening it in a web request queues a recall; the background job brings it back.
		$fileId = $this->file($uid, 'Holiday/beach.jpg')->getId();
		self::assertContains($fileId, Server::get(RecallQueue::class)->due(time() + 60, 1000));
		$this->runJob(RecallJob::class);
		$this->assertNotPlaceholder($this->file($uid, 'Holiday/beach.jpg'));
		self::assertSame($before, $this->snapshot($uid, ['', 'Holiday', 'Holiday/beach.jpg']), 'A recall must not change what clients see');

		// Over the cache budget, the local copy goes again, without a new upload.
		$this->settings->set('cache_budget_mib', '0');
		$this->evictOnly();
		$this->assertPlaceholder($this->file($uid, 'Holiday/beach.jpg'));
		self::assertSame($before, $this->snapshot($uid, ['', 'Holiday', 'Holiday/beach.jpg']), 'An eviction must not change what clients see');
		self::assertTrue($content === $this->dav('GET', $uid, 'Holiday/beach.jpg')['body']);
	}

	/**
	 * Disabling the app while files are cold loses nothing (design §10.5): the
	 * files stay listed unchanged, a scan keeps them, opening one shows the
	 * placeholder's notice, and once the app is enabled again they open
	 * normally.
	 */
	public function testDisablingTheAppWithColdFilesLosesNothing(): void {
		$uid = $this->createUser();
		// The first login copies the skeleton files; get that out of the way.
		$this->props($uid, '');
		$content = self::randomContent(400_000);
		$file = $this->writeFile($uid, 'Archive/a.jpg', $content);
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'Archive/a.jpg'));
		// A share and a tag, which hang on the file id.
		$recipient = $this->createUser();
		$this->loginAsUser($uid);
		$shares = Server::get(IShareManager::class);
		$share = $shares->newShare();
		$share->setNode($this->file($uid, 'Archive/a.jpg'))->setShareType(IShare::TYPE_USER)->setSharedWith($recipient)
			->setSharedBy($uid)->setPermissions(Constants::PERMISSION_READ);
		$shares->createShare($share);
		$this->logout();
		$tag = Server::get(ISystemTagManager::class)->createTag('nctier-' . bin2hex(random_bytes(4)), true, true);
		$tags = Server::get(ISystemTagObjectMapper::class);
		$tags->assignTags((string)$file->getId(), 'files', [$tag->getId()]);
		// Swapping in the placeholder changed the directory's mtime on disk
		// (documented in design §13); a scan picks that up for the folders.
		$this->occ('files:scan', $uid);
		$paths = ['', 'Archive', 'Archive/a.jpg'];
		$before = $this->snapshot($uid, $paths);

		$this->occ('app:disable', 'nctier');
		try {
			$response = $this->dav('GET', $uid, 'Archive/a.jpg');
			self::assertSame(200, $response['status']);
			self::assertStringContainsString('Its content is kept in cold storage', $response['body'], 'Without the app, the placeholder explains itself');
			self::assertFalse($content === $response['body']);
			self::assertSame($before, $this->snapshot($uid, $paths), 'Listing must not change');
			$this->occ('files:scan', $uid);
			self::assertSame($before, $this->snapshot($uid, $paths), 'A scan without the app must keep the file and its metadata');
		} finally {
			$this->occ('app:enable', 'nctier');
		}

		self::assertTrue($content === $this->dav('GET', $uid, 'Archive/a.jpg')['body'], 'With the app enabled again, the file opens normally');
		self::assertSame($before, $this->snapshot($uid, $paths));
		self::assertTrue($content === $this->dav('GET', $recipient, 'a.jpg')['body'], 'The share is kept');
		self::assertSame([(string)$tag->getId()], array_map('strval', $tags->getTagIdsForObjects([(string)$file->getId()], 'files')[(string)$file->getId()] ?? []), 'and the tag');
		Server::get(ISystemTagManager::class)->deleteTags($tag->getId());
	}

	/**
	 * A sync client uploads a new version while the file is being evicted, in
	 * another process. In production Nextcloud's lock makes the upload wait;
	 * here the test process keeps its locks to itself (PHPUNIT_RUN), so only
	 * the eviction's own re-checks stand in the way. The upload must win.
	 */
	public function testUploadDuringAnEvictionWins(): void {
		$uid = $this->createUser();
		$this->props($uid, '');
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(300_000));
		$this->age($file);
		$this->uploadOnly();
		$new = self::randomContent(250_000);

		FaultInjector::onNext('evict.temp_created', function () use ($uid, $new): void {
			self::assertSame(204, $this->dav('PUT', $uid, 'a.jpg', $new)['status']);
		});
		$this->evictOnly();

		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertTrue($new === $this->dav('GET', $uid, 'a.jpg')['body'], 'The uploaded content must win');
		$this->assertNoTempFiles(dirname($this->physicalPath($file)));
	}

	/**
	 * A client downloads the file while it is being brought back.
	 */
	public function testDownloadDuringARecallGetsTheRightBytes(): void {
		$uid = $this->createUser();
		$content = self::randomContent(500_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$downloaded = null;

		FaultInjector::onNext('recall.downloaded', function () use ($uid, &$downloaded): void {
			$downloaded = $this->dav('GET', $uid, 'a.jpg')['body'];
		});
		self::assertTrue(Server::get(\OCA\NcTier\Service\RecallService::class)->recallFile($file->getId(), false)->isDone());

		self::assertTrue($content === $downloaded, 'The download during the recall must be exact');
		self::assertTrue($content === $this->dav('GET', $uid, 'a.jpg')['body']);
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
	}

	/**
	 * The admin API configures the cold storage, shows its settings and can
	 * point the app at another store: administrators only.
	 */
	public function testAdminApiIsForAdministratorsOnly(): void {
		$user = $this->createUser();
		$admin = $this->createUser();
		Server::get(\OCP\IGroupManager::class)->get('admin')?->addUser(Server::get(IUserManager::class)->get($admin));
		$api = self::BASE . '/index.php/apps/nctier/api/';
		$headers = ['OCS-APIREQUEST' => 'true', 'Accept' => 'application/json', 'Content-Type' => 'application/json'];
		$attack = (string)json_encode(['settings' => ['mode' => 'off'], 'type' => 'local', 'options' => ['path' => '/tmp/elsewhere'], 'host' => 'localhost']);
		$before = [$this->occ('config:app:get', 'nctier', 'mode'), $this->settings->storeConfigJson()];

		foreach (['GET status', 'POST settings', 'POST store', 'POST store/test', 'POST store/host-key', 'POST store/key-pair', 'POST store/init', 'POST dry-run'] as $endpoint) {
			[$method, $path] = explode(' ', $endpoint);
			$body = $method === 'POST' ? $attack : null;
			$response = $this->request($method, $api . $path, $user, $body, $headers);
			self::assertSame(403, $response['status'], $endpoint . ' must be refused for a normal user');
			$anonymous = $this->request($method, $api . $path, null, $body, $headers);
			// Without a login Nextcloud answers 401 or redirects to the login page.
			self::assertFalse($anonymous['status'] === 200 && str_starts_with(ltrim($anonymous['body']), '{'), $endpoint . ' must not answer without a login');
			self::assertStringNotContainsString('selfTest', $anonymous['body']);
		}

		self::assertSame($before, [$this->occ('config:app:get', 'nctier', 'mode'), $this->settings->storeConfigJson()], 'Nothing may have changed');
		$response = $this->request('GET', $api . 'status', $admin, null, $headers);
		self::assertSame(200, $response['status'], 'An administrator gets the status');
		self::assertStringContainsString('selfTest', $response['body']);
	}

	/**
	 * A download by a user counts as an access, which keeps the file hot
	 * (design §8.1); reads on the command line do not (PolicyTest).
	 */
	public function testDownloadRecordsAnAccess(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(200_000));
		$this->age($file);
		$access = Server::get(\OCA\NcTier\Db\AccessRepository::class);
		self::assertLessThan(time() - 86400, (int)$access->lastAccess($file->getId()));

		self::assertSame(200, $this->dav('GET', $uid, 'a.jpg')['status']);

		self::assertGreaterThan(time() - 120, (int)$access->lastAccess($file->getId()));
		$this->tier();
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
	}

	/**
	 * Desktop clients upload large files in chunks (WebDAV chunking v2). A
	 * chunked upload over a cold file replaces it; the old content stays as
	 * a version.
	 */
	public function testChunkedUploadOverAColdFile(): void {
		$uid = $this->createUser();
		$this->loginAsUser($uid);
		$old = self::randomContent(300_000);
		$this->coldFile($uid, 'big.jpg', $old);
		$this->logout();
		$new = self::randomContent(2_500_000);
		$upload = self::BASE . '/remote.php/dav/uploads/' . rawurlencode($uid) . '/web-file-upload-' . bin2hex(random_bytes(8));
		$destination = self::BASE . '/remote.php/dav/files/' . rawurlencode($uid) . '/big.jpg';

		self::assertSame(201, $this->request('MKCOL', $upload, $uid, null, ['Destination' => $destination])['status']);
		foreach (str_split($new, 1_000_000) as $i => $chunk) {
			self::assertSame(201, $this->request('PUT', $upload . '/' . ($i + 1), $uid, $chunk, ['Destination' => $destination, 'OC-Total-Length' => (string)strlen($new)])['status']);
		}
		$moved = $this->request('MOVE', $upload . '/.file', $uid, null, ['Destination' => $destination, 'OC-Total-Length' => (string)strlen($new)]);
		self::assertContains($moved['status'], [201, 204], $moved['body']);

		self::assertTrue($new === $this->dav('GET', $uid, 'big.jpg')['body']);
		$this->assertNotPlaceholder($this->file($uid, 'big.jpg'));
		self::assertSame('hot', $this->listedStates($uid, '')['big.jpg'][0], 'The file list shows it hot at once');
		$this->assertNoTempFiles(dirname($this->physicalPath($this->file($uid, 'big.jpg'))));
		$this->loginAsUser($uid);
		self::assertTrue($this->hasVersionWith($uid, 'big.jpg', $old), 'The old content must stay as a version');
	}

	/**
	 * A recipient with edit rights saves a shared cold file.
	 */
	public function testShareRecipientSavesASharedColdFile(): void {
		$owner = $this->createUser();
		$recipient = $this->createUser();
		$old = self::randomContent(300_000);
		$this->coldFile($owner, 'shared.jpg', $old);
		$this->loginAsUser($owner);
		$shares = Server::get(IShareManager::class);
		$share = $shares->newShare();
		$share->setNode($this->file($owner, 'shared.jpg'))->setShareType(IShare::TYPE_USER)->setSharedWith($recipient)
			->setSharedBy($owner)->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE);
		$shares->createShare($share);
		$this->logout();

		self::assertSame(204, $this->dav('PUT', $recipient, 'shared.jpg', 'saved by the recipient')['status']);

		self::assertSame('saved by the recipient', $this->dav('GET', $owner, 'shared.jpg')['body']);
		$this->assertNotPlaceholder($this->file($owner, 'shared.jpg'));
		self::assertSame('hot', $this->listedStates($owner, '')['shared.jpg'][0], 'The file list of the owner shows it hot at once');
		$this->loginAsUser($owner);
		self::assertTrue($this->hasVersionWith($owner, 'shared.jpg', $old), 'The owner keeps the old content as a version');
	}

	/**
	 * Tiering does not change how much of their quota a user uses, and a user
	 * at their quota can still read cold files and get them back: the size of
	 * a file stays the same.
	 */
	public function testQuotaIsUnchangedByTiering(): void {
		$uid = $this->createUser();
		// The first login copies the skeleton files; the quota leaves 4.5 MB on top.
		$this->props($uid, '');
		$user = Server::get(IUserManager::class)->get($uid);
		$user->setQuota((string)((int)$this->quota($uid)['used'] + 4_500_000));
		$this->writeFile($uid, 'a.jpg', $content = self::randomContent(2_000_000));
		$this->age($this->file($uid, 'a.jpg'));
		$before = $this->quota($uid);

		$this->tier();

		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($before, $this->quota($uid));
		self::assertTrue($content === $this->dav('GET', $uid, 'a.jpg')['body']);
		self::assertSame(507, $this->dav('PUT', $uid, 'too-much.jpg', self::randomContent(4_000_000))['status'], 'The quota still counts the cold file');

		$user->setQuota($before['used']);
		self::assertTrue(Server::get(RecallService::class)->recallFile($this->file($uid, 'a.jpg')->getId(), false)->isDone(), 'Brought back with no quota left');
		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		self::assertSame($before['used'], $this->quota($uid)['used']);
		// Read on the disk: Nextcloud 32.0.15 opens no file at all, not even
		// for reading, while a user has no quota left (fixed after it).
		self::assertTrue($content === file_get_contents($this->physicalPath($this->file($uid, 'a.jpg'))));
	}

	/**
	 * Every download would otherwise be a database write; one a day per file
	 * is enough to know whether it is in use (design §8.1).
	 */
	public function testRepeatedDownloadsAreRecordedOnceADay(): void {
		$uid = $this->createUser();
		$file = $this->writeFile($uid, 'a.jpg', self::randomContent(100_000));
		$access = Server::get(\OCA\NcTier\Db\AccessRepository::class);

		self::assertSame(200, $this->dav('GET', $uid, 'a.jpg')['status']);
		self::assertGreaterThan(time() - 120, (int)$access->lastAccess($file->getId()));
		$access->record($file->getId(), 1_000_000);
		self::assertSame(200, $this->dav('GET', $uid, 'a.jpg')['status']);

		self::assertSame(1_000_000, $access->lastAccess($file->getId()), 'The second download the same day is not written');
	}

	/**
	 * Pictures show as previews: a thumbnail in a folder and the picture in
	 * the viewer leave a cold file cold, are no use of the file, and work
	 * while the NAS is offline once made. Only the real file (a download)
	 * comes from the NAS (design §8.5).
	 */
	public function testPreviewsOfColdPicturesLeaveThemCold(): void {
		$uid = $this->createUser();
		$this->props($uid, '');
		// No previews made before tiering: the first ones are made now. The
		// folder is called Preview: only preview routes are previews, never a
		// WebDAV path.
		$file = $this->writeFile($uid, 'Preview/a.jpg', $content = self::photo());
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'Preview/a.jpg'));
		$access = Server::get(\OCA\NcTier\Db\AccessRepository::class)->lastAccess($file->getId());
		$queue = Server::get(RecallQueue::class);
		$preview = fn (int $width, int $height): array => $this->request('GET',
			self::BASE . '/index.php/core/preview?fileId=' . $file->getId() . '&x=' . $width . '&y=' . $height . '&a=true', $uid);

		foreach ([[64, 64], [1920, 1080]] as [$width, $height]) {
			$response = $preview($width, $height);
			self::assertSame(200, $response['status'], $width . ' px');
			self::assertStringStartsWith('image/', (string)($response['headers']['content-type'] ?? ''));
		}

		$this->assertPlaceholder($this->file($uid, 'Preview/a.jpg'));
		self::assertNotContains($file->getId(), $queue->due(time() + 3600, 1000), 'A preview does not bring the file back');
		self::assertSame($access, Server::get(\OCA\NcTier\Db\AccessRepository::class)->lastAccess($file->getId()), 'A preview is no use of the file');

		$online = $this->stores->config();
		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		try {
			self::assertSame(200, $preview(1920, 1080)['status'], 'Previews need no NAS once made');
			self::assertSame(200, $preview(256, 256)['status']);
		} finally {
			$this->stores->saveConfig($online);
			$this->nasIsBack();
		}

		self::assertTrue($content === $this->dav('GET', $uid, 'Preview/a.jpg')['body'], 'The real file comes from the NAS');
		self::assertContains($file->getId(), $queue->due(time() + 3600, 1000), 'and is brought back');
	}

	public function testReadingQueuesNoRecallWhenRecallOnAccessIsOff(): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$file = $this->writeFile($uid, 'a.jpg', $content);
		$this->age($file);
		$this->tier();
		$this->settings->set('recall_on_access', 'no');

		self::assertTrue($content === $this->dav('GET', $uid, 'a.jpg')['body']);
		self::assertNotContains($file->getId(), Server::get(RecallQueue::class)->due(time() + 60, 1000));
		$this->assertPlaceholder($this->file($uid, 'a.jpg'));
	}

	public function testRangeRequestsOnColdFile(): void {
		$uid = $this->createUser();
		$content = self::randomContent(1_500_000);
		$file = $this->writeFile($uid, 'movie.mp4', $content);
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($uid, 'movie.mp4'));
		$size = strlen($content);

		foreach ([[100_000, 100_999], [0, 9], [$size - 10, $size - 1], [700_000, 1_400_000]] as [$from, $to]) {
			$response = $this->dav('GET', $uid, 'movie.mp4', null, ['Range' => 'bytes=' . $from . '-' . $to]);
			self::assertSame(206, $response['status'], 'Range ' . $from . '-' . $to);
			self::assertSame(sprintf('bytes %d-%d/%d', $from, $to, $size), $response['headers']['content-range'] ?? null);
			self::assertTrue(substr($content, $from, $to - $from + 1) === $response['body'], 'Range ' . $from . '-' . $to . ' must return the right bytes');
		}
		$response = $this->dav('GET', $uid, 'movie.mp4', null, ['Range' => 'bytes=-5000']);
		self::assertSame(206, $response['status']);
		self::assertTrue(substr($content, -5000) === $response['body']);
	}

	public function testNasOfflineOverHttp(): void {
		$uid = $this->createUser();
		$this->loginAsUser($uid);
		$a = $this->writeFile($uid, 'a.jpg', $contentA = self::randomContent(300_000));
		$b = $this->writeFile($uid, 'b.jpg', $contentB = self::randomContent(300_000));
		$this->age($a);
		$this->age($b);
		$this->tier();
		$this->logout();
		$before = $this->snapshot($uid, ['a.jpg']);
		$config = $this->stores->config();

		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		$this->stores->markUp();
		try {
			$response = $this->dav('GET', $uid, 'a.jpg');
			self::assertSame(503, $response['status'], 'A cold file must fail with a retryable error while the NAS is offline');
			self::assertFalse(str_contains($response['body'], 'NCTIER-PLACEHOLDER'), 'Placeholder bytes must never be served');
			self::assertStringContainsString('<s:message>This file is stored on the NAS, which cannot be reached at the moment. Try again later. '
				. 'If this lasts, contact your administrator.</s:message>', $response['body'], 'The user learns why, and what to do');
			self::assertSame('60', $response['headers']['retry-after'] ?? null);
			// The Files app asks with HEAD before a download, and takes a file
			// that fails it for deleted: it would vanish from the list.
			self::assertSame(200, $this->dav('HEAD', $uid, 'a.jpg')['status'], 'HEAD reads nothing and is left alone');
			self::assertSame($before, $this->snapshot($uid, ['a.jpg']), 'Listing must keep working unchanged');

			self::assertSame(201, $this->dav('PUT', $uid, 'new.jpg', 'uploaded while offline')['status']);
			self::assertSame('uploaded while offline', $this->dav('GET', $uid, 'new.jpg')['body']);
			self::assertSame(204, $this->dav('PUT', $uid, 'a.jpg', 'edited while offline')['status']);
			self::assertSame('edited while offline', $this->dav('GET', $uid, 'a.jpg')['body']);
			self::assertSame(204, $this->dav('DELETE', $uid, 'b.jpg')['status']);
		} finally {
			$this->stores->saveConfig($config);
			$this->nasIsBack();
		}

		// Nothing was lost: the old content of a.jpg is a version, b.jpg is in the trash bin.
		$user = Server::get(IUserManager::class)->get($uid);
		$this->loginAsUser($uid);
		$versions = Server::get(IVersionManager::class);
		$current = $this->file($uid, 'a.jpg');
		$old = array_filter($versions->getVersionsForFile($user, $current), static function ($version) use ($versions, $current, $contentA): bool {
			// Nextcloud lists the current content as a version, too.
			if ((int)$version->getRevisionId() === $current->getMTime()) {
				return false;
			}
			$handle = $versions->read($version);
			return is_resource($handle) && stream_get_contents($handle) === $contentA;
		});
		self::assertCount(1, $old, 'The content edited away while offline must be kept as a version');

		$trash = Server::get(ITrashManager::class);
		$items = array_values(array_filter($trash->listTrashRoot($user), static fn ($item): bool => $item->getName() === 'b.jpg'));
		self::assertCount(1, $items);
		$trash->restoreItem($items[0]);
		$this->logout();
		self::assertTrue($contentB === $this->dav('GET', $uid, 'b.jpg')['body']);
	}

	/**
	 * Folders and placeholders are local: browsing a folder of cold files,
	 * restoring a cold file from the trash bin and restoring a cold version
	 * all work while the NAS is offline, and show the right state.
	 */
	public function testBrowsingAndRestoringNeedNoNas(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'Album/a.jpg', $a = self::randomContent(300_000));
		$this->coldFile($uid, 'Album/b.jpg', $b = self::randomContent(300_000));
		$this->coldFile($uid, 'Album/c.jpg');
		// The cold content of a.jpg becomes a version, b.jpg goes to the trash.
		self::assertSame(204, $this->dav('PUT', $uid, 'Album/a.jpg', 'newer content')['status']);
		$this->loginAsUser($uid);
		$this->file($uid, 'Album/b.jpg')->delete();
		$this->logout();
		$config = $this->stores->config();

		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		$this->stores->markUp();
		try {
			$listing = $this->listedStates($uid, 'Album');
			self::assertSame(['folder', 'cold', 'hot'], [$listing['Album'][0], $listing['c.jpg'][0], $listing['a.jpg'][0]]);
			self::assertArrayNotHasKey('b.jpg', $listing);

			$this->loginAsUser($uid);
			$user = Server::get(IUserManager::class)->get($uid);
			$trash = Server::get(ITrashManager::class);
			$items = array_values(array_filter($trash->listTrashRoot($user), static fn ($item): bool => $item->getName() === 'b.jpg'));
			self::assertCount(1, $items);
			$trash->restoreItem($items[0]);
			$versions = Server::get(IVersionManager::class);
			$current = $this->file($uid, 'Album/a.jpg');
			$older = array_values(array_filter($versions->getVersionsForFile($user, $current),
				static fn ($version): bool => (int)$version->getRevisionId() !== $current->getMTime()));
			self::assertCount(1, $older);
			$versions->rollback($older[0]);
			$this->logout();

			$listing = $this->listedStates($uid, 'Album');
			self::assertSame('cold', $listing['b.jpg'][0], 'Restored from the trash bin while offline');
			self::assertSame('cold', $listing['a.jpg'][0], 'Its cold version restored while offline');
			self::assertSame(503, $this->dav('GET', $uid, 'Album/b.jpg')['status'], 'Its content waits for the NAS');
		} finally {
			$this->stores->saveConfig($config);
			$this->nasIsBack();
		}

		self::assertTrue($a === $this->dav('GET', $uid, 'Album/a.jpg')['body']);
		self::assertTrue($b === $this->dav('GET', $uid, 'Album/b.jpg')['body']);
	}

	/**
	 * Downloading a folder as a ZIP file (the Files app's "Download" of a
	 * folder) carries the real content of its cold files.
	 */
	public function testZipDownloadOfAFolderWithColdFiles(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'Trip/cold.jpg', $cold = self::randomContent(300_000));
		$this->writeFile($uid, 'Trip/hot.txt', $hot = 'not tiered');

		$response = $this->dav('GET', $uid, 'Trip', null, ['Accept' => 'application/zip']);
		self::assertSame(200, $response['status'], substr($response['body'], 0, 500));

		$path = tempnam(sys_get_temp_dir(), 'nctier-zip');
		file_put_contents($path, $response['body']);
		try {
			$zip = new \ZipArchive();
			self::assertTrue($zip->open($path) === true, 'A valid ZIP file');
			$entries = [];
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$entries[basename((string)$zip->getNameIndex($i))] = $zip->getFromIndex($i);
			}
			$zip->close();
		} finally {
			unlink($path);
		}
		self::assertTrue(($entries['cold.jpg'] ?? null) === $cold, 'The cold file with its real content');
		self::assertSame($hot, $entries['hot.txt'] ?? null);
	}

	/**
	 * A ZIP file is streamed: a cold file that cannot be read in the middle
	 * would only break it. While the NAS is offline, a ZIP download that
	 * contains cold files is refused before it starts; one without cold files
	 * works as always.
	 */
	public function testZipDownloadWhileTheNasIsOfflineFailsBeforeItStarts(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'Trip/cold.jpg');
		$this->writeFile($uid, 'Trip/hot.txt', 'not tiered');
		$this->writeFile($uid, 'Notes/hot.txt', 'only hot files');
		$config = $this->stores->config();

		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		$this->stores->markUp();
		try {
			$refused = $this->dav('GET', $uid, 'Trip', null, ['Accept' => 'application/zip']);
			self::assertSame(503, $refused['status'], 'Refused before the first byte');
			self::assertStringStartsNotWith('PK', $refused['body'], 'No ZIP file');
			self::assertStringContainsString('Some of the files are stored on the NAS, which cannot be reached at the moment.', $refused['body']);
			self::assertSame(503, $this->request('GET', $this->davUrl($uid, 'Trip') . '?accept=zip', $uid)['status'], 'Also the way the Files app asks');

			self::assertSame(200, $this->dav('GET', $uid, 'Notes', null, ['Accept' => 'application/zip'])['status'], 'No cold file, no NAS needed');
			$hotOnly = $this->request('GET', $this->davUrl($uid, 'Trip') . '?accept=zip&files=' . rawurlencode((string)json_encode(['hot.txt'])), $uid);
			self::assertSame(200, $hotOnly['status'], 'Only the hot file chosen');
			self::assertStringStartsWith('PK', $hotOnly['body']);
		} finally {
			$this->stores->saveConfig($config);
			$this->nasIsBack();
		}

		self::assertSame(200, $this->dav('GET', $uid, 'Trip', null, ['Accept' => 'application/zip'])['status'], 'Works again once the NAS is back');
	}

	/**
	 * Over WebDAV, sync clients show the message next to the file: in the
	 * user's language. The outage is logged once when it starts and once
	 * when it ends; the failed downloads themselves are no errors of the
	 * server, which Nextcloud would log as critical, each with a stack trace.
	 */
	public function testAColdFileThatCannotBeOpenedSaysWhyInTheLanguageOfTheUser(): void {
		$uid = $this->createUser();
		Server::get(IConfig::class)->setUserValue($uid, 'core', 'lang', 'de');
		$this->coldFile($uid, 'a.jpg');
		$this->coldFile($uid, 'b.jpg');
		$config = $this->stores->config();
		$log = $this->logEnd();

		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		try {
			$first = $this->dav('GET', $uid, 'a.jpg');
			$second = $this->dav('GET', $uid, 'b.jpg');
		} finally {
			$this->stores->saveConfig($config);
			$this->nasIsBack();
		}

		self::assertSame(503, $first['status']);
		self::assertStringContainsString('<s:message>Diese Datei liegt auf dem NAS, das gerade nicht erreichbar ist. Versuche es später noch einmal. '
			. 'Wenn das länger so bleibt, wende dich an deine Administration.</s:message>', $first['body']);
		self::assertSame(503, $second['status'], 'Also while the circuit breaker is open');
		self::assertStringContainsString('Diese Datei liegt auf dem NAS', $second['body']);

		$entries = $this->loggedSince($log);
		$messages = static fn (callable $filter): array => array_values(array_map(static fn (array $entry): string => (string)($entry['message'] ?? ''), array_filter($entries, $filter)));
		self::assertSame([], $messages(static fn (array $entry): bool => ($entry['user'] ?? '') === $uid && (int)($entry['level'] ?? 0) >= 3),
			'No error, let alone a critical one, for a download the NAS cannot serve');
		self::assertCount(1, $messages(static fn (array $entry): bool => str_contains((string)($entry['message'] ?? ''), 'The cold storage cannot be reached')), 'The outage is logged once');
		self::assertCount(1, $messages(static fn (array $entry): bool => str_contains((string)($entry['message'] ?? ''), 'The cold storage can be reached again')), 'and its end');
	}

	/**
	 * While the NAS cannot be reached, the Files app marks cold files as not
	 * available, and the sidebar says why (src/files.js).
	 */
	public function testTheFilesAppShowsWhileTheNasCannotBeReached(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'Album/a.jpg');
		$this->writeFile($uid, 'Album/hot.txt', 'not tiered');
		$fileId = $this->file($uid, 'Album/a.jpg')->getId();
		self::assertSame(['a.jpg' => 'false', 'hot.txt' => 'false'], $this->listedOffline($uid, 'Album'));
		self::assertFalse($this->appApi('GET', '/api/files/' . $fileId, $uid)['json']['nasOffline'] ?? null);
		$config = $this->stores->config();

		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		try {
			self::assertSame(503, $this->dav('GET', $uid, 'Album/a.jpg')['status']);
			self::assertSame(['a.jpg' => 'true', 'hot.txt' => 'true'], $this->listedOffline($uid, 'Album'), 'Known to be offline once a file did not open');
			self::assertTrue($this->appApi('GET', '/api/files/' . $fileId, $uid)['json']['nasOffline'] ?? null);
		} finally {
			$this->stores->saveConfig($config);
			$this->nasIsBack();
		}

		self::assertSame(['a.jpg' => 'false', 'hot.txt' => 'false'], $this->listedOffline($uid, 'Album'), 'and no longer once it is back');
		self::assertFalse($this->appApi('GET', '/api/files/' . $fileId, $uid)['json']['nasOffline'] ?? null);
	}

	/**
	 * The NAS answers, but no longer has a file's object: nothing the user
	 * can wait out. The message says so, and the object is marked missing,
	 * which pauses tiering and garbage collection and tells the
	 * administrators (design §9.5, §10.1).
	 */
	public function testAColdFileWhoseObjectIsMissingSaysSoAndTellsTheAdministrators(): void {
		$uid = $this->createUser();
		$placeholder = $this->coldFile($uid, 'lost.jpg');
		unlink($this->objectPath($placeholder));

		$response = $this->dav('GET', $uid, 'lost.jpg');
		self::assertSame(503, $response['status']);
		self::assertStringContainsString('<s:message>This file cannot be opened because its copy on the NAS is missing or damaged. '
			. 'Contact your administrator.</s:message>', $response['body']);
		self::assertArrayNotHasKey('retry-after', $response['headers'], 'Waiting does not help');
		self::assertSame(ObjectState::MISSING, Server::get(ObjectRepository::class)->findByKey($placeholder->storeId, $placeholder->objectKey)?->state);
		self::assertArrayHasKey('objects-missing', Server::get(HealthService::class)->problems(false), 'Administrators are notified');
	}

	public function testSharesAndPublicLinksServeColdFiles(): void {
		$owner = $this->createUser();
		$recipient = $this->createUser();
		$content = self::randomContent(400_000);
		$file = $this->writeFile($owner, 'shared.jpg', $content);
		$this->age($file);
		$this->tier();
		$this->assertPlaceholder($this->file($owner, 'shared.jpg'));

		$this->loginAsUser($owner);
		$shares = Server::get(IShareManager::class);
		$userShare = $shares->newShare();
		$userShare->setNode($this->file($owner, 'shared.jpg'))
			->setShareType(IShare::TYPE_USER)
			->setSharedWith($recipient)
			->setSharedBy($owner)
			->setPermissions(Constants::PERMISSION_READ);
		$shares->createShare($userShare);
		$link = $shares->newShare();
		$link->setNode($this->file($owner, 'shared.jpg'))
			->setShareType(IShare::TYPE_LINK)
			->setSharedBy($owner)
			->setPermissions(Constants::PERMISSION_READ);
		$token = $shares->createShare($link)->getToken();
		$this->logout();

		$response = $this->dav('GET', $recipient, 'shared.jpg');
		self::assertSame(200, $response['status']);
		self::assertTrue($content === $response['body'], 'A share recipient must get the exact content');

		$response = $this->request('GET', self::BASE . '/s/' . $token . '/download', null);
		self::assertSame(200, $response['status']);
		self::assertTrue($content === $response['body'], 'A public link must deliver the exact content');
		$this->assertPlaceholder($this->file($owner, 'shared.jpg'));
	}

	/**
	 * A visitor of a public link learns why a cold file does not download,
	 * without the administrator, who is not theirs (design §10.1). The
	 * attempt uses up none of the link's downloads: files_downloadlimit
	 * counts a file when it is read, and the NAS is asked before.
	 */
	public function testAPublicLinkToAColdFileSaysWhyWhileTheNasIsOffline(): void {
		$owner = $this->createUser();
		$this->coldFile($owner, 'shared.jpg', $content = self::randomContent(300_000));
		$this->loginAsUser($owner);
		$shares = Server::get(IShareManager::class);
		$link = $shares->newShare();
		$link->setNode($this->file($owner, 'shared.jpg'))->setShareType(IShare::TYPE_LINK)->setSharedBy($owner)->setPermissions(Constants::PERMISSION_READ);
		$token = $shares->createShare($link)->getToken();
		$this->logout();
		$limited = Server::get(IAppManager::class)->isEnabledForUser('files_downloadlimit');
		if ($limited) {
			$set = $this->request('PUT', self::BASE . '/ocs/v2.php/apps/files_downloadlimit/api/v1/' . rawurlencode($token) . '/limit', $owner,
				(string)json_encode(['limit' => 1]), ['OCS-APIREQUEST' => 'true', 'Accept' => 'application/json', 'Content-Type' => 'application/json']);
			self::assertSame(200, $set['status'], $set['body']);
		}
		// Where the Files app of a public link downloads from.
		$url = self::BASE . '/public.php/dav/files/' . rawurlencode($token) . '/';
		$config = $this->stores->config();

		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		try {
			$refused = $this->request('GET', $url, null);
		} finally {
			$this->stores->saveConfig($config);
			$this->nasIsBack();
		}

		self::assertSame(503, $refused['status']);
		self::assertStringContainsString('<s:message>This file is stored on the NAS, which cannot be reached at the moment. Try again later.</s:message>',
			$refused['body'], 'Without the administrator, who is not theirs');
		$response = $this->request('GET', $url, null);
		self::assertSame(200, $response['status'], $limited ? 'The failed attempt used up none of the downloads' : $response['body']);
		self::assertTrue($content === $response['body']);
	}

	/**
	 * Does an older version of the file hold exactly $content?
	 */
	private function hasVersionWith(string $uid, string $path, string $content): bool {
		$user = Server::get(IUserManager::class)->get($uid);
		$versions = Server::get(IVersionManager::class);
		$current = $this->file($uid, $path);
		foreach ($versions->getVersionsForFile($user, $current) as $version) {
			// Nextcloud lists the current content as a version, too.
			if ((int)$version->getRevisionId() === $current->getMTime()) {
				continue;
			}
			$handle = $versions->read($version);
			if (is_resource($handle) && stream_get_contents($handle) === $content) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Used and available bytes as WebDAV reports them for the user's root.
	 *
	 * @return array{used: string, available: string}
	 */
	private function quota(string $uid): array {
		$body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:quota-used-bytes/><d:quota-available-bytes/></d:prop></d:propfind>';
		$response = $this->dav('PROPFIND', $uid, '', $body, ['Depth' => '0', 'Content-Type' => 'application/xml']);
		self::assertSame(207, $response['status']);
		preg_match('#<d:quota-used-bytes>(\d+)</d:quota-used-bytes>#', $response['body'], $used);
		preg_match('#<d:quota-available-bytes>(-?\d+)</d:quota-available-bytes>#', $response['body'], $available);
		return ['used' => $used[1] ?? '', 'available' => $available[1] ?? ''];
	}

	/**
	 * The NAS is reachable again. The web server's circuit breaker lives in
	 * the distributed cache, which this process does not share (with
	 * PHPUNIT_RUN, Nextcloud gives the test process its own in-memory
	 * caches), so clear it the way an administrator would: with a successful
	 * occ nctier:store:test, which reaches Redis, and with the connection
	 * test of the admin page, which runs in the web server and so also
	 * reaches a breaker kept in APCu when there is no Redis.
	 */
	private function nasIsBack(): void {
		$this->stores->markUp();
		$this->occ('nctier:store:test');
		$admin = $this->createUser();
		Server::get(\OCP\IGroupManager::class)->get('admin')?->addUser(Server::get(IUserManager::class)->get($admin));
		$response = $this->request('POST', self::BASE . '/index.php/apps/nctier/api/store/test', $admin, '{}',
			['OCS-APIREQUEST' => 'true', 'Accept' => 'application/json', 'Content-Type' => 'application/json']);
		self::assertSame(200, $response['status'], $response['body']);
		self::assertStringContainsString('"ok":true', $response['body']);
	}

	/**
	 * nc:nctier-offline of the files in a folder, from one PROPFIND.
	 *
	 * @return array<string, string>
	 */
	private function listedOffline(string $uid, string $folder): array {
		$body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns"><d:prop><nc:nctier-offline/></d:prop></d:propfind>';
		$response = $this->dav('PROPFIND', $uid, $folder, $body, ['Depth' => '1', 'Content-Type' => 'application/xml']);
		self::assertSame(207, $response['status'], $response['body']);
		$document = new \DOMDocument();
		self::assertTrue($document->loadXML($response['body']));
		$xpath = new \DOMXPath($document);
		$xpath->registerNamespace('d', 'DAV:');
		$xpath->registerNamespace('nc', 'http://nextcloud.org/ns');
		$seen = [];
		foreach ($xpath->query('//d:response') as $entry) {
			$value = (string)$xpath->evaluate('string(d:propstat[contains(d:status, " 200 ")]/d:prop/nc:nctier-offline)', $entry);
			if ($value !== '') {
				$seen[basename(rawurldecode((string)$xpath->evaluate('string(d:href)', $entry)))] = $value;
			}
		}
		ksort($seen);
		return $seen;
	}

	/**
	 * @param list<string> $paths
	 * @return array<string, array<string, string>>
	 */
	private function snapshot(string $uid, array $paths): array {
		$snapshot = [];
		foreach ($paths as $path) {
			$snapshot[$path] = $this->props($uid, $path);
		}
		return $snapshot;
	}

	/**
	 * What a sync client sees of a file or folder.
	 *
	 * @return array<string, string>
	 */
	private function props(string $uid, string $path): array {
		$response = $this->dav('PROPFIND', $uid, $path, self::PROPFIND, ['Depth' => '0', 'Content-Type' => 'application/xml']);
		self::assertSame(207, $response['status'], $response['body']);
		$document = new \DOMDocument();
		self::assertTrue($document->loadXML($response['body']));
		$xpath = new \DOMXPath($document);
		$xpath->registerNamespace('d', 'DAV:');
		$xpath->registerNamespace('oc', 'http://owncloud.org/ns');
		$props = [];
		foreach (['d:getetag', 'd:getcontentlength', 'd:getlastmodified', 'oc:fileid', 'oc:size'] as $name) {
			$props[$name] = (string)$xpath->evaluate('string(//d:propstat[contains(d:status, " 200 ")]/d:prop/' . $name . ')');
		}
		self::assertNotSame('', $props['d:getetag']);
		return $props;
	}
}
