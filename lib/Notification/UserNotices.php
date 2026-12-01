<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Notification;

use OCA\NcTier\AppInfo\Application;
use OCA\NcTier\Service\ColdFileProblem;
use OCA\NcTier\Service\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IUserSession;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;

/**
 * Tells users in Nextcloud's notifications why a cold file did not open
 * (design §10.1). A failed download in the browser or in an app often shows
 * no reason at all; the notification reaches the user in the web interface,
 * the desktop client and the mobile apps.
 *
 * Each user is told once for each kind of problem, however many files fail:
 * a sync client that tries a whole folder of cold files leaves one
 * notification, not hundreds. Those about an offline NAS are withdrawn as
 * soon as it can be reached again.
 */
class UserNotices {
	public const OBJECT_TYPE = 'cold-file';
	public const SUBJECT = 'cold-file';
	/** Set while users have been told that the NAS cannot be reached. */
	private const TOLD_OFFLINE = 'users_told_offline';
	/** Seconds in which a user is not asked about again, sparing the database. */
	private const QUIET = 600;

	private ICache $cache;

	public function __construct(
		private readonly IManager $notifications,
		private readonly IUserSession $userSession,
		private readonly Settings $settings,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('nctier');
	}

	/**
	 * The user of this request could not open a cold file, or download a
	 * folder with cold files as a ZIP file.
	 *
	 * @param string $problem a ColdFileProblem
	 * @param string $name the name of the file or folder
	 * @param int $fileId its id, for a link to it; 0 if unknown
	 */
	public function couldNotOpen(string $problem, string $name, int $fileId, bool $folder = false): void {
		$uid = $this->userSession->getUser()?->getUID();
		if ($uid === null || $uid === '') {
			return;
		}
		$quiet = 'told/' . md5($uid . '/' . $problem);
		if ($this->cache->get($quiet) !== null) {
			return;
		}
		$this->cache->set($quiet, 1, self::QUIET);
		try {
			$notification = $this->notifications->createNotification();
			$notification->setApp(Application::APP_ID)
				->setUser($uid)
				->setObject(self::OBJECT_TYPE, $problem);
			if ($this->notifications->getCount($notification) > 0) {
				return;
			}
			if ($problem === ColdFileProblem::OFFLINE) {
				$this->settings->set(self::TOLD_OFFLINE, 'yes');
			}
			$notification->setDateTime(new \DateTime('@' . $this->time->getTime()))
				->setSubject(self::SUBJECT, ['problem' => $problem, 'name' => $name, 'fileId' => $fileId, 'folder' => $folder]);
			$this->notifications->notify($notification);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not tell {user} that a cold file did not open: {message}', [
				'app' => Application::APP_ID, 'user' => $uid, 'message' => $e->getMessage(), 'exception' => $e,
			]);
		}
	}

	/**
	 * The NAS can be reached again: withdraw what told users it could not.
	 */
	public function nasIsBack(): void {
		if ($this->settings->get(self::TOLD_OFFLINE, '') === '') {
			return;
		}
		$this->settings->set(self::TOLD_OFFLINE, '');
		$notification = $this->notifications->createNotification();
		$notification->setApp(Application::APP_ID)->setObject(self::OBJECT_TYPE, ColdFileProblem::OFFLINE);
		$this->notifications->markProcessed($notification);
	}
}
