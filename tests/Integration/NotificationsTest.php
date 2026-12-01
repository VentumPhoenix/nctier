<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\BackgroundJob\HealthJob;
use OCA\NcTier\Notification\Notifier;
use OCA\NcTier\Notification\ProblemNotifications;
use OCA\NcTier\Store\StoreConfig;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\IManager;
use OCP\Server;

/**
 * Administrators are told about problems in Nextcloud's notifications, and
 * the notification goes once the problem is resolved (design §10.2). Users
 * are told why a cold file did not open (§10.1).
 */
final class NotificationsTest extends IntegrationTestCase {
	use HttpClient;

	private string $admin;

	protected function setUp(): void {
		parent::setUp();
		// Cron loads every app; the test bootstrap only loads nctier.
		\OC_App::loadApp('notifications');
		// Start without problems notified by earlier tests.
		$this->settings->set('notified_problems', '[]');
		$this->settings->set('problems_since', '{}');
		$this->admin = $this->createUser();
		Server::get(IGroupManager::class)->get('admin')?->addUser(Server::get(IUserManager::class)->get($this->admin));
	}

	/**
	 * A damaged placeholder stops garbage collection for everybody; the
	 * notification must say which file it is (design §4.3).
	 */
	public function testDamagedPlaceholderIsNotifiedWithItsPathUntilItIsGone(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'broken.jpg');
		$physical = $this->physicalPath($this->file($uid, 'broken.jpg'));
		self::flipByte($physical, 500);
		$this->sweepAndCollect();

		$this->runHealthJob();
		$this->runHealthJob();
		$notifications = $this->notifications('sweep-incomplete');
		self::assertCount(1, $notifications, 'Notified once, not at every check');
		self::assertStringContainsString($physical, $notifications[0]['message']);

		$this->deletePermanently($uid, 'broken.jpg');
		[$sweep] = $this->sweepAndCollect();
		self::assertTrue($sweep->isComplete(), (string)$sweep->errorSummary());
		$this->runHealthJob();
		self::assertSame([], $this->notifications('sweep-incomplete'), 'Withdrawn once resolved');
	}

	/**
	 * A NAS that reboots is not worth a message; one that stays away is.
	 */
	public function testOfflineNasIsNotifiedOnlyWhenItStaysOffline(): void {
		$online = $this->stores->config();
		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		try {
			$this->runHealthJob();
			self::assertSame([], $this->notifications('store-offline'), 'Not at the first failed check');

			$since = json_decode($this->settings->get('problems_since', '{}'), true);
			$since['store-offline'] -= ProblemNotifications::DELAYS['store-offline'] + 1;
			$this->settings->set('problems_since', json_encode($since));
			$this->runHealthJob();
			self::assertCount(1, $this->notifications('store-offline'));
		} finally {
			$this->stores->saveConfig($online);
		}
		$this->runHealthJob();
		self::assertSame([], $this->notifications('store-offline'), 'Withdrawn once the NAS is back');
	}

	/**
	 * A failed download often shows no reason at all, in the browser or in
	 * an app: the user is told in a notification. Once, however many files
	 * fail; withdrawn as soon as the NAS can be reached again.
	 */
	public function testAUserWhoseColdFileDidNotOpenIsToldOnceUntilTheNasIsBack(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg');
		$this->coldFile($uid, 'b.jpg');
		$fileId = $this->file($uid, 'a.jpg')->getId();
		$online = $this->stores->config();

		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		try {
			self::assertSame(503, $this->dav('GET', $uid, 'a.jpg')['status']);
			self::assertSame(503, $this->dav('GET', $uid, 'b.jpg')['status']);
			self::assertSame([['problem' => 'offline', 'name' => 'a.jpg', 'fileId' => $fileId, 'folder' => false]], $this->userNotices($uid),
				'Told once, about the first file, not about every file');
			$this->runHealthJob();
			self::assertCount(1, $this->userNotices($uid), 'Kept while the NAS is offline');
		} finally {
			$this->stores->saveConfig($online);
		}

		$this->runHealthJob();
		self::assertSame([], $this->userNotices($uid), 'Withdrawn once the NAS is back');
	}

	/**
	 * What the notification says, in the user's language.
	 */
	public function testTheUserIsToldWhatHappenedAndWhatToDo(): void {
		$uid = $this->createUser();
		$notice = function (array $parameters, string $language) use ($uid): \OCP\Notification\INotification {
			$notification = Server::get(IManager::class)->createNotification();
			$notification->setApp('nctier')->setUser($uid)->setObject('cold-file', (string)$parameters['problem'])
				->setSubject('cold-file', $parameters)->setDateTime(new \DateTime());
			return Server::get(Notifier::class)->prepare($notification, $language);
		};

		$offline = $notice(['problem' => 'offline', 'name' => 'a.jpg', 'fileId' => 42, 'folder' => false], 'en');
		self::assertSame('“a.jpg” could not be opened', $offline->getParsedSubject());
		self::assertSame('This file is stored on the NAS, which cannot be reached at the moment. Try again later. If this lasts, contact your administrator.',
			$offline->getParsedMessage());
		self::assertStringContainsString('/f/42', $offline->getLink(), 'Opens the file, to try again');

		$informal = $notice(['problem' => 'offline', 'name' => 'a.jpg', 'fileId' => 42, 'folder' => false], 'de');
		self::assertSame('„a.jpg“ konnte nicht geöffnet werden', $informal->getParsedSubject());
		self::assertSame('Diese Datei liegt auf dem NAS, das gerade nicht erreichbar ist. Versuche es später noch einmal. '
			. 'Wenn das länger so bleibt, wende dich an deine Administration.', $informal->getParsedMessage());
		// Nextcloud 31 drops the underscore of a language asked for by name.
		if (Server::get(IFactory::class)->get('nctier', 'de_DE')->getLanguageCode() === 'de_DE') {
			$formal = $notice(['problem' => 'offline', 'name' => 'a.jpg', 'fileId' => 42, 'folder' => false], 'de_DE');
			self::assertSame('Diese Datei liegt auf dem NAS, das gerade nicht erreichbar ist. Versuchen Sie es später noch einmal. '
				. 'Wenn das länger so bleibt, wenden Sie sich an Ihre Administration.', $formal->getParsedMessage());
		}

		$folder = $notice(['problem' => 'offline', 'name' => 'Trip', 'fileId' => 7, 'folder' => true], 'en');
		self::assertSame('“Trip” could not be downloaded', $folder->getParsedSubject());
		self::assertStringStartsWith('Some of the files are stored on the NAS, which cannot be reached at the moment.', $folder->getParsedMessage());

		$damaged = $notice(['problem' => 'damaged', 'name' => 'lost.jpg', 'fileId' => 0, 'folder' => false], 'de');
		self::assertSame('Diese Datei lässt sich nicht öffnen, weil ihre Kopie auf dem NAS fehlt oder beschädigt ist. Wende dich an deine Administration.',
			$damaged->getParsedMessage());
		self::assertSame('', $damaged->getLink(), 'No link without a file');
	}

	public function testNotificationIsShownWithItsMessageAndALinkToTheAdminPage(): void {
		$notification = Server::get(IManager::class)->createNotification();
		$notification->setApp('nctier')->setUser($this->admin)->setObject('problem', 'disk-low')
			->setSubject('problem', ['message' => 'Only 1.0 GiB free on the local disk'])->setDateTime(new \DateTime());

		$prepared = Server::get(Notifier::class)->prepare($notification, 'en');

		self::assertSame('Cold storage needs attention', $prepared->getParsedSubject());
		self::assertSame('Only 1.0 GiB free on the local disk', $prepared->getParsedMessage());
		self::assertStringContainsString('/settings/admin/nctier', $prepared->getLink());
	}

	/**
	 * A cron run: a process of its own, which reads the app config afresh.
	 */
	private function runHealthJob(): void {
		Server::get(IAppConfig::class)->clearCache();
		$job = Server::get(HealthJob::class);
		$method = new \ReflectionMethod($job, 'run');
		$method->invoke($job, null);
	}

	/**
	 * What a user was told about cold files that did not open.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function userNotices(string $uid): array {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('subject_parameters')->from('notifications')
			->where($qb->expr()->eq('app', $qb->createNamedParameter('nctier')))
			->andWhere($qb->expr()->eq('user', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('object_type', $qb->createNamedParameter('cold-file')));
		$found = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$found[] = (array)json_decode((string)$row['subject_parameters'], true);
		}
		return $found;
	}

	/**
	 * Notifications of this app for the test administrator about one problem.
	 *
	 * @return list<array{message: string}>
	 */
	private function notifications(string $problem): array {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('subject_parameters')->from('notifications')
			->where($qb->expr()->eq('app', $qb->createNamedParameter('nctier')))
			->andWhere($qb->expr()->eq('user', $qb->createNamedParameter($this->admin)))
			->andWhere($qb->expr()->eq('object_type', $qb->createNamedParameter('problem')))
			->andWhere($qb->expr()->eq('object_id', $qb->createNamedParameter($problem)));
		$found = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$parameters = json_decode((string)$row['subject_parameters'], true);
			$found[] = ['message' => (string)($parameters['message'] ?? '')];
		}
		return $found;
	}
}
