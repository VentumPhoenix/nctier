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
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Server;

/**
 * Administrators are told about problems in Nextcloud's notifications, and
 * the notification goes once the problem is resolved (design §10.2).
 */
final class NotificationsTest extends IntegrationTestCase {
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

	public function testNotificationIsShownWithItsMessageAndALinkToTheAdminPage(): void {
		$notification = Server::get(IManager::class)->createNotification();
		$notification->setApp('nctier')->setUser($this->admin)->setObject('problem', 'disk-low')
			->setSubject('problem', ['message' => 'Only 1.0 GiB free on the local disk'])->setDateTime(new \DateTime());

		$prepared = Server::get(Notifier::class)->prepare($notification, 'en');

		self::assertSame('Cold storage needs attention', $prepared->getParsedSubject());
		self::assertSame('Only 1.0 GiB free on the local disk', $prepared->getParsedMessage());
		self::assertStringContainsString('/settings/admin/nctier', $prepared->getLink());
	}

	private function runHealthJob(): void {
		$job = Server::get(HealthJob::class);
		$method = new \ReflectionMethod($job, 'run');
		$method->invoke($job, null);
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
