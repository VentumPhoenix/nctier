<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCP\IL10N;

/**
 * Why a cold file cannot be opened, and what its user is told (design
 * §10.1). Users learn what happened and what they can do: wait for the NAS,
 * or ask their administrator. The technical details go to the log.
 */
final class ColdFileProblem {
	/** The NAS cannot be reached. It passes; try again later. */
	public const OFFLINE = 'offline';
	/** The NAS answers, but the file's object is missing or damaged there. */
	public const DAMAGED = 'damaged';
	/** Anything else: a store that cannot be used, a damaged placeholder. */
	public const FAILED = 'failed';

	/**
	 * The message for the user, in the language of $l.
	 *
	 * @param bool $loggedIn whether the user has an account here: only then
	 *        is there an administrator to ask (not for public links)
	 * @param bool $folder for a folder downloaded as a ZIP file
	 */
	public static function message(IL10N $l, string $problem, bool $loggedIn, bool $folder = false): string {
		$sentences = match ($problem) {
			self::OFFLINE => [
				$folder
					? $l->t('Some of the files are stored on the NAS, which cannot be reached at the moment.')
					: $l->t('This file is stored on the NAS, which cannot be reached at the moment.'),
				$l->t('Try again later.'),
				$loggedIn ? $l->t('If this lasts, contact your administrator.') : '',
			],
			self::DAMAGED => [
				$l->t('This file cannot be opened because its copy on the NAS is missing or damaged.'),
				$loggedIn ? $l->t('Contact your administrator.') : '',
			],
			default => [
				$l->t('This file cannot be opened at the moment because of a problem with the storage.'),
				$loggedIn ? $l->t('Contact your administrator.') : '',
			],
		};
		return implode(' ', array_filter($sentences, static fn (string $sentence): bool => $sentence !== ''));
	}
}
