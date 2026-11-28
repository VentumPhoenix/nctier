<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use OCA\NcTier\Service\RecallService;
use OCA\NcTier\Store\StoreConfig;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Content access to cold files through the storage wrapper (design §6.2).
 */
final class WrapperTest extends IntegrationTestCase {
	/**
	 * Every fopen mode that keeps the existing bytes.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function keepingModes(): array {
		return [
			'r+' => ['r+', 'overwrite'],
			'c' => ['c', 'overwrite'],
			'c+' => ['c+', 'overwrite'],
			'a' => ['a', 'append'],
			'a+' => ['a+', 'append'],
		];
	}

	/**
	 * A partial write must never land in a placeholder: the content comes
	 * back first, then the write goes to the real bytes.
	 */
	#[DataProvider('keepingModes')]
	public function testWritesThatKeepTheExistingBytesBringTheContentBackFirst(string $mode, string $effect): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$this->coldFile($uid, 'a.jpg', $content);
		$file = $this->file($uid, 'a.jpg');

		$handle = $file->getStorage()->fopen($file->getInternalPath(), $mode);
		self::assertIsResource($handle);
		fwrite($handle, 'XYZ');
		fclose($handle);

		$this->assertNotPlaceholder($this->file($uid, 'a.jpg'));
		$expected = $effect === 'append' ? $content . 'XYZ' : 'XYZ' . substr($content, 3);
		self::assertTrue($expected === file_get_contents($this->physicalPath($file)), 'The write must land in the real content');
	}

	#[DataProvider('keepingModes')]
	public function testWritesThatKeepTheExistingBytesFailWhileTheNasIsOffline(string $mode, string $effect): void {
		$uid = $this->createUser();
		$content = self::randomContent(300_000);
		$this->coldFile($uid, 'a.jpg', $content);
		$file = $this->file($uid, 'a.jpg');
		$physical = $this->physicalPath($file);
		$before = hash_file('sha256', $physical);
		$online = $this->stores->config();

		$this->stores->saveConfig(new StoreConfig('local', ['path' => '/srv/nas/not-mounted-' . bin2hex(random_bytes(3))]));
		$this->stores->markUp();
		try {
			self::assertFalse($file->getStorage()->fopen($file->getInternalPath(), $mode), 'Without the content, a ' . $effect . ' must be refused');
		} finally {
			$this->stores->saveConfig($online);
			$this->stores->markUp();
		}

		self::assertSame($before, hash_file('sha256', $physical), 'The placeholder must be untouched');
		self::assertSame($content, $this->file($uid, 'a.jpg')->getContent());
	}

	public function testExclusiveCreateOverAColdFileFailsLikeOverAnyFile(): void {
		$uid = $this->createUser();
		$this->coldFile($uid, 'a.jpg');
		$file = $this->file($uid, 'a.jpg');
		$before = hash_file('sha256', $this->physicalPath($file));

		foreach (['x', 'x+'] as $mode) {
			self::assertFalse(@$file->getStorage()->fopen($file->getInternalPath(), $mode), $mode);
		}
		self::assertSame($before, hash_file('sha256', $this->physicalPath($file)));
	}

	/**
	 * A user uploads a file built like a placeholder that points at another
	 * user's object. Without Nextcloud's secret its signature cannot be
	 * right, so it is a damaged placeholder: never served, neither as the
	 * other user's content nor as raw bytes (design §4.2, §4.3).
	 */
	public function testForgedPlaceholderPointingAtAnotherUsersObjectIsNeverServed(): void {
		$victim = $this->createUser();
		$secret = self::randomContent(300_000);
		$target = $this->coldFile($victim, 'secret.jpg', $secret);

		$attacker = $this->createUser();
		$forged = new Placeholder($target->storeId, $target->objectKey, $target->size, $target->sha256, $target->md5, time(), time());
		$header = (new PlaceholderFormat(random_bytes(32)))->encode($forged);
		$file = $this->writeFile($attacker, 'stolen.jpg', $header . str_repeat("\0", $target->size - strlen($header)));

		try {
			$read = $this->file($attacker, 'stolen.jpg')->getContent();
		} catch (\Throwable) {
			$read = null;
		}
		self::assertFalse($read === $secret, 'Another user\'s content must never be served');
		self::assertTrue($read === null || $read === false || !PlaceholderFormat::hasMagic($read), 'Placeholder bytes must never be served');
		self::assertFalse($file->getStorage()->fopen($file->getInternalPath(), 'r'));
		self::assertFalse(Server::get(RecallService::class)->recallFile($file->getId(), false)->isDone());
		self::assertSame($secret, $this->file($victim, 'secret.jpg')->getContent());
	}
}
