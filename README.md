# nctier — hot/cold storage tiering for Nextcloud

nctier keeps the files your users work with on the Nextcloud server's fast
local disk and moves files nobody has opened for a long time to cheaper
storage, typically a NAS at home reachable via **SFTP** or **S3**.

Nextcloud, its apps and every sync client keep seeing each file exactly where
it was: same name, size, modification time, file id, ETag and shares. Opening
a cold file streams it from the NAS and keeps a local copy for a while.

> **⚠️ Beta (0.1.0-beta.6).** nctier is tested extensively against real
> Nextcloud 31 to 35 instances (WebDAV, shares, versions, trash bin, crashes,
> NAS outages and a randomised model test), but it is new. Use it only with
> data that has an independent backup, and keep snapshots of the NAS dataset.

![A cold file in the Files app, and its Cold storage tab](docs/screenshots/files.png)

**Documentation:** [administrator guide](docs/admin-guide.md) (installing,
setting up a NAS, running it) · [user guide](docs/user-guide.md) (what users
see) · [design](docs/design.md) (how it works and why) ·
[test coverage](docs/test-coverage.md) · [changelog](CHANGELOG.md) ·
[security](SECURITY.md)

## Why

A small VPS has fast but expensive storage, while a NAS at home has cheap
terabytes behind a slow uplink. Most of a photo library is rarely opened. nctier
lets the VPS hold what is used and the NAS hold the rest, without changing how
anybody uses Nextcloud.

## How it works

A tiered file is replaced by a **placeholder**: a sparse file with the
original size and mtime and a signed 4 KiB header naming the remote object.
A storage wrapper recognises placeholders when content is read and serves them
from the NAS. Everything that only looks at metadata, including
`occ files:scan`, sees an unchanged file.

| | |
|---|---|
| Uploads | always go to local disk, also while the NAS is offline |
| Previews | generated before a file is tiered and kept locally, so photo libraries stay browsable while the NAS is offline; looking at a picture does not bring it back, downloading it does |
| Folders | always stay local, so browsing never waits for the NAS |
| Files app | cold files carry a cloud; the *Cold storage* tab in a file's details shows its state and has *Never move this file to cold storage* |
| Opening a cold file | streamed from the NAS (range requests work), then kept locally for a while |
| Admin page | shows where the data is: only on this server, on this server and on the NAS, only on the NAS; how full the server's disk is, and what nctier keeps on the NAS |
| NAS offline | cold files fail with a retryable error (HTTP 503), never with wrong data; users are told why and what to do, and the Files app marks cold files as not available |

The full design, including every safety argument, is in
[docs/design.md](docs/design.md).

## Data safety

Losing or corrupting data is the one thing nctier must never do:

- A local file is replaced only after its remote copy has been verified on the
  NAS (SHA-256 computed on the server, or `Content-MD5` and ETag for S3) and
  verified *again* after a settle period, in case the NAS lost recent writes.
- Remote objects are written once under a random key and never overwritten.
- Every replacement is a single atomic `rename()` under Nextcloud's file
  locks, followed by a check that no writer slipped in.
- Placeholders identify their object themselves, so a lost or restored
  database is recoverable.
- Nothing is deleted from the NAS until two complete scans, separated by a
  retention period, found no reference to it. Even then it goes to a remote
  trash first.

## Requirements

- Nextcloud 31 to 35 with a local data directory (not object storage as
  primary storage), on Linux with a file system that supports sparse files
  (ext4, XFS, Btrfs, ZFS)
- server-side encryption disabled
- background jobs via system cron
- a NAS reachable from the server (for example through WireGuard, Tailscale or
  Netbird) with one of:
  - **SFTP** — recommended for TrueNAS. A user with shell access lets nctier
    verify uploads with `sha256sum` on the NAS instead of reading them back.
  - **S3** — any S3-compatible server (Garage, RustFS, SeaweedFS, Ceph, AWS),
    without SSE-KMS or SSE-C encryption (SSE-S3 is fine).
  - a **local directory**, for example an NFS mount of the NAS.

Protect the NAS dataset with snapshots (ZFS on TrueNAS). They are an
independent safety net, and the cold files live only there.

## Installing the beta

Beta versions carry a version like `0.1.0-beta.6`. Nextcloud offers them only
to administrators who ask for pre-releases, never as a regular update.

**From a release archive** (works today):

```bash
cd /var/www/nextcloud/custom_apps     # or apps/, wherever your apps live
curl -L https://github.com/VentumPhoenix/nctier/releases/download/v0.1.0-beta.6/nctier-0.1.0-beta.6.tar.gz | tar xz
chown -R www-data:www-data nctier
sudo -u www-data php ../occ app:enable nctier
```

Each release lists the SHA-256 of its archive.

**Updating** from an earlier release: replace the `nctier` folder with the new
one and run `occ upgrade`. Settings, cold files and the store on the NAS are
kept. Update nctier before Nextcloud.

**From the App Store** (once nctier is listed there):
`occ app:install nctier --allow-unstable`, later
`occ app:update nctier --allow-unstable`. Do not switch the server's update
channel to *beta* for this; that would offer beta versions of Nextcloud
itself.

Then open **Administration settings → Cold storage (Beta)**. The
[administrator guide](docs/admin-guide.md) walks through setting up a TrueNAS
for it, step by step.

## Trying it

To try it from source in the development environment (Docker), run
`dev/setup.sh` and open http://localhost:8080 (admin / admin). Everything is
set up under **Administration settings → Cold storage (Beta)**:

1. Enter the NAS connection (SFTP, S3 or a local directory), detect and
   confirm the SFTP host key, then *Test connection* and *Initialize store*.
2. Choose which file types move (by default pictures, videos, archives and
   disk images) and after how many days, and start with the mode **Dry run**.
   *Show what would be moved* lists the candidates without changing
   anything. **Advanced** has every other setting: minimum size, exclusions,
   time window, bandwidth, cache.
3. Switch to **Active**. Background jobs (system cron) do the rest.

The same is available on the command line:

```bash
dev/occ nctier:store:configure --type=sftp --host=… --user=… --password-file=- --root=nctier  # reads the password from standard input
dev/occ nctier:store:test          # shows the host key fingerprint to confirm
dev/occ nctier:store:configure --keep --host-key='SHA256:…'
dev/occ nctier:store:init
dev/occ config:app:set nctier mode --value=dry-run
dev/occ nctier:tier --dry-run      # what would be tiered
dev/occ nctier:status
```

## When something goes wrong

Administrators get a Nextcloud notification for every problem nctier detects,
and the admin page lists them.

- **NAS offline**: cold files fail with HTTP 503 until it is back; nothing
  else is affected. Users are told why, in a notification and by sync
  clients next to the file, and to contact you if it lasts. Tiering, recalls
  and cleanup pause.
- **Data missing on the NAS**: `occ nctier:audit` lists the affected files.
  Tiering and cleanup pause until the data is restored (for example from a
  ZFS snapshot) or the loss is accepted: delete the affected files in
  Nextcloud (also from the trash bin), run `occ nctier:sweep`, then
  `occ nctier:audit --forget-lost`.
- **Database lost or restored from an old backup**: `occ nctier:sweep`
  rebuilds nctier's tables from the placeholders.
- **Server lost**: the NAS keeps a daily manifest of all cold files.
  [`tools/nctier-restore.py`](tools/nctier-restore.py) rebuilds a folder
  tree from it, directly on the NAS, without Nextcloud (SFTP and local
  stores; Python 3 standard library only). Data the manifest does not name,
  such as copies and old versions, is restored too, under `_unlisted/`.
- **Removing nctier**: `occ nctier:recall --all` first. It switches tiering
  off, brings back every cold file (also in the trash bin, in versions, in
  group folders and in external storages) and tells you when nothing is
  left. Update nctier before updating
  Nextcloud: while the app is disabled, cold files cannot be opened.

## Development

```bash
dev/setup.sh                 # start Nextcloud 31, database, Redis and test NAS servers
dev/test-unit.sh             # unit tests (no Nextcloud needed)
dev/test-integration.sh      # integration, WebDAV and model-based tests inside Nextcloud
dev/test-e2e.sh              # the Files app and the admin page in a browser (Playwright)
dev/test-upgrade.sh          # upgrade from the latest release: nothing lost (needs gh)
python3 tools/test_nctier_restore.py   # disaster-recovery tool
dev/build-js.sh              # rebuild js/nctier-files.js from src/ after changing it
dev/screenshots.sh           # retake the screenshots of the documentation
dev/build-release.sh         # the release archive, as the release workflow builds it
dev/appstore.sh              # certificate, registration and uploads for the App Store
```

How releases are made, and how they get into the Nextcloud App Store:
[docs/releasing.md](docs/releasing.md).

The Files app integration (`src/files.js`) is bundled with esbuild into
`js/nctier-files.js`, which is committed, so that installing the app needs
no build. CI rebuilds it and fails if it differs from the source.

The model-based test runs a random sequence of user actions, tiering steps,
crashes and NAS outages and checks the data-safety invariants after every
step. A failure prints its seed; replay it with
`NCTIER_MODEL_SEED=<seed> dev/test-integration.sh --filter ModelBasedTest`.

The environment runs MariaDB and Redis. CI also runs the integration tests
with PostgreSQL, with SQLite and without Redis; locally, start from scratch
with one of the variants:

```bash
docker compose -f dev/docker-compose.yml down -v
export COMPOSE_PATH_SEPARATOR=: COMPOSE_FILE=docker-compose.yml:docker-compose.postgres.yml
dev/setup.sh && dev/test-integration.sh    # or .sqlite.yml, .no-redis.yml
```

Another Nextcloud release runs next to the default one, with its own
volumes and port; `docker-compose.master.yml` builds Nextcloud's
development branch from the daily build:

```bash
export NEXTCLOUD_IMAGE=nextcloud:35-apache COMPOSE_PROJECT_NAME=nctier-nc35 NEXTCLOUD_PORT=8081
dev/setup.sh && dev/test-integration.sh && dev/test-e2e.sh
```

[docs/test-coverage.md](docs/test-coverage.md) lists every behaviour of the
design with the test that covers it.

## License

AGPL-3.0-or-later. See [LICENSE](LICENSE).
