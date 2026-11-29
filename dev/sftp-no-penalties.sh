#!/bin/sh
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Runs inside a test SFTP server: sshd_config [reload command]
#
# The tests connect without logging in (host key detection) and fail logins
# on purpose. OpenSSH 9.8 and later then refuse connections from the
# Nextcloud container for a while (PerSourcePenalties), and later tests would
# fail at random. Older releases do not know the option and would not start
# with it.
set -eu
config="$1"
reload="$2"
if grep -q '^PerSourcePenalties' "$config"; then
	exit 0
fi
for binary in /usr/sbin/sshd /usr/sbin/sshd.pam; do
	if [ -f "$binary" ] && grep -qai 'persourcepenalties' "$binary"; then
		echo 'PerSourcePenalties no' >> "$config"
		sh -c "$reload"
		exit 0
	fi
done
