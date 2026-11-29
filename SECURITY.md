<!--
  SPDX-FileCopyrightText: 2026 VentumPhoenix
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Security policy

nctier moves user data between a Nextcloud server and a NAS, so a security
problem in it can expose or destroy data. Please report it privately first.

## Reporting a problem

- Use **Report a vulnerability** in the repository's *Security* tab
  (GitHub's private vulnerability reporting).
- If that button is not there, open an issue that only asks for a private
  way to report, **without any details** of the problem.

Please include what is affected, how to reproduce it, and what an attacker
could do with it. A fix comes in a new release, with credit to you unless
you prefer otherwise.

## Supported versions

nctier is in beta: only the latest release gets fixes. Update to it before
you report, if you can.

## What counts

For example: reading another user's files or cold objects, writing to the
NAS outside nctier's directory, bypassing the SFTP host key check,
credentials of the NAS leaving the server, or any way to make nctier delete
data that is still in use. Problems of Nextcloud itself or of the NAS go to
their projects.
