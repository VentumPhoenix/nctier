# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Nextcloud's development branch (master) from the daily build, on the
# newest official image: CI runs the tests against it to see early what the
# next Nextcloud release breaks. Like the official image, the download is
# checked against Nextcloud's signing key.
ARG BASE=nextcloud:35-apache
FROM ${BASE}

ARG NEXTCLOUD_FINGERPRINT=28806A878AE423A28372792ED75899B9A724937A
RUN set -eux; \
	apt-get update; \
	apt-get install -y --no-install-recommends gnupg; \
	cd /tmp; \
	curl -fsSL -o nextcloud.tar.bz2 https://download.nextcloud.com/server/daily/latest-master.tar.bz2; \
	curl -fsSL -o nextcloud.tar.bz2.asc https://download.nextcloud.com/server/daily/latest-master.tar.bz2.asc; \
	curl -fsSL -o nextcloud.asc https://nextcloud.com/nextcloud.asc; \
	export GNUPGHOME="$(mktemp -d)"; \
	gpg --batch --import nextcloud.asc; \
	gpg --batch --status-fd 1 --verify nextcloud.tar.bz2.asc nextcloud.tar.bz2 | grep -E "VALIDSIG .*${NEXTCLOUD_FINGERPRINT}"; \
	# Keep the image's own configuration snippets (custom_apps, Redis, APCu).
	mkdir /tmp/image-config; \
	cp /usr/src/nextcloud/config/*.config.php /usr/src/nextcloud/config/autoconfig.php /tmp/image-config/; \
	rm -rf /usr/src/nextcloud; \
	tar -xjf nextcloud.tar.bz2 -C /usr/src/; \
	cp /tmp/image-config/* /usr/src/nextcloud/config/; \
	rm -rf "$GNUPGHOME" /tmp/image-config nextcloud.tar.bz2 nextcloud.tar.bz2.asc nextcloud.asc /usr/src/nextcloud/updater; \
	mkdir -p /usr/src/nextcloud/data /usr/src/nextcloud/custom_apps; \
	chmod +x /usr/src/nextcloud/occ; \
	apt-get purge -y --auto-remove gnupg; \
	rm -rf /var/lib/apt/lists/*
