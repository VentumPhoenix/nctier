<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\Placeholder\Placeholder;
use OCA\NcTier\Store\RemoteStore;
use OCA\NcTier\Store\StoreConfig;
use OCA\NcTier\Store\StoreException;
use OCA\NcTier\Store\StoreFactory;
use OCP\ICache;
use OCP\ICacheFactory;

/**
 * The configured store, plus a circuit breaker shared by all processes so that
 * an offline NAS makes requests fail fast instead of each waiting for a
 * network timeout (design §10.1).
 */
class StoreProvider {
	private const BREAKER_KEY = 'store-down';
	private const BREAKER_TTL = 60;

	private ?RemoteStore $store = null;
	private ?string $storeConfigJson = null;
	private ICache $cache;

	public function __construct(
		private readonly Settings $settings,
		private readonly StoreFactory $factory,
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

	public function markDown(string $reason): void {
		$this->cache->set(self::BREAKER_KEY, $reason, self::BREAKER_TTL);
	}

	public function markUp(): void {
		$this->cache->remove(self::BREAKER_KEY);
	}

	public function downReason(): ?string {
		$reason = $this->cache->get(self::BREAKER_KEY);
		return is_string($reason) ? $reason : null;
	}
}
