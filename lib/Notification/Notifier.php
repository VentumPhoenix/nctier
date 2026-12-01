<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Notification;

use OCA\NcTier\AppInfo\Application;
use OCA\NcTier\Service\ColdFileProblem;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Two kinds of notifications: problems for administrators
 * (ProblemNotifications), and for users, why a cold file did not open
 * (UserNotices).
 */
class Notifier implements INotifier {
	public function __construct(
		private readonly IFactory $l10nFactory,
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Cold storage tiering');
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$parameters = $notification->getSubjectParameters();
		$icon = $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath('core', 'actions/error.svg'));
		switch ($notification->getSubject()) {
			case 'problem':
				return $notification->setParsedSubject($l->t('Cold storage needs attention'))
					->setParsedMessage((string)($parameters['message'] ?? ''))
					->setLink($this->urlGenerator->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Application::APP_ID]))
					->setIcon($icon);
			case UserNotices::SUBJECT:
				$folder = (bool)($parameters['folder'] ?? false);
				$subject = $folder ? $l->t('“{name}” could not be downloaded') : $l->t('“{name}” could not be opened');
				$notification->setParsedSubject(str_replace('{name}', (string)($parameters['name'] ?? ''), $subject))
					->setParsedMessage(ColdFileProblem::message($l, (string)($parameters['problem'] ?? ''), true, $folder))
					->setIcon($icon);
				$fileId = (int)($parameters['fileId'] ?? 0);
				if ($fileId > 0) {
					$notification->setLink($this->urlGenerator->linkToRouteAbsolute('files.viewcontroller.showFile', ['fileid' => $fileId]));
				}
				return $notification;
			default:
				throw new UnknownNotificationException();
		}
	}
}
