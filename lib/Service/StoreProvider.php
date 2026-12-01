<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Notification\UserNotices;
use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Store\RemoteStore;
use OCA\NcTier\Store\StoreConfig;
use OCA\NcTier\Store\StoreException;
use OCA\NcTier\Store\StoreFactory;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The configured store, plus a circuit breaker shared by all processes so that
 * an offline NAS makes requests fail fast instead of each waiting for a
 * network timeout (design §10.1).
 *
 * Besides the breaker, which lets a request ask the NAS again after a
 * minute, the database records since when the NAS cannot be reached, for
 * what users see and for the log: the start and the end of an outage are
 * logged once each, by whichever process notices them.
 */
class StoreProvider {
	private const BREAKER_KEY = 'store-down';
	private const BREAKER_TTL = 60;
	private const OFFLINE_SINCE = 'offline_since';

	private ?RemoteStore $store = null;
	private ?string $storeConfigJson = null;
	private ICache $cache;

	public function __construct(
		private readonly Settings $settings,
		private readonly StoreFactory $factory,
		private readonly ITimeFactory $time,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('nctier');
	}

	public function isConfigured(): bool {
		return $this->settings->storeConfigJson() !== '';
	}

	public function config(): StoreConfig {
		$json = $this->settings->storeConfigJson();
		if ($json === '') {
			throw new StoreException('No cold storage is configured');
		}
		return StoreConfig::fromJson($json);
	}

	public function saveConfig(StoreConfig $config): void {
		$this->settings->setStoreConfigJson($config->toJson());
		$this->store = null;
		$this->storeConfigJson = null;
	}

	public function store(): RemoteStore {
		$json = $this->settings->storeConfigJson();
		if ($this->store === null || $this->storeConfigJson !== $json) {
			$this->store = $this->factory->create($this->config());
			$this->storeConfigJson = $json;
		}
		return $this->store;
	}

	public function storeId(): ?string {
		return $this->settings->storeId();
	}

	/**
	 * The store a placeholder belongs to. Refuses placeholders of any other
	 * store, so content can never be served from the wrong place.
	 */
	public function storeFor(Placeholder $placeholder): RemoteStore {
		$storeId = $this->storeId();
		if ($storeId === null || $placeholder->storeId !== $storeId) {
			throw new StoreException('Placeholder belongs to store ' . $placeholder->storeId . ', which is not the configured store');
		}
		return $this->store();
	}

	public function isMarkedDown(): bool {
		return $this->cache->get(self::BREAKER_KEY) !== null;
	}

	/**
	 * The store did not answer. Opens the breaker, and logs the start of an
	 * outage.
	 */
	public function markDown(string $reason): void {
		$this->cache->set(self::BREAKER_KEY, $reason, self::BREAKER_TTL);
		if ($this->offlineSince() !== null) {
			return;
		}
		$this->settings->set(self::OFFLINE_SINCE, (string)$this->time->getTime());
		$this->logger->warning('The cold storage cannot be reached: {reason}. Until it is back, cold files cannot be opened and nothing is moved to it or brought back.', [
			'app' => 'nctier', 'reason' => $reason,
		]);
	}

	/**
	 * The store answered. Closes the breaker; at the end of an outage, logs
	 * it and withdraws what told users that the NAS could not be reached.
	 */
	public function markUp(): void {
		$this->cache->remove(self::BREAKER_KEY);
		$since = $this->offlineSince();
		if ($since === null) {
			return;
		}
		$this->settings->set(self::OFFLINE_SINCE, '');
		$this->logger->warning('The cold storage can be reached again, after {minutes} min.', [
			'app' => 'nctier', 'minutes' => max(1, (int)ceil(($this->time->getTime() - $since) / 60)),
		]);
		try {
			$this->container->get(UserNotices::class)->nasIsBack();
		} catch (\Throwable $e) {
			$this->logger->warning('Could not withdraw the notifications about the offline cold storage', ['app' => 'nctier', 'exception' => $e]);
		}
	}

	public function downReason(): ?string {
		$reason = $this->cache->get(self::BREAKER_KEY);
		return is_string($reason) ? $reason : null;
	}

	/**
	 * Since when the store cannot be reached, as far as known: since its
	 * first failure that no successful contact has followed yet. Null while
	 * it can be reached.
	 */
	public function offlineSince(): ?int {
		$since = $this->settings->get(self::OFFLINE_SINCE, '');
		return ctype_digit($since) ? (int)$since : null;
	}
}
