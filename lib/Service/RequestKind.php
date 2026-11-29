<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NcTier\Service;

use OCP\IRequest;

/**
 * Is the current web request one for a preview (a thumbnail in a folder, the
 * picture in the viewer)? Such a request reads a cold file only to make a
 * preview: the file stays cold, and it does not count as use (design §8.5).
 */
class RequestKind {
	/**
	 * Preview routes of Nextcloud and its apps, by the path after index.php:
	 * core (thumbnails in folders, the viewer), public shares, trash,
	 * versions, Photos and Memories. Anchored at the start, so that a WebDAV
	 * path (/dav/files/…), which is the user's own and may well contain a
	 * folder called "Preview", never matches.
	 */
	private const PREVIEW = '#^/(?:core/preview(?:\.png)?|s/[^/]+/preview|apps/[a-z0-9_]+/(?:[^/]+/)*(?:preview|publicpreview|thumbnail))(?:/|$)#i';

	private ?bool $preview = null;

	public function __construct(
		private readonly IRequest $request,
	) {
	}

	public function isPreview(): bool {
		if ($this->preview === null) {
			$this->preview = false;
			if (!\OC::$CLI) {
				try {
					$this->preview = self::isPreviewPath((string)$this->request->getPathInfo());
				} catch (\Throwable) {
					// A request Nextcloud cannot route is no preview.
				}
			}
		}
		return $this->preview;
	}

	/**
	 * @param string $pathInfo the path after index.php (IRequest::getPathInfo())
	 */
	public static function isPreviewPath(string $pathInfo): bool {
		return preg_match(self::PREVIEW, $pathInfo) === 1;
	}
}
