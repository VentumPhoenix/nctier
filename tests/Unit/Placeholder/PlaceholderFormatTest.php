<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Unit\Placeholder;

use OCA\NcTier\Placeholder\InvalidPlaceholderException;
use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Placeholder\PlaceholderFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlaceholderFormatTest extends TestCase {
	private const KEY = '0123456789abcdef0123456789abcdef-test-hmac-key';

	public static function samplePlaceholder(int $size = 5_000_000): Placeholder {
		return new Placeholder(
			'3f2b8c1e-9d4a-4f6b-8a2c-1e5d7f9b0c3a',
			'a1b2c3d4e5f60718293a4b5c6d7e8f90',
			$size,
			hash('sha256', 'content'),
			md5('content'),
			1_700_000_000,
			1_800_000_000,
		);
	}

	public function testRoundTrip(): void {
		$format = new PlaceholderFormat(self::KEY);
		$placeholder = self::samplePlaceholder();
		$block = $format->encode($placeholder);

		self::assertSame(PlaceholderFormat::HEADER_SIZE, strlen($block));
		self::assertTrue(PlaceholderFormat::hasMagic($block));
		self::assertEquals($placeholder, $format->decode($block));
	}

	public function testHeaderIsSelfExplanatory(): void {
		$block = (new PlaceholderFormat(self::KEY))->encode(self::samplePlaceholder());
		self::assertStringContainsString('placeholder created by the Nextcloud app "nctier"', $block);
		self::assertStringContainsString('is safe', $block);
	}

	public function testMagicCannotOccurInText(): void {
		self::assertStringStartsWith("\x00\xff", PlaceholderFormat::MAGIC);
		self::assertFalse(PlaceholderFormat::hasMagic("NCTIER-PLACEHOLDER/1\nsome text"));
		self::assertFalse(PlaceholderFormat::hasMagic(substr(PlaceholderFormat::MAGIC, 0, -1)));
	}

	public function testNonPlaceholderIsRejectedAsArgument(): void {
		$this->expectException(\InvalidArgumentException::class);
		(new PlaceholderFormat(self::KEY))->decode(str_repeat('x', PlaceholderFormat::HEADER_SIZE));
	}

	public function testWrongKeyIsDetected(): void {
		$block = (new PlaceholderFormat(self::KEY))->encode(self::samplePlaceholder());
		$this->expectException(InvalidPlaceholderException::class);
		(new PlaceholderFormat(str_repeat('k', 32)))->decode($block);
	}

	public function testEveryHeaderByteIsProtected(): void {
		$format = new PlaceholderFormat(self::KEY);
		$block = $format->encode(self::samplePlaceholder());
		$failures = [];
		// Flip one bit in every byte after the magic: decoding must fail every time.
		for ($i = strlen(PlaceholderFormat::MAGIC); $i < PlaceholderFormat::HEADER_SIZE; $i++) {
			$tampered = $block;
			$tampered[$i] = chr(ord($tampered[$i]) ^ 0x01);
			try {
				$format->decode($tampered);
				$failures[] = $i;
			} catch (InvalidPlaceholderException) {
				// expected
			}
		}
		self::assertSame([], $failures, 'Tampering at these offsets went unnoticed');
	}

	#[DataProvider('truncatedLengths')]
	public function testTruncatedBlockIsRejected(int $length): void {
		$block = (new PlaceholderFormat(self::KEY))->encode(self::samplePlaceholder());
		$this->expectException(InvalidPlaceholderException::class);
		(new PlaceholderFormat(self::KEY))->decode(substr($block, 0, $length));
	}

	/**
	 * @return array<string, array{int}>
	 */
	public static function truncatedLengths(): array {
		return [
			'magic only' => [strlen(PlaceholderFormat::MAGIC)],
			'half' => [2048],
			'one short' => [PlaceholderFormat::HEADER_SIZE - 1],
		];
	}

	public function testForgedJsonWithValidStructureButNoMacFails(): void {
		$format = new PlaceholderFormat(self::KEY);
		$block = $format->encode(self::samplePlaceholder());
		$forged = str_replace('"size":5000000', '"size":5000001', $block);
		self::assertNotSame($block, $forged);
		$this->expectException(InvalidPlaceholderException::class);
		$format->decode($forged);
	}

	public function testPlaceholderRejectsTinyFiles(): void {
		$this->expectException(\InvalidArgumentException::class);
		self::samplePlaceholder(PlaceholderFormat::MIN_FILE_SIZE - 1);
	}

	public function testPlaceholderRejectsBadKey(): void {
		$this->expectException(\InvalidArgumentException::class);
		new Placeholder('3f2b8c1e-9d4a-4f6b-8a2c-1e5d7f9b0c3a', '../../etc/passwd', 100000, hash('sha256', ''), md5(''), 1, 1);
	}

	public function testShortHmacKeyIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);
		new PlaceholderFormat('short');
	}

	public function testSameObjectComparison(): void {
		$a = self::samplePlaceholder();
		$b = new Placeholder($a->storeId, $a->objectKey, $a->size, $a->sha256, $a->md5, 1, 2);
		$c = new Placeholder($a->storeId, 'ffffffffffffffffffffffffffffffff', $a->size, $a->sha256, $a->md5, 1, 2);
		self::assertTrue($a->sameObjectAs($b));
		self::assertFalse($a->sameObjectAs($c));
	}
}
