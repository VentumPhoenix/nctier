<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * A TCP proxy for tests that cuts the connection in the middle of a
 * transfer, like a network that drops.
 *
 * Usage: php drop-proxy.php <listen port> <target host> <target port> <up|down> <bytes>
 *
 * Accepts one connection, forwards it to the target and closes both sides
 * once more than <bytes> went in the given direction (up: client to server,
 * down: server to client). Prints "ready" when it listens.
 */

[, $listenPort, $targetHost, $targetPort, $direction, $limit] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:' . $listenPort, $errno, $error);
if ($server === false) {
	fwrite(STDERR, "cannot listen: $error\n");
	exit(1);
}
echo "ready\n";
flush();

$client = @stream_socket_accept($server, 30);
if ($client === false) {
	exit(1);
}
$target = stream_socket_client('tcp://' . $targetHost . ':' . $targetPort, $errno, $error, 10);
if ($target === false) {
	fclose($client);
	exit(1);
}

$counted = 0;
$deadline = time() + 120;
while (time() < $deadline) {
	$read = [$client, $target];
	$write = null;
	$except = null;
	if (stream_select($read, $write, $except, 1) === false) {
		break;
	}
	foreach ($read as $from) {
		$data = fread($from, 65536);
		if ($data === false || ($data === '' && feof($from))) {
			break 2;
		}
		if ($data === '') {
			// Readable, but nothing there yet: not the end of the connection.
			continue;
		}
		$upwards = $from === $client;
		if (($direction === 'up') === $upwards) {
			$counted += strlen($data);
			if ($counted > (int)$limit) {
				break 2;
			}
		}
		fwrite($upwards ? $target : $client, $data);
	}
}
fclose($client);
fclose($target);
