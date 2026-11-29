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
 * Unlike phpseclib's get(), it does not load the file into memory, and unlike
 * a pipelined reader it never leaves a request outstanding between calls, so
 * the SFTP connection can be used for other operations in between.
 *
 * Sends the SSH_FXP packets itself (SftpSession), the same way Nextcloud's
 * own OCA\Files_External\Lib\Storage\SFTPReadStream does.
 *
 * @psalm-suppress PropertyNotSetInConstructor stream wrapper instances are created by PHP
 */
final class SftpObjectStream {
	public const PROTOCOL = 'nctiersftp';
	private const CHUNK = 262144;

	/** @var resource|null set by PHP */
	public $context;

	private SftpSession $sftp;
	private string $handle = '';
	private int $position = 0;
	private string $buffer = '';
	private bool $eof = false;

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
			return false;
		}
		$response = $this->sftp->receivePacket();
		if ($response === false || $this->sftp->packetType() !== NET_SFTP_HANDLE) {
			return false;
		}
		$this->handle = substr($response, 4);
		return true;
	}

	public function stream_read(int $count): string|false {
		if ($this->buffer === '' && !$this->eof) {
			$chunk = $this->fetch();
			if ($chunk === null) {
				return false;
			}
			$this->buffer = $chunk;
		}
		$data = substr($this->buffer, 0, $count);
		$this->buffer = (string)substr($this->buffer, strlen($data));
		return $data;
	}

	public function stream_eof(): bool {
		return $this->eof && $this->buffer === '';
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
	 * One synchronous SSH_FXP_READ. Returns null on protocol errors.
	 */
	private function fetch(): ?string {
		$packet = pack('Na*N3', strlen($this->handle), $this->handle, intdiv($this->position, 4294967296), $this->position % 4294967296, self::CHUNK);
		if (!$this->sftp->sendPacket(NET_SFTP_READ, $packet)) {
			return null;
		}
		$response = $this->sftp->receivePacket();
		if ($response === false) {
			return null;
		}
		if ($this->sftp->packetType() === NET_SFTP_DATA) {
			$data = substr($response, 4);
			$this->position += strlen($data);
			return $data;
		}
		if ($this->sftp->packetType() === NET_SFTP_STATUS) {
			$status = unpack('N', substr($response, 0, 4));
			if (is_array($status) && $status[1] === NET_SFTP_STATUS_EOF) {
				$this->eof = true;
				return '';
			}
		}
		return null;
	}
}
