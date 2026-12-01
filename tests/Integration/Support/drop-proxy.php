<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * A TCP proxy for tests that cuts the connection in the middle of a
 * transfer, like a network that drops, or holds it up, like a NAS that hangs
 * for a while.
 *
 * Usage: php drop-proxy.php <listen port> <target host> <target port> <up|down|stall> <bytes> [<seconds>]
 *
 * Accepts one connection, forwards it to the target and closes both sides
 * once more than <bytes> went in the given direction (up: client to server,
 * down: server to client). With "stall", once more than <bytes> came down,
 * it holds back what the client sends for <seconds> (default 5), so that
 * the server answers what it was asked and then falls silent, and then goes
 * on; it also forwards the connections that follow, as they are. (Holding
 * back what the server sends would cut an SSH packet in two, and phpseclib
 * waits for the rest of a packet without a timeout.) Prints "ready" when it
 * listens.
 */

[, $listenPort, $targetHost, $targetPort, $direction, $limit] = $argv;
$stallSeconds = (int)($argv[6] ?? 5);
$server = stream_socket_server('tcp://127.0.0.1:' . $listenPort, $errno, $error);
if ($server === false) {
	fwrite(STDERR, "cannot listen: $error\n");
	exit(1);
}
echo "ready\n";
flush();

$deadline = time() + 120;
$first = true;
do {
	$client = @stream_socket_accept($server, max(1, $deadline - time()));
	if ($client === false) {
		exit($first ? 1 : 0);
	}
	$target = stream_socket_client('tcp://' . $targetHost . ':' . $targetPort, $errno, $error, 10);
	if ($target === false) {
		fclose($client);
		exit(1);
	}
	forward($client, $target, $first ? $direction : 'as-is', (int)$limit, $stallSeconds, $deadline);
	fclose($client);
	fclose($target);
	$first = false;
} while ($direction === 'stall' && time() < $deadline);

/**
 * @param resource $client
 * @param resource $target
 */
function forward($client, $target, string $mode, int $limit, int $stallSeconds, int $deadline): void {
	$counted = 0;
	$stalledUntil = null;
	while (time() < $deadline) {
		$read = [$target];
		if ($stalledUntil === null || microtime(true) >= $stalledUntil) {
			$read[] = $client;
		}
		$write = null;
		$except = null;
		if (stream_select($read, $write, $except, 1) === false) {
			return;
		}
		foreach ($read as $from) {
			$data = fread($from, 65536);
			if ($data === false || ($data === '' && feof($from))) {
				return;
			}
			if ($data === '') {
				// Readable, but nothing there yet: not the end of the connection.
				continue;
			}
			$upwards = $from === $client;
			if (($mode === 'up' || $mode === 'down') && ($mode === 'up') === $upwards) {
				$counted += strlen($data);
				if ($counted > $limit) {
					return;
				}
			}
			if ($mode === 'stall' && !$upwards && $stalledUntil === null) {
				$counted += strlen($data);
				if ($counted > $limit) {
					$stalledUntil = microtime(true) + $stallSeconds;
				}
			}
			fwrite($upwards ? $target : $client, $data);
		}
	}
}
