<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Store\S3;

use Aws\Exception\AwsException;
use Aws\ResultInterface;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\StreamWrapper;
use GuzzleHttp\Psr7\Utils;
use OCA\NcTier\Store\ObjectPaths;
use OCA\NcTier\Store\ObjectStat;
use OCA\NcTier\Store\RemoteStore;
use OCA\NcTier\Store\StoreCapabilities;
use OCA\NcTier\Store\StoreException;
use OCA\NcTier\Store\StoreUnavailableException;
use OCA\NcTier\Store\UploadResult;
use OCA\NcTier\Store\UploadSource;
use OCA\NcTier\Store\VerificationFailedException;
use OCA\NcTier\Stream\SourceChangedException;
use OCA\NcTier\Stream\RangeReader;

/**
 * Store in an S3-compatible bucket.
 *
 * Every upload request carries Content-MD5, so the server rejects bodies that
 * were corrupted in transit or changed while being read. Afterwards the ETag
 * is compared with the expected (multipart) MD5 (design §5.3). Buckets that
 * encrypt with SSE-KMS or SSE-C return no MD5 as ETag, so they are refused
 * with a message that says why.
 */
final class S3Store implements RemoteStore {
	private const SINGLE_PUT_LIMIT = 64 * 1024 * 1024;
	private const MIN_PART_SIZE = 16 * 1024 * 1024;
	private const MAX_PARTS = 9000;

	private ?S3Client $client = null;

	public function __construct(
		private readonly string $endpoint,
		private readonly string $region,
		private readonly string $bucket,
		private readonly string $prefix,
		private readonly string $accessKey,
		private readonly string $secretKey,
		private readonly bool $pathStyle,
		private readonly bool $verifyTls,
		private readonly ?string $caBundle,
		private readonly int $timeout,
	) {
		if ($bucket === '') {
			throw new \InvalidArgumentException('An S3 bucket is required');
		}
	}

	public function type(): string {
		return 's3';
	}

	public function describe(): string {
		return sprintf('s3:%s/%s%s', rtrim($this->endpoint, '/'), $this->bucket, $this->prefix === '' ? '' : '/' . trim($this->prefix, '/'));
	}

	public function ping(): void {
		$this->call(fn () => $this->client()->headBucket(['Bucket' => $this->bucket]));
	}

	public function capabilities(): StoreCapabilities {
		return new StoreCapabilities(false, 'Content-MD5 checked by the server on every request, ETag compared afterwards');
	}

	public function readFile(string $relativePath): ?string {
		ObjectPaths::assertRelative($relativePath);
		try {
			$result = $this->client()->getObject(['Bucket' => $this->bucket, 'Key' => $this->key($relativePath)]);
		} catch (AwsException $e) {
			if ($this->isNotFound($e)) {
				return null;
			}
			throw $this->translate($e);
		}
		return (string)$result['Body'];
	}

	public function writeFile(string $relativePath, string $data): void {
		ObjectPaths::assertRelative($relativePath);
		$this->call(fn () => $this->client()->putObject([
			'Bucket' => $this->bucket,
			'Key' => $this->key($relativePath),
			'Body' => $data,
			'ContentMD5' => base64_encode(md5($data, true)),
		]));
	}

	public function listRoot(): array {
		$result = $this->call(fn () => $this->client()->listObjectsV2([
			'Bucket' => $this->bucket,
			'Prefix' => $this->prefix === '' ? '' : trim($this->prefix, '/') . '/',
			'Delimiter' => '/',
			'MaxKeys' => 20,
		]));
		$names = [];
		foreach ($result['CommonPrefixes'] ?? [] as $common) {
			$names[] = basename(rtrim((string)$common['Prefix'], '/'));
		}
		foreach ($result['Contents'] ?? [] as $object) {
			$names[] = basename((string)$object['Key']);
		}
		return $names;
	}

	public function initializeLayout(): void {
		// Keys imply their "directories"; only make sure the bucket is reachable.
		$this->ping();
	}

	public function upload(string $key, UploadSource $source): UploadResult {
		$objectKey = $this->key(ObjectPaths::object($key));
		if ($this->head($objectKey) !== null) {
			throw new StoreException('Object ' . $key . ' already exists');
		}
		// Pass 1: hash the file locally (whole file and every part). Pass 2
		// uploads with Content-MD5, so the server proves it received exactly
		// these bytes; a file that changes in between is rejected (BadDigest).
		$partSize = $source->size <= self::SINGLE_PUT_LIMIT ? $source->size : max(self::MIN_PART_SIZE, (int)ceil($source->size / self::MAX_PARTS / 1048576) * 1048576);
		$hashes = $this->hashParts($source->path, $source->size, $partSize);
		$metadata = $this->metadata($source, $hashes['sha256']);

		try {
			if ($source->size <= self::SINGLE_PUT_LIMIT) {
				$etag = $this->putSingle($objectKey, $source, $hashes['parts'][0], $metadata);
				$expected = $hashes['md5'];
			} else {
				$etag = $this->putMultipart($objectKey, $source, $partSize, $hashes['parts'], $metadata);
				$expected = md5(implode('', array_map('hex2bin', $hashes['parts']))) . '-' . count($hashes['parts']);
			}
			if ($etag !== $expected) {
				throw new VerificationFailedException(sprintf('Unexpected ETag %s (expected %s)', $etag, $expected));
			}
			$head = $this->head($objectKey);
			if ($head === null || $head->size !== $source->size || $head->etag !== $expected) {
				throw new VerificationFailedException('Uploaded object does not match after upload');
			}
		} catch (\Throwable $e) {
			$this->deleteQuietly($objectKey);
			if ($e instanceof S3Exception && in_array($e->getAwsErrorCode(), ['BadDigest', 'InvalidDigest'], true)) {
				throw new SourceChangedException('The file changed during upload (server rejected the checksum)', 0, $e);
			}
			throw $e instanceof AwsException ? $this->translate($e) : $e;
		}
		return new UploadResult($source->size, $hashes['sha256'], $hashes['md5'], 'content-md5+etag');
	}

	public function stat(string $key): ?ObjectStat {
		return $this->head($this->key(ObjectPaths::object($key)), $key);
	}

	public function verify(string $key, int $size, string $sha256, string $md5, bool $deep): void {
		$stat = $this->stat($key);
		if ($stat === null) {
			throw new VerificationFailedException('Object ' . $key . ' is missing');
		}
		if ($stat->size !== $size) {
			throw new VerificationFailedException(sprintf('Object %s has %d bytes, expected %d', $key, $stat->size, $size));
		}
		// A single-part ETag is the server's MD5 of the stored bytes.
		if ($stat->etag !== null && !str_contains($stat->etag, '-') && $stat->etag !== $md5) {
			throw new VerificationFailedException('Object ' . $key . ' has a different MD5 on the server');
		}
	}

	public function rangeReader(string $key): RangeReader {
		$objectKey = $this->key(ObjectPaths::object($key));
		return new class($this, $objectKey) implements RangeReader {
			public function __construct(
				private readonly S3Store $store,
				private readonly string $objectKey,
			) {
			}

			public function openAt(int $offset) {
				return $this->store->openStream($this->objectKey, $offset);
			}
		};
	}

	/**
	 * @internal used by the range reader
	 * @return resource
	 */
	public function openStream(string $objectKey, int $offset) {
		$request = ['Bucket' => $this->bucket, 'Key' => $objectKey, '@http' => ['stream' => true]];
		if ($offset > 0) {
			$request['Range'] = 'bytes=' . $offset . '-';
		}
		$result = $this->call(fn () => $this->client()->getObject($request));
		return StreamWrapper::getResource($result['Body']);
	}

	public function moveToTrash(string $key, string $day): void {
		$this->moveObject($this->key(ObjectPaths::object($key)), $this->key(ObjectPaths::trashed($key, $day)));
	}

	public function restoreFromTrash(string $key, string $day): void {
		$this->moveObject($this->key(ObjectPaths::trashed($key, $day)), $this->key(ObjectPaths::object($key)));
	}

	public function purgeTrashed(string $key, string $day): void {
		$this->call(fn () => $this->client()->deleteObject(['Bucket' => $this->bucket, 'Key' => $this->key(ObjectPaths::trashed($key, $day))]));
	}

	public function deleteUnreferenced(string $key): void {
		$this->call(fn () => $this->client()->deleteObject(['Bucket' => $this->bucket, 'Key' => $this->key(ObjectPaths::object($key))]));
	}

	public function iterateObjects(): \Generator {
		$prefix = $this->key(ObjectPaths::OBJECTS) . '/';
		$token = null;
		do {
			$request = ['Bucket' => $this->bucket, 'Prefix' => $prefix, 'MaxKeys' => 1000];
			if ($token !== null) {
				$request['ContinuationToken'] = $token;
			}
			$result = $this->call(fn () => $this->client()->listObjectsV2($request));
			foreach ($result['Contents'] ?? [] as $object) {
				$name = basename((string)$object['Key']);
				if (preg_match('/^[0-9a-f]{32}$/', $name) === 1) {
					yield new ObjectStat($name, (int)$object['Size'], trim((string)($object['ETag'] ?? ''), '"'));
				}
			}
			$token = ($result['IsTruncated'] ?? false) ? (string)$result['NextContinuationToken'] : null;
		} while ($token !== null);
	}

	public function cleanupTemporary(int $olderThanSeconds): int {
		$result = $this->call(fn () => $this->client()->listMultipartUploads([
			'Bucket' => $this->bucket,
			'Prefix' => $this->key(ObjectPaths::OBJECTS) . '/',
		]));
		$removed = 0;
		$cutoff = time() - $olderThanSeconds;
		foreach ($result['Uploads'] ?? [] as $upload) {
			$initiated = $upload['Initiated'] ?? null;
			$time = $initiated instanceof \DateTimeInterface ? $initiated->getTimestamp() : strtotime((string)$initiated);
			if ($time !== false && $time < $cutoff) {
				$this->call(fn () => $this->client()->abortMultipartUpload([
					'Bucket' => $this->bucket, 'Key' => $upload['Key'], 'UploadId' => $upload['UploadId'],
				]));
				$removed++;
			}
		}
		return $removed;
	}

	/**
	 * @param array<string, string> $metadata
	 */
	private function putSingle(string $objectKey, UploadSource $source, string $md5, array $metadata): string {
		$body = $this->openBody($source);
		$result = $this->call(fn () => $this->client()->putObject([
			'Bucket' => $this->bucket,
			'Key' => $objectKey,
			'Body' => $body,
			'ContentLength' => $source->size,
			'ContentMD5' => base64_encode((string)hex2bin($md5)),
			'Metadata' => $metadata,
		]), false);
		self::assertEtagIsMd5($result);
		return trim((string)$result['ETag'], '"');
	}

	/**
	 * @param list<string> $partMd5s
	 * @param array<string, string> $metadata
	 */
	private function putMultipart(string $objectKey, UploadSource $source, int $partSize, array $partMd5s, array $metadata): string {
		$client = $this->client();
		$create = $this->call(fn () => $client->createMultipartUpload(['Bucket' => $this->bucket, 'Key' => $objectKey, 'Metadata' => $metadata]), false);
		$uploadId = (string)$create['UploadId'];
		try {
			self::assertEtagIsMd5($create);
			$parts = [];
			foreach ($partMd5s as $index => $md5) {
				$offset = $index * $partSize;
				$length = min($partSize, $source->size - $offset);
				$body = new LimitStream($this->openBody($source), $length, $offset);
				$result = $this->call(fn () => $client->uploadPart([
					'Bucket' => $this->bucket,
					'Key' => $objectKey,
					'UploadId' => $uploadId,
					'PartNumber' => $index + 1,
					'Body' => $body,
					'ContentLength' => $length,
					'ContentMD5' => base64_encode((string)hex2bin($md5)),
				]), false);
				self::assertEtagIsMd5($result);
				$etag = trim((string)$result['ETag'], '"');
				if ($etag !== $md5) {
					throw new VerificationFailedException(sprintf('Part %d has ETag %s, expected %s', $index + 1, $etag, $md5));
				}
				$parts[] = ['PartNumber' => $index + 1, 'ETag' => $result['ETag']];
			}
			$complete = $this->call(fn () => $client->completeMultipartUpload([
				'Bucket' => $this->bucket,
				'Key' => $objectKey,
				'UploadId' => $uploadId,
				'MultipartUpload' => ['Parts' => $parts],
			]), false);
			return trim((string)$complete['ETag'], '"');
		} catch (\Throwable $e) {
			try {
				$client->abortMultipartUpload(['Bucket' => $this->bucket, 'Key' => $objectKey, 'UploadId' => $uploadId]);
			} catch (\Throwable) {
				// cleanupTemporary() aborts it later.
			}
			throw $e;
		}
	}

	/**
	 * @return array{sha256: string, md5: string, parts: list<string>}
	 */
	private function hashParts(string $path, int $size, int $partSize): array {
		$handle = @fopen($path, 'rb');
		if ($handle === false) {
			throw new StoreException('Cannot open ' . $path);
		}
		$sha256 = hash_init('sha256');
		$md5 = hash_init('md5');
		$parts = [];
		$read = 0;
		try {
			while ($read < $size) {
				$part = hash_init('md5');
				$partRead = 0;
				$partLength = min($partSize, $size - $read);
				while ($partRead < $partLength) {
					$chunk = fread($handle, min(1048576, $partLength - $partRead));
					if ($chunk === false || $chunk === '') {
						throw new SourceChangedException('File ended early while hashing');
					}
					hash_update($sha256, $chunk);
					hash_update($md5, $chunk);
					hash_update($part, $chunk);
					$partRead += strlen($chunk);
				}
				$parts[] = hash_final($part);
				$read += $partRead;
			}
			if (fread($handle, 1) !== '') {
				throw new SourceChangedException('File is larger than expected');
			}
		} finally {
			fclose($handle);
		}
		return ['sha256' => hash_final($sha256), 'md5' => hash_final($md5), 'parts' => $parts];
	}

	private function openBody(UploadSource $source): \Psr\Http\Message\StreamInterface {
		$handle = @fopen($source->path, 'rb');
		if ($handle === false) {
			throw new StoreException('Cannot open ' . $source->path);
		}
		$stream = Utils::streamFor($handle);
		return $source->throttle === null || $source->throttle->isUnlimited() ? $stream : new ThrottledStream($stream, $source->throttle);
	}

	/**
	 * @return array<string, string>
	 */
	private function metadata(UploadSource $source, string $sha256): array {
		$metadata = ['nctier-sha256' => $sha256];
		foreach ($source->metadata as $name => $value) {
			// S3 metadata is ASCII and limited to 2 KiB in total.
			$metadata['nctier-' . preg_replace('/[^a-z0-9-]/', '', strtolower((string)$name))] = substr(rawurlencode((string)$value), 0, 512);
		}
		return $metadata;
	}

	private function head(string $objectKey, ?string $key = null): ?ObjectStat {
		try {
			$result = $this->client()->headObject(['Bucket' => $this->bucket, 'Key' => $objectKey]);
		} catch (AwsException $e) {
			if ($this->isNotFound($e)) {
				return null;
			}
			throw $this->translate($e);
		}
		return new ObjectStat($key ?? basename($objectKey), (int)$result['ContentLength'], trim((string)$result['ETag'], '"'));
	}

	private function moveObject(string $from, string $to): void {
		$source = $this->head($from);
		if ($source === null) {
			throw new StoreException('Object ' . basename($from) . ' not found');
		}
		$this->call(fn () => (new \Aws\S3\ObjectCopier($this->client(), ['Bucket' => $this->bucket, 'Key' => $from], ['Bucket' => $this->bucket, 'Key' => $to]))->copy());
		$copy = $this->head($to);
		if ($copy === null || $copy->size !== $source->size) {
			throw new StoreException('Copy of ' . basename($from) . ' could not be verified; the original was kept');
		}
		$this->call(fn () => $this->client()->deleteObject(['Bucket' => $this->bucket, 'Key' => $from]));
	}

	/**
	 * S3 returns the MD5 of the stored bytes as ETag, which every upload is
	 * checked against, unless the object is encrypted with a key from KMS or
	 * from the client (SSE-KMS, SSE-C). SSE-S3 keeps the MD5.
	 */
	private static function assertEtagIsMd5(ResultInterface $result): void {
		$encryption = (string)($result['ServerSideEncryption'] ?? '');
		$customerKey = ($result['SSECustomerAlgorithm'] ?? null) !== null;
		if (str_starts_with($encryption, 'aws:kms') || $customerKey) {
			throw new StoreException(sprintf('The bucket encrypts new objects with %s. S3 then returns no MD5 as ETag, '
				. 'and nctier checks every upload by it. Use SSE-S3 (AES256) or no default encryption for this bucket.',
				$customerKey ? 'a key of the client (SSE-C)' : 'SSE-KMS (' . $encryption . ')'));
		}
	}

	private function deleteQuietly(string $objectKey): void {
		try {
			$this->client()->deleteObject(['Bucket' => $this->bucket, 'Key' => $objectKey]);
		} catch (\Throwable) {
			// Never referenced; an audit reports it if it survived.
		}
	}

	private function key(string $relative): string {
		$prefix = trim($this->prefix, '/');
		return $prefix === '' ? $relative : $prefix . '/' . $relative;
	}

	private function client(): S3Client {
		if ($this->client === null) {
			$this->client = new S3Client([
				'version' => '2006-03-01',
				'region' => $this->region === '' ? 'us-east-1' : $this->region,
				'endpoint' => $this->endpoint === '' ? null : $this->endpoint,
				'use_path_style_endpoint' => $this->pathStyle,
				'credentials' => ['key' => $this->accessKey, 'secret' => $this->secretKey],
				// Many S3-compatible servers reject the SDK's automatic CRC checksums.
				'request_checksum_calculation' => 'when_required',
				'response_checksum_validation' => 'when_required',
				'retries' => 2,
				'http' => [
					'connect_timeout' => $this->timeout,
					'read_timeout' => $this->timeout * 4,
					'verify' => $this->verifyTls ? ($this->caBundle ?? true) : false,
				],
			]);
		}
		return $this->client;
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	private function call(callable $operation, bool $translate = true): mixed {
		try {
			return $operation();
		} catch (AwsException $e) {
			throw $translate ? $this->translate($e) : $e;
		}
	}

	private function isNotFound(AwsException $e): bool {
		return $e->getStatusCode() === 404 || in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true);
	}

	/**
	 * No answer, a server error, a timeout or throttling: the store is not
	 * reachable right now. Any other client error (403 for wrong keys, say)
	 * is a configuration problem, which must not look like an offline NAS.
	 * HEAD responses have no body, so the HTTP status decides, not the code.
	 */
	private function translate(AwsException $e): StoreException {
		$status = $e->getStatusCode();
		// cURL 60: the server's certificate is not trusted; 51: it does not
		// match the host name. Neither is an offline NAS.
		if ($status === null && preg_match('/cURL error (60|51)\b/', $e->getMessage()) === 1) {
			return new StoreException('The S3 server\'s TLS certificate is not trusted. Import its CA with occ security:certificates:import, '
				. 'or switch TLS verification off for a trusted network: ' . $e->getMessage(), 0, $e);
		}
		if ($status === null || $status >= 500 || $status === 408 || $status === 429) {
			return new StoreUnavailableException('S3 request failed: ' . $e->getMessage(), 0, $e);
		}
		$code = $e->getAwsErrorCode() ?? 'HTTP ' . $status;
		$message = $e->getAwsErrorMessage() ?? ($status === 403 ? 'access denied: check the access key and secret' : 'request refused');
		return new StoreException('S3 request failed (' . $code . '): ' . $message, 0, $e);
	}
}
