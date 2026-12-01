<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store\Sftp;

/**
 * Sequential read stream over one remote file (registered as nctiersftp://).
 *
 * Unlike phpseclib's get(), it does not load the file into memory. Like it,
 * and like OpenSSH's sftp, it sends many read requests at once: a round trip
 * to a NAS behind a VPN takes tens of milliseconds, and one request at a time
 * would cap the throughput at a few MiB/s. It starts with a few, so the first
 * bytes after opening (a video player that jumps) come quickly, and doubles
 * them while the reading goes on. Every answer is read before a call returns,
 * so no request is left outstanding between calls, and the SFTP connection
 * can be used for other operations in between. A failure that leaves answers
 * unread closes the connection (abandon()).
 *
 * Sends the SSH_FXP packets itself (SftpSession), the same way Nextcloud's
 * own OCA\Files_External\Lib\Storage\SFTPReadStream does.
 *
 * @psalm-suppress PropertyNotSetInConstructor stream wrapper instances are created by PHP
 */
final class SftpObjectStream {
	public const PROTOCOL = 'nctiersftp';
	/** Bytes per request: what every server answers in full (phpseclib and OpenSSH ask for as much) */
	private const CHUNK = 32768;
	/** Requests in flight at first: 256 KiB */
	private const FIRST_WINDOW = 8;
	/** Requests in flight at most: 2 MiB per round trip */
	private const WINDOW = 64;

	/** @var resource|null set by PHP */
	public $context;

	private SftpSession $sftp;
	private string $handle = '';
	private int $position = 0;
	private string $buffer = '';
	/** How much of the buffer was read: cutting it would copy it on every read */
	private int $bufferOffset = 0;
	private bool $eof = false;
	private int $window = self::FIRST_WINDOW;

	/**
	 * @return resource
	 */
	public static function open(SftpSession $sftp, string $remotePath, int $offset) {
		if (!in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
			stream_wrapper_register(self::PROTOCOL, self::class);
		}
		$context = stream_context_create([self::PROTOCOL => ['sftp' => $sftp, 'path' => $remotePath, 'offset' => $offset]]);
		$stream = @fopen(self::PROTOCOL . '://object', 'rb', false, $context);
		if ($stream === false) {
			throw new \RuntimeException('Cannot open ' . $remotePath . ' on the SFTP server');
		}
		return $stream;
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
		$contextOptions = stream_context_get_options($this->context)[self::PROTOCOL] ?? null;
		if (!is_array($contextOptions) || !($contextOptions['sftp'] ?? null) instanceof SftpSession) {
			return false;
		}
		$this->sftp = $contextOptions['sftp'];
		$this->position = (int)$contextOptions['offset'];
		$remote = (string)$contextOptions['path'];

		$packet = pack('Na*N2', strlen($remote), $remote, NET_SFTP_OPEN_READ, 0);
		if (!$this->sftp->sendPacket(NET_SFTP_OPEN, $packet)) {
			$this->abandon();
			return false;
		}
		$response = $this->sftp->receivePacket();
		if ($response === false) {
			$this->abandon();
			return false;
		}
		if ($this->sftp->packetType() !== NET_SFTP_HANDLE) {
			return false;
		}
		$this->handle = substr($response, 4);
		return true;
	}

	public function stream_read(int $count): string|false {
		if ($this->bufferOffset >= strlen($this->buffer) && !$this->eof) {
			$chunk = $this->fetch();
			if ($chunk === null) {
				return false;
			}
			$this->buffer = $chunk;
			$this->bufferOffset = 0;
		}
		$data = substr($this->buffer, $this->bufferOffset, $count);
		$this->bufferOffset += strlen($data);
		return $data;
	}

	public function stream_eof(): bool {
		return $this->eof && $this->bufferOffset >= strlen($this->buffer);
	}

	public function stream_close(): void {
		if ($this->handle !== '') {
			$this->sftp->closeHandle($this->handle);
			$this->handle = '';
		}
	}

	public function stream_set_option(int $option, int $arg1, ?int $arg2): bool {
		return false;
	}

	/**
	 * @return array<string, int>|false
	 */
	public function stream_stat(): array|false {
		return false;
	}

	/**
	 * SSH_FXP_READ requests for the next chunks, all sent before the first
	 * answer is read. Returns what follows the current position without a
	 * gap, '' at the end of the file, null on protocol errors. A short answer
	 * (some servers send less than asked) ends what can be used: the answers
	 * after it are read and dropped, and the next call asks again from where
	 * the data ends.
	 */
	private function fetch(): ?string {
		$window = $this->window;
		for ($i = 0; $i < $window; $i++) {
			$offset = $this->position + $i * self::CHUNK;
			$packet = pack('Na*N3', strlen($this->handle), $this->handle, intdiv($offset, 4294967296), $offset % 4294967296, self::CHUNK);
			if (!$this->sftp->sendPacket(NET_SFTP_READ, $packet, $i + 1)) {
				$this->abandon();
				return null;
			}
		}
		$data = '';
		$usable = true;
		$end = false;
		for ($i = 0; $i < $window; $i++) {
			$response = $this->sftp->receivePacket($i + 1);
			if ($response === false) {
				$this->abandon();
				return null;
			}
			if (!$usable) {
				continue;
			}
			if ($this->sftp->packetType() === NET_SFTP_DATA) {
				$part = substr($response, 4);
				$data .= $part;
				$usable = strlen($part) === self::CHUNK;
				continue;
			}
			$usable = false;
			$status = $this->sftp->packetType() === NET_SFTP_STATUS ? unpack('N', substr($response, 0, 4)) : false;
			$end = is_array($status) && $status[1] === NET_SFTP_STATUS_EOF;
		}
		$this->position += strlen($data);
		$this->window = min(self::WINDOW, $this->window * 2);
		if ($data !== '') {
			// The end, or an error, after it shows on the next call.
			return $data;
		}
		if ($end) {
			$this->eof = true;
			return '';
		}
		return null;
	}

	/**
	 * After a timeout or a failure with requests outstanding, the session no
	 * longer knows which answers are still on their way: one could be taken
	 * for the answer to a later request with the same number, and its bytes
	 * for those of another file. So the connection is closed, and the store
	 * opens a new one for whatever comes next.
	 */
	private function abandon(): void {
		$this->handle = '';
		$this->sftp->disconnect();
	}
}
