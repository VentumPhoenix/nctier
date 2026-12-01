<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Tests\Integration;

/**
 * Requests to the web server inside the development container, as browsers,
 * sync clients and the Files app send them.
 */
trait HttpClient {
	private static string $base = 'http://localhost';

	/**
	 * @param array<string, string> $headers
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private function dav(string $method, string $uid, string $path, ?string $body = null, array $headers = []): array {
		return $this->request($method, $this->davUrl($uid, $path), $uid, $body, $headers);
	}

	private function davUrl(string $uid, string $path): string {
		$encoded = implode('/', array_map('rawurlencode', explode('/', $path)));
		return self::$base . '/remote.php/dav/files/' . rawurlencode($uid) . '/' . $encoded;
	}

	/**
	 * What the Files app shows for the entries of a folder (the folder itself
	 * under its own name): nctier-state and nctier-pinned, from one PROPFIND.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private function listedStates(string $uid, string $folder): array {
		$body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns"><d:prop><nc:nctier-state/><nc:nctier-pinned/></d:prop></d:propfind>';
		$response = $this->dav('PROPFIND', $uid, $folder, $body, ['Depth' => '1', 'Content-Type' => 'application/xml']);
		self::assertSame(207, $response['status'], $response['body']);

		$document = new \DOMDocument();
		self::assertTrue($document->loadXML($response['body']));
		$xpath = new \DOMXPath($document);
		$xpath->registerNamespace('d', 'DAV:');
		$xpath->registerNamespace('nc', 'http://nextcloud.org/ns');
		$seen = [];
		foreach ($xpath->query('//d:response') as $entry) {
			$name = basename(rawurldecode((string)$xpath->evaluate('string(d:href)', $entry)));
			$seen[$name] = [
				(string)$xpath->evaluate('string(.//nc:nctier-state)', $entry),
				(string)$xpath->evaluate('string(.//nc:nctier-pinned)', $entry),
			];
		}
		return $seen;
	}

	/**
	 * A JSON endpoint of the app, called the way its own pages call it.
	 *
	 * @param array<string, mixed>|null $body
	 * @return array{status: int, json: array<string, mixed>, body: string}
	 */
	private function appApi(string $method, string $path, ?string $uid, ?array $body = null): array {
		$response = $this->request($method, self::$base . '/index.php/apps/nctier' . $path, $uid, $body === null ? null : (string)json_encode($body),
			['OCS-APIREQUEST' => 'true', 'Accept' => 'application/json', 'Content-Type' => 'application/json']);
		$json = json_decode($response['body'], true);
		return ['status' => $response['status'], 'json' => is_array($json) ? $json : [], 'body' => $response['body']];
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private function request(string $method, string $url, ?string $uid, ?string $body = null, array $headers = []): array {
		$this->webServerSeesTheSettings();
		$curl = curl_init($url);
		$received = [];
		$lines = ['Expect:'];
		if ($body !== null && !isset($headers['Content-Type'])) {
			$headers['Content-Type'] = 'application/octet-stream';
		}
		foreach ($headers as $name => $value) {
			$lines[] = $name . ': ' . $value;
		}
		curl_setopt_array($curl, [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_TIMEOUT => 120,
			CURLOPT_HTTPHEADER => $lines,
			CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
				$parts = explode(':', $line, 2);
				if (count($parts) === 2) {
					$received[strtolower(trim($parts[0]))] = trim($parts[1]);
				}
				return strlen($line);
			},
		]);
		if ($uid !== null) {
			curl_setopt($curl, CURLOPT_USERPWD, $uid . ':' . $this->password($uid));
		}
		if ($body !== null) {
			curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
		}
		if ($method === 'HEAD') {
			// Otherwise curl waits for the body that Content-Length announces.
			curl_setopt($curl, CURLOPT_NOBODY, true);
		}
		$response = curl_exec($curl);
		if (!is_string($response)) {
			self::fail($method . ' ' . $url . ' failed: ' . curl_error($curl));
		}
		// The handle is freed with $curl; curl_close() has no effect since PHP 8.0.
		$status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		return ['status' => $status, 'headers' => $received, 'body' => $response];
	}
}
