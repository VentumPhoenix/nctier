<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCP\IConfig;

/**
 * Named fault points for crash-safety tests (design §15).
 *
 * Inactive unless config.php contains 'nctier.testing' => true. The app config
 * key `fault_points` lists points as "name" (throw an exception) or
 * "name:exit" (terminate the process at that point, like a crash: no
 * finally blocks, no cleanup).
 */
class FaultInjector {
	public function __construct(
		private readonly IConfig $config,
		private readonly Settings $settings,
	) {
	}

	public function point(string $name): void {
		if (!$this->config->getSystemValueBool('nctier.testing', false)) {
			return;
		}
		foreach (explode(',', $this->settings->faultPoints()) as $entry) {
			$entry = trim($entry);
			if ($entry === $name) {
				throw new InjectedFault('Injected fault at ' . $name);
			}
			if ($entry === $name . ':exit') {
				if (defined('STDERR')) {
					fwrite(STDERR, "nctier: injected crash at $name\n");
				}
				exit(97);
			}
		}
	}
}
