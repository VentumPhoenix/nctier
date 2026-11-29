<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCA\NcTier\AppInfo\Application;
use OCA\NcTier\Db\ObjectRepository;
use OCA\NcTier\Db\ObjectState;
use OCA\NcTier\Store\ObjectPaths;
use OCA\NcTier\Store\RemoteStore;
use OCA\NcTier\Store\StoreException;
use OCP\App\IAppManager;
use OCP\IConfig;

/**
 * The store marker (design §5.2): makes sure nctier only ever writes to the
 * store it initialised, and never adopts somebody else's directory or bucket.
 */
class StoreIdentity {
	/** The directories nctier keeps in a store, next to its marker. */
	private const LAYOUT = [ObjectPaths::OBJECTS, ObjectPaths::TMP, ObjectPaths::TRASH, ObjectPaths::MANIFESTS, ObjectPaths::INSTANCES];

	public function __construct(
		private readonly Settings $settings,
		private readonly IConfig $config,
		private readonly IAppManager $appManager,
		private readonly ObjectRepository $objects,
	) {
	}

	/**
	 * Initialise an empty store, or confirm an already initialised one.
	 *
	 * @return string the store id
	 */
	public function initialize(RemoteStore $store, bool $adopt = false): string {
		$store->ping();
		$marker = $this->readMarker($store);
		$configured = $this->settings->storeId();

		if ($marker !== null) {
			if ($configured !== null && $marker['storeId'] === $configured) {
				$store->initializeLayout();
				return $configured;
			}
			if ($adopt && $marker['instanceId'] === $this->instanceId()) {
				$this->settings->setStoreId($marker['storeId']);
				$store->initializeLayout();
				return $marker['storeId'];
			}
			throw new StoreException(sprintf(
				'The store is already in use by %s (store id %s). Refusing to take it over.',
				$marker['instanceId'] === $this->instanceId() ? 'this Nextcloud instance under a different configuration' : 'another Nextcloud instance',
				$marker['storeId'],
			));
		}

		if ($configured !== null) {
			// Placeholders name their store. A new store id would make every
			// existing cold file unreadable, even though its data still exists.
			$inUse = 0;
			foreach ([ObjectState::PRESENT, ObjectState::MISSING, ObjectState::TRASHING, ObjectState::TRASHED, ObjectState::UPLOADING] as $state) {
				$inUse += $this->objects->countInState($configured, $state);
			}
			if ($inUse > 0) {
				throw new StoreException(sprintf(
					'This location has no nctier marker, but %d objects belong to the configured store %s. '
					. 'If the NAS moved, point the configuration at the existing store location. '
					. 'To switch to a new store, first bring all files back (occ nctier:recall --all).',
					$inUse, $configured,
				));
			}
		}

		// Empty, or only nctier's own directories without an object in them, as
		// a connection test or the SFTP hash probe leaves them.
		$foreign = array_values(array_diff($store->listRoot(), self::LAYOUT));
		if ($foreign !== []) {
			throw new StoreException('The store location is not empty (' . implode(', ', array_slice($foreign, 0, 5))
				. '). Choose an empty directory or bucket prefix for nctier.');
		}
		foreach ($store->iterateObjects() as $_) {
			throw new StoreException('The store location holds nctier objects but no store marker (' . ObjectPaths::MARKER . '). '
				. 'If it is the store of this instance, restore its marker, for example from a snapshot; otherwise choose an empty location.');
		}

		$storeId = $this->newUuid();
		$store->initializeLayout();
		$store->writeFile(ObjectPaths::MARKER, json_encode([
			'format' => 'nctier-store',
			'version' => 1,
			'storeId' => $storeId,
			'instanceId' => $this->instanceId(),
			'createdAt' => gmdate('c'),
			'createdBy' => 'nctier ' . $this->appManager->getAppVersion(Application::APP_ID),
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
		$this->settings->setStoreId($storeId);
		return $storeId;
	}

	/**
	 * @throws StoreException if the store is not the one this instance initialised
	 */
	public function assertMatches(RemoteStore $store): string {
		$configured = $this->settings->storeId();
		if ($configured === null) {
			throw new StoreException('The store has not been initialised yet (occ nctier:store:init)');
		}
		$marker = $this->readMarker($store);
		if ($marker === null) {
			throw new StoreException('The store marker nctier.json is missing: wrong location, or the store was emptied');
		}
		if ($marker['storeId'] !== $configured) {
			throw new StoreException('The store marker belongs to store ' . $marker['storeId'] . ', expected ' . $configured);
		}
		return $configured;
	}

	/**
	 * @return array{storeId: string, instanceId: string}|null
	 */
	public function readMarker(RemoteStore $store): ?array {
		$raw = $store->readFile(ObjectPaths::MARKER);
		if ($raw === null) {
			return null;
		}
		$data = json_decode($raw, true);
		if (!is_array($data) || ($data['format'] ?? null) !== 'nctier-store'
			|| !is_string($data['storeId'] ?? null) || !is_string($data['instanceId'] ?? null)) {
			throw new StoreException('The store marker nctier.json is not valid');
		}
		return ['storeId' => $data['storeId'], 'instanceId' => $data['instanceId']];
	}

	private function instanceId(): string {
		return $this->config->getSystemValueString('instanceid', '');
	}

	private function newUuid(): string {
		$bytes = random_bytes(16);
		$bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
		$bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
		$hex = bin2hex($bytes);
		return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20));
	}
}
