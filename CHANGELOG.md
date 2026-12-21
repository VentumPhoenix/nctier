<!--
  SPDX-FileCopyrightText: 2026 VentumPhoenix
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Changelog

All notable changes to nctier. Versions follow [Semantic Versioning](https://semver.org/);
versions with a suffix such as `-beta.1` are pre-releases.

## 0.1.0-beta.8 — 2026-12-21

Eighth beta: the administrator guide explains how to use a NAS mounted on
the server (NFS, iSCSI, SMB/CIFS) as cold storage. The app itself is
unchanged from 0.1.0-beta.7. **Use it only with data that has an independent
backup**, and keep snapshots of the NAS dataset.

**Updating from an earlier beta:** replace the `nctier` folder with the new
one and run `occ upgrade`, or, if nctier came from the App Store, run
`occ app:update nctier --allow-unstable`. Settings, cold files and the
store on the NAS are kept; the update from 0.1.0-beta.7 is tested.

### Changed

- The administrator guide documents the mounted-directory store in detail:
  NFS with `soft` mount options so a hanging NAS does not block PHP, iSCSI
  with a file system of its own and its single-initiator rule, and why an
  SMB/CIFS mount is the weakest of the three. It also says what a mount
  cannot do for nctier: hash objects on the NAS, so verification reads
  every object back.

### Testing

- Every scenario the design promises has a test: 269 of 269 (see
  `docs/test-coverage.md`).
- A new test checks that the admin page does not switch to *Active* while
  the environment check reports an error, and does once the error is gone.
- A test of the local directory store that failed in 1 of 256 runs, when
  the byte it overwrote already held the value it wrote, now damages the
  object for certain.

## 0.1.0-beta.7 — 2026-12-02

Seventh beta: the admin page shows where the data is, how the files in
the user folders are spread over this server and the NAS, how full the
server's disk is, and what nctier keeps on the NAS. **Use it only with
data that has an independent backup**, and keep snapshots of the NAS
dataset.

**Updating from an earlier beta:** replace the `nctier` folder with the new
one and run `occ upgrade`, or, if nctier came from the App Store, run
`occ app:update nctier --allow-unstable`. Settings, cold files and the
store on the NAS are kept; the update from 0.1.0-beta.6 is tested.

### Added

- *Where the data is* at the top of the admin page: how the files in the
  user folders are spread over this server and the NAS (only here, on both,
  only on the NAS) as a bar with a legend and a table, how much of them lies
  on this server, how much nctier keeps on the NAS, and how full the disk of
  the data directory is.

### Changed

- The objects on the NAS that the admin page and `occ nctier:status` count
  are those of the store in use, no longer also those of a store used
  before.

### Testing

- Every scenario the design promises has a test: 268 of 268 (see
  `docs/test-coverage.md`).
- A new test checks *Where the data is* to the byte: the user folders
  only on this server, on both and only on the NAS, what nctier keeps on
  the NAS of the store in use, and the disk; in the browser the bar, its
  legend, the disk and the table.

## 0.1.0-beta.6 — 2026-12-02

Sixth beta: a user who cannot open a cold file learns why and what to
do, in their language, and administrators get one log line when the NAS
goes away and one when it is back, instead of a critical error for every
download. The app's description and its admin page warn before the app is
removed, and the release is ready for the Nextcloud App Store. **Use it
only with data that has an independent backup**, and keep snapshots of the
NAS dataset.

**Updating from an earlier beta:** replace the `nctier` folder with the new
one and run `occ upgrade`. Settings, cold files and the store on the NAS are
kept; the update from 0.1.0-beta.5 is tested.

### Added

- A user who cannot open a cold file is told why and what to do, in their
  language: that the NAS cannot be reached at the moment, to try again later
  and, if it lasts, to contact the administrator; or that the file's copy on
  the NAS is missing or damaged. Sync clients show the message next to the
  file. As browsers often show only a failed download, the user also gets
  one Nextcloud notification, however many files fail, which is withdrawn
  once the NAS is back. While the NAS is known to be offline, the Files app
  marks cold files as *Not available*, and the Cold storage tab says why.
- The Cold storage tab says in the user's language why something did not
  work, and what to do, instead of an English error of the server.
- The log says once when the NAS stops answering and once when it is back.
- The app's description and its admin page say to run
  `occ nctier:recall --all` before the app is disabled or removed: removing
  it does not bring cold files back.
- `dev/appstore.sh` and `docs/releasing.md`: what it takes to publish nctier
  in the Nextcloud App Store, from the certificate to each upload.

### Changed

- Opening a cold file whose object the NAS does not have, or not in full,
  marks the object missing and notifies the administrators, as reading
  wrong content already did.
- The licence in `appinfo/info.xml` is the SPDX identifier
  `AGPL-3.0-or-later`, which the App Store asks of apps for Nextcloud 31 and
  later.
- The release archive carries the notes of a pre-release where the App
  Store reads them: under `## [Unreleased]` in its `CHANGELOG.md`.

### Fixed

- Every download of a cold file while the NAS was offline was logged by
  Nextcloud as a critical error with a stack trace, "Could not open file …
  file does seem to exist". Such a file is now logged at the level info.

### Testing

- Every scenario the design promises has a test: 267 of 267 (see
  `docs/test-coverage.md`).
- New tests for a public link to a cold file while the NAS is offline (the
  attempt uses up none of the link's downloads), listings of more objects
  than fit on one page (S3, SFTP), a NAS clock that is off by hours, memory
  while a large file moves, links that lead nowhere, a recall with no quota
  left, the app disabled with shares and tags, and unusual names through a
  restore.

## 0.1.0-beta.5 — 2026-12-01

Fifth beta: cold files on an SFTP NAS are read about six times as fast,
the weekly audit checks the content of objects too, and a review of
security: what nctier writes to an SFTP NAS is for the NAS user only,
credentials can be given to occ as files, and changes on the admin page go
to Nextcloud's audit log. Several fixes keep a slow NAS, a file it cannot
read just now or a connection that times out from being taken for lost
data. **Use it only with data that has an independent backup**, and keep
snapshots of the NAS dataset.

**Updating from an earlier beta:** replace the `nctier` folder with the new
one and run `occ upgrade`. Settings, cold files and the store on the NAS are
kept; the update from 0.1.0-beta.4 is tested. Directories on an SFTP NAS that
were created before keep their mode: `chmod -R go= <dataset>` makes them the
NAS user's only (see the admin guide).

### Added

- The weekly audit checks the content of objects too, not only their size,
  where that downloads nothing: on S3 by the MD5 that the listing shows for
  every object uploaded in one part, and where the NAS hashes files itself
  (SFTP with a shell, a mounted directory) by hashing up to 20 GiB per
  audit, those checked longest ago first. An object with other content
  counts as missing, as one that is gone.

### Changed

- Cold files on an SFTP NAS are read about six times as fast: the read
  stream sends many requests at once, as OpenSSH's `sftp` does, instead of
  one per round trip. Measured on the test setup: 3.2 → 19.5 MiB/s with a
  round trip of 40 ms, as behind a VPN, and 6.7 → 44 MiB/s without delay.
  The first bytes after opening or a jump come as quickly as before.

### Fixed

- An SFTP NAS had the connection timeout, 30 seconds by default, to hash a
  file after its upload and again before its local copy was replaced. A
  large file on hard disks takes longer: its upload failed in every run, or
  its object was taken for damaged, which paused tiering and garbage
  collection and told administrators that data was missing on the NAS. The
  time allowed now grows with the size, and a hash that does not come back
  is no longer taken for damage: the file stays local and is tried again
  later.
- An object uploaded while the audit listed the store counted as missing:
  tiering and garbage collection paused until the next audit, a week later,
  and administrators were told that data was missing on the NAS. The audit
  now asks for such an object directly before it counts as missing.
- Where the NAS cannot hash an object (SFTP without a shell) and S3 lists
  no MD5 for it (objects uploaded in parts), an object marked missing
  because its content was wrong counted as found again by the next audit if
  its size was right: tiering and garbage collection resumed, and the next
  read found the damage again. The audit now reads such an object back
  before it counts as found.
- An object in a mounted directory that could not be read just now (no
  read permission, an I/O error) was taken for damaged before an eviction,
  which paused tiering and garbage collection and told administrators that
  data was missing on the NAS. The file now stays local and is tried again
  later.
- After the connection to an SFTP NAS was set up anew, for example after
  it had dropped, a read that came first was never answered and failed
  after the timeout: phpseclib starts its SFTP subsystem only with its own
  first call, and the read stream sends its own packets. It is now started
  first.
- A read from an SFTP NAS that timed out left the answers to its requests
  on the connection. The next read on it failed, or took them for its own
  and delivered bytes of another file, which the check of the hash then
  took for damage. Such a connection is now closed, and the next read
  opens a new one.
- A recall that failed because the NAS did not answer in time or the
  connection dropped was logged as a critical failure to verify the remote
  copy. It is now logged as the failure it is, and tried again later; only
  content that differs counts as damage.

### Security

- Directories nctier creates on an SFTP NAS are now for the NAS user only
  (mode 700). Before, every user of the NAS could read the cold files, and
  their names in the manifest and the metadata. Directories that exist keep
  their mode: `chmod -R go= <dataset>` (see the admin guide).
- `occ nctier:store:configure` reads the NAS password and the S3 secret key
  from a file or standard input (`--password-file`, `--secret-key-file`;
  `--private-key-file` takes `-` too). Given as options, they end up in the
  process list, the shell history and Nextcloud's audit log, which the
  command now points out.
- What an administrator changes on the admin page (the connection, the
  settings, a new key pair, the initialisation of a store) goes to
  Nextcloud's audit log (app admin_audit), secrets only by name.
- The restore tool takes only object keys as nctier makes them: with a
  manipulated manifest, it could copy files from outside the store into its
  output.
- The browser tests use Playwright 1.65.1; before 1.55.1, Playwright
  downloaded browsers without checking certificates (the tests use the
  browsers of the Playwright image). The Files app script is built with
  esbuild 0.28; the development server of 0.24 answered any website, though
  nctier only bundles with it.

### Testing

- Every scenario the design promises has a test: 256 of 256 (see
  `docs/test-coverage.md`), each change above among them. Each new test
  was also run against the code without its change, and failed there.
- The test proxy can also hold back the requests of a client for a while,
  as a NAS that hangs does.

## 0.1.0-beta.4 — 2026-11-30

Fourth beta: fixes from a review of the code, most of them for what happens
after a crash or a NAS outage in the middle of a run, and for cold files in
group folders and external storages. **Use it only with data that has an
independent backup**, and keep snapshots of the NAS dataset.

**Updating from an earlier beta:** replace the `nctier` folder with the new
one and run `occ upgrade`. Settings, cold files and the store on the NAS are
kept; the update from 0.1.0-beta.3 is tested.

### Fixed

- A garbage collection that stopped while moving an object to the remote
  trash (a crash, a timeout) left it "being trashed" for good: it was never
  purged, the audit reported it as unknown, and if a placeholder for it
  turned up again, it could not be restored, because the day of its trash
  was recorded only at the end. That day is now recorded first, and the
  next collection finishes or undoes what was left.
- When the NAS went away in the middle of a tiering run, the run went on
  with every remaining file, each waiting for the same timeout, and tried to
  clean up every cut-off upload on the unreachable NAS as well. The run now
  stops at the first file that finds the NAS gone, opens the circuit
  breaker, and leaves the clean-up to the housekeeping once the NAS is back.
- A cold file in a group folder or an external storage did not come back
  when a user kept it local or clicked "Bring it back now": the recall only
  looked in home folders, dropped the request, and the daily housekeeping
  asked again for ever. Such files now come back, and stay local there.
- A cold file in a group folder or an external storage that was overwritten
  outside Nextcloud kept its index row for good, so it was still shown as
  cold and its object was never collected. The sweep now checks these rows
  like those of home folders.
- Copies of cold files were missing from the disaster-recovery manifest:
  their index row recorded the time of the original rather than the time of
  the copy, so they looked changed. The restore tool then brought a copy
  whose original was gone back only under `_unlisted/`, with the original's
  name. Copies are now listed under their own names.
- The root of an external storage was not handled like other folders: a
  ZIP download of all of it was not checked for cold files, so with the NAS
  offline it still started and broke, and keeping it local did not cover
  the files in it. Its path in its storage is empty, which the checks did
  not expect.
- A cold file, or a folder with cold files, moved into an external storage
  that is a mount of its own (another disk, an NFS share) arrived with all
  its zeros written and used its full size there: Nextcloud moves with
  rename(), which copies every byte between mounts. Such moves now copy
  placeholders sparse and keep their times.
- Saving the NAS connection on the admin page dropped a timeout set with
  `occ nctier:store:configure --timeout`, as the page has no field for it.
  Options the page does not show are now kept.
- With symbolic links allowed (`localstorage.allowsymlinks`), cold files
  behind a link were left out by `occ nctier:recall --all`, while its final
  check followed the link, found them and said they were left. It now
  follows links as Nextcloud and the sweep do.
- Content that a program wrote while nctier was replacing the file is
  saved next to it and put back. If putting it back failed, the hidden
  file with the content was kept but reported nowhere. The sweep now
  reports it, and administrators see it on the admin page and are
  notified.

### Testing

- Every scenario the design promises has a test: 243 of 243 (see
  `docs/test-coverage.md`), each fix above among them.
- The randomised model test ends every run with at least one cold file, so
  a run in which the NAS happened to be offline whenever a file was old
  enough no longer fails, and a failed comparison shows what differed.

## 0.1.0-beta.3 — 2026-11-29

Maintenance beta: the app is the same as in 0.1.0-beta.2; its tests now
pass against Nextcloud's development branch too. **Use it only with data
that has an independent backup**, and keep snapshots of the NAS dataset.

**Updating from 0.1.0-beta.2 or 0.1.0-beta.1:** replace the `nctier` folder
with the new one and run `occ upgrade`. Settings, cold files and the store
on the NAS are kept.

### Testing

- The browser tests open the Files app at the address Nextcloud itself
  links to. The Files app of Nextcloud's development branch (36) shows
  nothing at an address with `/index.php/` while pretty URLs work, so the
  tests there failed although nctier works; Nextcloud 31 to 35 accept both.
  All browser tests now pass against the development branch as well.
- Nextcloud's development branch cannot remove trash bin items with old
  versions for good (nextcloud/server#54278). The tests work around exactly
  that error and show it as a warning of the job, so the early warning
  against the development branch passes again and still fails on anything
  else.
- CI uses the current versions of GitHub's actions, which run on Node.js
  24.

## 0.1.0-beta.2 — 2026-11-29

Second beta: Nextcloud 31 to 35, what users see in the Files app, and
German. **Use it only with data that has an independent backup**, and keep
snapshots of the NAS dataset.

**Updating from 0.1.0-beta.1:** replace the `nctier` folder with the new one
and run `occ upgrade`. Settings, cold files and the store on the NAS are
kept; this is tested.

### Added

- The Files app marks cold files with a cloud and files kept local with a
  pin. The tab "Cold storage" in the details of a file or folder shows
  whether it is hot or cold, says why a file is not moved (its type, its
  size), keeps it local and brings a cold file back.
- Users can keep files and folders local: they are never moved to cold
  storage, and keeping a cold file local brings it back. A folder kept local
  covers everything in it, also what is moved, copied or restored into it
  later. Only users who may change a file can do this, and administrators
  can switch it off.
- Support for Nextcloud 32 to 35. The SFTP store works with phpseclib 3,
  which these releases bundle instead of phpseclib 2; the Files app
  integration also registers with version 4 of `@nextcloud/files` (Nextcloud
  33 and later), whose sidebar tabs are web components; the self-test asks
  Nextcloud whether server-side encryption is on, as its setting became a
  typed value. CI runs the whole suite against every release and, as an
  early warning, against Nextcloud's development branch.
- German translation, informal (de) and formal (de_DE).
- The state of every file (hot, cold, or hot with a copy on the NAS) is
  available to the Files app as WebDAV properties, at one database query
  per folder listing. It is right at once after a copy, an overwrite or a
  restored version, not only after the next sweep.
- When an SFTP server closes connections right away, the error now
  mentions OpenSSH's PerSourcePenalties (on by default since OpenSSH 9.8),
  which refuses connections for a while after failed logins.
- An administrator guide (installing, setting up a TrueNAS step by step,
  running nctier, getting out of trouble), a user guide and a security
  policy.

### Changed

- By default archives (zip, 7z, rar, tar, gz, bz2, xz, zst) and disk images
  (iso, img, dmg, vmdk, vdi, qcow2, vhd, vhdx) move to cold storage too, not
  only pictures and videos. File types can also be given as file name
  endings (`*.iso`), for formats Nextcloud knows no MIME type for. A file
  type list set before is kept.
- The admin page has a **Simple** view with what most installations need
  (the NAS connection, the mode, which file types move and after how many
  days) and an **Advanced** view with every setting. File types are chosen
  by category: pictures, videos, archives, disk images, audio, documents,
  software.
- Tiering moves the largest files first, which frees the most space within
  the bytes a run may upload. The search follows the order of an index of
  Nextcloud's file cache, so it reads one page at a time, however many
  files the server holds.

### Fixed

- Testing the connection to a new, empty location on the admin page created
  nctier's directories there, so initialising the store afterwards was
  refused: the location was no longer empty. The test now leaves no layout
  behind, and a location that holds only nctier's own empty directories
  counts as empty. One with nctier objects but no store marker is still
  refused.
- After a key pair was generated on the admin page, a password typed in
  later was not used: the generated key stayed and was tried first, so the
  NAS refused the login until the key was installed there. A password typed
  in now means logging in with it, just as generating a key pair drops the
  password.
- Downloading a folder that holds cold files as a ZIP file while the NAS
  was offline gave a broken ZIP file. Such a download is now refused before
  it starts (HTTP 503), like the download of a single cold file; folders
  without cold files download as always.
- A thumbnail of a cold picture, or the picture in the viewer, brought the
  whole file back from the NAS when its preview had not been made before it
  went cold, and counted as use of the file. Such previews are now made
  from a temporary copy, and the picture stays cold.
- An object that failed verification before an eviction (right size, wrong
  content) was counted as found again by the next audit, which lifted the
  warning and resumed tiering. The audit now verifies a reappearing object
  the same way, including its hash where the store can compute it.
- An object that returned wrong bytes when a cold file was read or brought
  back was only logged. It is now marked missing like an audit finding:
  tiering and garbage collection pause, administrators see the problem and
  `occ nctier:audit` names the affected files.
- `occ nctier:recall --all` brought back only the files the index knew.
  Copies, trash bin items and versions stayed cold, and so did files moved
  into group folders or copied to external storages, so after disabling the
  app they could not be opened. It now looks wherever the sweep looks (home
  folders, group folders, external storages of type Local), keeps the
  minimum free space on every disk it writes to, switches tiering off, and
  confirms with a sweep that no cold file is left before saying the app can
  be disabled.
- With "never delete" switched on, an object in the remote trash was no
  longer brought back when a placeholder for it reappeared, so that file
  stayed unreadable. Restoring now happens whatever stops deletions.
- A read-only store, meant for a deliberate clone, still received the daily
  manifest, which replaced the manifest of the instance that owns the
  store, and the test object of the connection test. Nothing is written to
  a read-only store any more, and `--confirm-instance` refuses on one.
- **Database corruption with SQLite:** the sweep read every large file in
  the data directory, the SQLite database `nextcloud.db` included. Closing
  that file again released the locks the sweeping process held on the
  database, and web requests writing at the same time could corrupt it.
  The sweep no longer opens the files at the top level of the data
  directory, where only Nextcloud's own files are.
- **Data loss:** the sweep skipped every directory in the data directory
  whose name starts with `appdata_`, meant for Nextcloud's own app data. A
  user called `appdata_something` is valid, though, and placeholders in
  their home without an index row, such as copies, were missed: garbage
  collection could delete objects they still needed. Only Nextcloud's own
  `appdata_<instanceid>` is skipped now.
- A wrong SFTP password or key, or an S3 secret the server refuses, was
  reported as an offline NAS and tripped the offline circuit breaker. It is
  now reported as a configuration problem that names what to check.
- The disaster-recovery manifest could list a cold file that was
  overwritten since, and the restore tool then put the old content under
  the file's current name. Such entries are left out now.
- The restore tool only restored files named in the manifest, which has no
  entries for copies, old versions and trash bin items of cold files. It now
  also restores every other object on the store, under `_unlisted/`, at the
  path it had when it was uploaded.
- Administrators were notified about an offline NAS at the first failed
  check, also when it only rebooted. They are now notified once it has been
  offline for 30 minutes. The notification about damaged placeholders now
  names one of them, so that it can be found.
- Over the cache budget, files were evicted in the order of their file
  ids, so a file just opened could go before one unused for weeks. The
  least recently used go first now, as the design says. Files deleted
  since the last sweep no longer count towards the budget, which made it
  evict more than needed.
- After a database restore, cold files were never indexed again: the
  tiering run skipped their placeholders, so status counts and the
  disaster-recovery manifest missed them. The run now indexes them again,
  without uploading anything.
- An S3 server whose TLS certificate Nextcloud does not trust was reported
  as offline. The error now says so and how to import the certificate.
- Asking an unreachable SFTP server for its host key left a PHP notice in
  the log next to the error shown on the admin page.
- A tiering run failed with an exception when the store marker did not
  match or the store was read-only. It now reports why it did not run.
- A file larger than the most a run may upload (50 GiB by default), such as
  a disk image, ended every tiering run when it came up, so the files after
  it were never moved. Such a file now goes on its own, at the start of a
  run.
- A user's files after 200 files in an excluded folder or a folder kept
  local were never moved: a page of files that were all left out ended the
  search for that user.
- Two processes that indexed the same new file at once could fail on the
  database's primary key. The index is now written without a transaction
  and without that race.
- The time of the last read stayed in the database for every file ever
  read, also after the file was deleted. The daily housekeeping now removes
  these rows.

### Testing

- Every scenario the design promises has a test: 233 of 233 (see
  `docs/test-coverage.md`), from the placeholder format to crashes at every
  step, a full NAS outage and a randomised model of users and failures.
- CI runs the whole suite against Nextcloud 31 (MariaDB, PostgreSQL,
  SQLite, without Redis) and 32 to 35, the browser tests (Files app, admin
  page) against 31 and 35, server-side encryption switched on, and the
  upgrade from the previous release. Nextcloud's development branch runs
  as an early warning.

### Known limitations

- Nextcloud 31 to 35, with a local data directory. No server-side
  encryption (tiering refuses; switching it on later loses nothing), no
  object storage as primary storage, no clustered setups.
- Group folders are served correctly but are not a tiering source yet.
- S3 buckets that encrypt with SSE-KMS or SSE-C are refused, as their ETag
  is no MD5 to check uploads by; SSE-S3 is fine. The connection test says
  so instead of reporting an unexpected ETag.
- English and German.

## 0.1.0-beta.1 — 2026-11-28

First public beta, for Nextcloud 31.

**Use it only with data that has an independent backup**, and keep snapshots
of the NAS dataset.

### Tiering

- Files that have not been opened for a configurable time move to a NAS via
  SFTP (recommended for TrueNAS), any S3-compatible server, or a local
  directory such as an NFS mount.
- A tiered file is replaced by a sparse placeholder with the original size
  and mtime. File ids, ETags, shares, versions and the trash bin keep
  working; sync clients see no change.
- Opening a cold file streams it from the NAS, with range requests, and
  keeps a local copy for a while. Writes and appends bring the content back
  first.
- Uploads, edits, deletes and browsing (with previews created before tiering)
  keep working while the NAS is offline; cold files then fail with HTTP 503,
  never with wrong data.

### Data safety

- Every upload is verified on the NAS (SHA-256 via SSH, or `Content-MD5`
  and ETags for S3) and verified again after a settle period before the local
  copy is replaced.
- Remote objects are written once and never overwritten; every local swap is
  an atomic rename under Nextcloud's file locks.
- Nothing is deleted from the NAS until two complete sweeps, a retention
  period apart, found no reference, followed by a remote trash period.
- An audit compares the NAS with the database. Missing objects suspend
  garbage collection and tiering; `occ nctier:audit --forget-lost` resolves
  data that is lost for good, once nothing refers to it.
- Clone protection keeps a copied instance from deleting production data.
- A daily manifest on the NAS and `tools/nctier-restore.py` rebuild a folder
  tree without Nextcloud if the server is lost.

### Administration

- Admin page under Administration settings → Cold storage (Beta): NAS
  connection with host-key confirmation and key generation, connection test,
  policy, dry run, status and environment checks.
- Background jobs for tiering, recall, sweep, garbage collection, audit and
  health checks; administrators are notified about problems.
- `occ` commands: `nctier:status`, `nctier:store:configure`,
  `nctier:store:test`, `nctier:store:init`, `nctier:tier`, `nctier:evict`,
  `nctier:recall`, `nctier:inspect`, `nctier:sweep`, `nctier:audit`.

### Known limitations

- Nextcloud 31 only, with a local data directory; no server-side encryption,
  no object storage as primary storage, no clustered setups.
- Group folders are served correctly but are not a tiering source yet.
- English only.
