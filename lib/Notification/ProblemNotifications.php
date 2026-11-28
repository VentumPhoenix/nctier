<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Notification;

use OCA\NcTier\AppInfo\Application;
use OCA\NcTier\Service\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\Notification\IManager;

/**
 * Notifies administrators when a problem appears and withdraws the
 * notification when it is resolved. Each problem is notified once.
 */
class ProblemNotifications {
	private const STATE_KEY = 'notified_problems';

	public function __construct(
		private readonly IManager $notifications,
		private readonly IGroupManager $groupManager,
		private readonly Settings $settings,
		private readonly ITimeFactory $time,
	) {
	}

	/**
	 * @param array<string, string> $problems current problems, key => message
	 */
	public function sync(array $problems): void {
		$previous = json_decode($this->settings->get(self::STATE_KEY, '[]'), true);
		$previous = is_array($previous) ? $previous : [];

		foreach (array_diff(array_keys($problems), $previous) as $key) {
			$this->notifyAdmins($key, $problems[$key]);
		}
		foreach (array_diff($previous, array_keys($problems)) as $key) {
			$notification = $this->notifications->createNotification();
			$notification->setApp(Application::APP_ID)->setObject('problem', (string)$key);
			$this->notifications->markProcessed($notification);
		}
		$this->settings->set(self::STATE_KEY, json_encode(array_values(array_keys($problems))));
	}

	private function notifyAdmins(string $key, string $message): void {
		$admins = $this->groupManager->get('admin');
		if ($admins === null) {
			return;
		}
		foreach ($admins->getUsers() as $admin) {
			$notification = $this->notifications->createNotification();
			$notification->setApp(Application::APP_ID)
				->setUser($admin->getUID())
				->setDateTime(new \DateTime('@' . $this->time->getTime()))
				->setObject('problem', $key)
				->setSubject('problem', ['message' => $message]);
			$this->notifications->notify($notification);
		}
	}
}
