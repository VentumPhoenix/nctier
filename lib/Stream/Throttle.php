<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Stream;

/**
 * Token bucket limiting a transfer to a number of bytes per second.
 * A limit of 0 means unlimited.
 */
final class Throttle {
	/** @var \Closure(): float */
	private \Closure $now;
	/** @var \Closure(int): void */
	private \Closure $sleep;
	private float $tokens;
	private float $last;

	/**
	 * @param null|callable(): float $now seconds, for tests
	 * @param null|callable(int): void $sleep microseconds, for tests
	 */
	public function __construct(
		private readonly int $bytesPerSecond,
		?callable $now = null,
		?callable $sleep = null,
	) {
		if ($bytesPerSecond < 0) {
			throw new \InvalidArgumentException('Negative bandwidth limit');
		}
		$this->now = $now === null ? static fn (): float => microtime(true) : \Closure::fromCallable($now);
		$this->sleep = $sleep === null ? static function (int $us): void {
			usleep($us);
		} : \Closure::fromCallable($sleep);
		$this->last = ($this->now)();
		$this->tokens = (float)$bytesPerSecond;
	}

	public static function unlimited(): self {
		return new self(0);
	}

	public function isUnlimited(): bool {
		return $this->bytesPerSecond === 0;
	}

	/**
	 * Account for $bytes just transferred; sleeps if the budget is exhausted.
	 */
	public function consume(int $bytes): void {
		if ($this->bytesPerSecond === 0 || $bytes <= 0) {
			return;
		}
		$this->refill();
		$this->tokens -= $bytes;
		if ($this->tokens < 0) {
			$wait = -$this->tokens / $this->bytesPerSecond;
			($this->sleep)((int)ceil($wait * 1_000_000));
			$this->refill();
		}
	}

	private function refill(): void {
		$now = ($this->now)();
		$elapsed = max(0.0, $now - $this->last);
		$this->last = $now;
		// Allow a burst of at most one second worth of data.
		$this->tokens = min((float)$this->bytesPerSecond, $this->tokens + $elapsed * $this->bytesPerSecond);
	}
}
