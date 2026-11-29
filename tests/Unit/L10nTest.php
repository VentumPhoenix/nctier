<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every text of the user interface is translated, and the translations
 * keep the placeholders ({folder}, {error}) of the original.
 */
final class L10nTest extends TestCase {
	private const ROOT = __DIR__ . '/../..';

	/** @return array<string, array{string}> */
	public static function languages(): array {
		return ['German' => ['de'], 'German (formal)' => ['de_DE']];
	}

	#[DataProvider('languages')]
	public function testEveryTextIsTranslated(string $language): void {
		$translations = $this->translations($language);
		$texts = self::texts();
		self::assertNotEmpty($texts);

		foreach ($texts as $text) {
			self::assertArrayHasKey($text, $translations, 'Not translated: ' . $text);
			self::assertNotSame('', trim($translations[$text]), 'Empty translation: ' . $text);
			self::assertSame(self::placeholders($text), self::placeholders($translations[$text]), 'Placeholders of: ' . $text);
		}
		self::assertSame([], array_values(array_diff(array_keys($translations), $texts)), 'Translations of texts that no longer exist');
	}

	#[DataProvider('languages')]
	public function testTheBrowserGetsTheSameTranslations(string $language): void {
		$script = (string)file_get_contents(self::ROOT . '/l10n/' . $language . '.js');
		self::assertMatchesRegularExpression('/^OC\.L10N\.register\(\s*"nctier",/', $script);
		self::assertSame(1, preg_match('/^OC\.L10N\.register\(\s*"nctier",\s*(\{.*\}),\s*"nplurals=[^"]*"\);\s*$/s', $script, $match));
		self::assertSame($this->translations($language), json_decode($match[1], true, 512, JSON_THROW_ON_ERROR));
	}

	/**
	 * @return array<string, string>
	 */
	private function translations(string $language): array {
		$data = json_decode((string)file_get_contents(self::ROOT . '/l10n/' . $language . '.json'), true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($data['translations'] ?? null);
		return $data['translations'];
	}

	/**
	 * The texts passed to $l->t() in PHP and to t('nctier', …) or translate()
	 * in the scripts.
	 *
	 * @return list<string>
	 */
	private static function texts(): array {
		$texts = [];
		$php = array_merge(
			self::files(self::ROOT . '/lib', 'php'),
			glob(self::ROOT . '/templates/*.php') ?: [],
		);
		foreach ($php as $file) {
			preg_match_all("/->t\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", (string)file_get_contents($file), $matches);
			foreach ($matches[1] as $text) {
				$texts[] = strtr($text, ["\\'" => "'", '\\\\' => '\\']);
			}
		}
		foreach ([self::ROOT . '/src/files.js', self::ROOT . '/js/admin.js'] as $file) {
			preg_match_all("/\\b(?:t|translate)\\(\\s*(?:'nctier'\\s*,\\s*)?'((?:[^'\\\\]|\\\\.)*)'/", (string)file_get_contents($file), $matches);
			foreach ($matches[1] as $text) {
				$texts[] = strtr($text, ["\\'" => "'", '\\n' => "\n", '\\\\' => '\\']);
			}
		}
		return array_values(array_unique($texts));
	}

	/**
	 * @return list<string>
	 */
	private static function files(string $directory, string $extension): array {
		$files = [];
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if ($file->isFile() && $file->getExtension() === $extension) {
				$files[] = $file->getPathname();
			}
		}
		sort($files);
		return $files;
	}

	/**
	 * @return list<string>
	 */
	private static function placeholders(string $text): array {
		preg_match_all('/\{[a-z]+\}/', $text, $matches);
		$found = $matches[0];
		sort($found);
		return $found;
	}
}
