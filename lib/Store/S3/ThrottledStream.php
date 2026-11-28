<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store\S3;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use OCA\NcTier\Stream\Throttle;
use Psr\Http\Message\StreamInterface;

/**
 * PSR-7 stream that limits the read rate (upload bandwidth limit).
 */
final class ThrottledStream implements StreamInterface {
	use StreamDecoratorTrait;

	public function __construct(
		private StreamInterface $stream,
		private readonly Throttle $throttle,
	) {
	}

	public function read($length): string {
		$data = $this->stream->read($length);
		$this->throttle->consume(strlen($data));
		return $data;
	}
}
