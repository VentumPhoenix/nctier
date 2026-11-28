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
	private const SINCE_KEY = 'problems_since';
	/**
	 * Problems that often clear up by themselves are only notified once they
	 * last this long, in seconds: a NAS that reboots is not worth a message.
	 */
	public const DELAYS = ['store-offline' => 1800];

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
		$since = json_decode($this->settings->get(self::SINCE_KEY, '{}'), true);
		$since = is_array($since) ? $since : [];
		$now = $this->time->getTime();

		$present = [];
		$due = [];
		foreach (array_keys($problems) as $key) {
			$present[$key] = (int)($since[$key] ?? $now);
			if ($now - $present[$key] >= (self::DELAYS[$key] ?? 0)) {
				$due[] = (string)$key;
			}
		}

		foreach (array_diff($due, $previous) as $key) {
			$this->notifyAdmins($key, $problems[$key]);
		}
		foreach (array_diff($previous, $due) as $key) {
			$notification = $this->notifications->createNotification();
			$notification->setApp(Application::APP_ID)->setObject('problem', (string)$key);
			$this->notifications->markProcessed($notification);
		}
		$this->settings->set(self::STATE_KEY, json_encode(array_values($due)));
		$this->settings->set(self::SINCE_KEY, json_encode((object)$present));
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
