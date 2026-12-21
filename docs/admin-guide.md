<!--
  SPDX-FileCopyrightText: 2026 VentumPhoenix
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
# nctier administrator guide

How to install nctier, set up a NAS for it, run it and get out of trouble.
How it works and why is in [design.md](design.md); what users see is in the
[user guide](user-guide.md).

> **⚠️ Beta.** Use nctier only with data that has an independent backup, and
> keep snapshots of the NAS dataset: the cold files live only there.

## 1. Before you start

nctier needs:

- Nextcloud 31 to 35 with a local data directory (not object storage as
  primary storage), on a file system with sparse files (ext4, XFS, Btrfs,
  ZFS)
- server-side encryption switched off
- background jobs run by system cron (`occ background:cron`)
- a NAS the server reaches over SFTP (recommended for TrueNAS), S3, or as a
  mounted directory

The admin page checks the server for these and lists what is missing under
*Environment*.

## 2. Installing and updating

**Installing** from a release archive:

```bash
cd /var/www/nextcloud/custom_apps     # or apps/, wherever your apps live
curl -L https://github.com/VentumPhoenix/nctier/releases/download/v0.1.0-beta.8/nctier-0.1.0-beta.8.tar.gz | tar xz
chown -R www-data:www-data nctier
sudo -u www-data php ../occ app:enable nctier
```

Each release lists the SHA-256 of its archive; compare it before you
extract.

**Installing** from the [App Store](https://apps.nextcloud.com/apps/nctier),
where nctier is listed as a pre-release:
`sudo -u www-data php occ app:install nctier --allow-unstable`. Do not
switch the server's update channel to *beta* for this; that would offer
beta versions of Nextcloud itself.

**Updating** to a newer release: replace the `nctier` folder with the new
one, then run `sudo -u www-data php occ upgrade`; or, if nctier came from
the App Store, run `sudo -u www-data php occ app:update nctier --allow-unstable`.
Settings, cold files and the store on the NAS are kept; every release is
tested by upgrading from the one before.

**Updating Nextcloud:** update nctier first, to a release that names the new
Nextcloud version in its requirements. While nctier is disabled, which
Nextcloud does with apps that do not support a new version, cold files
cannot be opened. Nothing is lost then, and they open again once nctier is
enabled.

## 3. Preparing the NAS

### TrueNAS over SFTP (recommended)

1. **Dataset.** *Datasets → Add Dataset*, for example `tank/nctier`. Leave
   the defaults.
2. **User.** *Credentials → Users → Add*: a user such as `nctier`, its home
   directory the dataset (`/mnt/tank/nctier`), and the shell `bash`. With a
   shell, nctier checks every upload with `sha256sum` on the NAS; without
   one it reads every upload back, which costs the same traffic again.
   Allow password login for the first setup, or add the public key that
   nctier generates (step 4.2).
3. **SSH.** *System → Services → SSH*: start it, and start it
   automatically.
4. **Snapshots.** *Data Protection → Periodic Snapshot Tasks* on the dataset,
   for example hourly, kept for two weeks. nctier writes every object once
   and never changes it, so snapshots stay small. They are your way back if
   something deletes data on the NAS.
5. **Network.** The Nextcloud server must reach the NAS, typically through a
   VPN such as WireGuard, Tailscale or Netbird. Check it from the server:
   `ssh nctier@<nas address>`.

OpenSSH 9.8 and later, as in recent TrueNAS releases, refuse all
connections from an address for a while after repeated failed logins. While
you try passwords, the NAS can therefore look offline for a few minutes;
nctier's error message then says so.

### An S3-compatible server

Create a bucket and an access key that may read, write, list and delete in
it. Give nctier the endpoint URL; most self-hosted servers (Garage, RustFS,
SeaweedFS) need *path-style addressing*. If the server's TLS certificate is
not signed by a public CA, import it into Nextcloud:
`occ security:certificates:import <file>`.

nctier checks every upload by the MD5 that S3 returns as ETag. Buckets that
encrypt with SSE-KMS or with keys of the client (SSE-C) return something
else, so nctier refuses them and says why. Encryption with keys managed by
S3 (SSE-S3, `AES256`, the AWS default) is fine.

### A mounted directory

A local directory works too: a share of the NAS mounted on the server, for
example over NFS, or an iSCSI LUN with a file system of its own. Set nctier
up as you would for SFTP — *Test connection* and *Initialize store* behave
the same; the mount only replaces the protocol. Keep these things in mind:

- **A hanging mount blocks PHP.** Where SFTP and S3 answer with a timeout
  and nctier opens its circuit breaker, a mount whose NAS stopped answering
  blocks the kernel I/O of every PHP process that touches it: background
  jobs and web requests hang, and nctier's offline detection does not kick
  in. Choose the mount options below with that in mind. SFTP or S3 is the
  better choice for a NAS that may go offline.
- **Verification reads everything back.** The mount cannot hash files on the
  NAS for nctier; it reads every object back over the network to check it.
  A large upload therefore costs its traffic twice, once to write and once
  to verify.
- **Permissions.** The mount must be writable by the web server user
  (`www-data`). Over NFS, check that the UIDs line up (`root_squash` maps
  root to nobody; the export should give the server's `www-data` UID access)
  and keep the dataset for the nctier user only, mode 700 (see below).

#### NFS

Mount the export with options that let I/O fail instead of hanging:

```
nas.example:/mnt/tank/nctier  /mnt/nctier  nfs4  _netdev,soft,timeo=600,retrans=2  0  2
```

- `soft` returns an I/O error when the NAS does not answer within `timeo`
  (600 = 60 seconds) after `retrans` tries. A hard mount waits forever and
  is what hangs PHP. `soft` can report an error on a mount that is merely
  busy; nctier treats that as "the NAS cannot read it just now", keeps the
  file local or tries again later, and does not mark data missing.
- `_netdev` waits for the network before mounting at boot.
- Keep the NAS-side snapshots (step 3): with `soft` mounts, an I/O error
  during a write is the moment a snapshot saves you.

#### iSCSI

iSCSI is a block device, so give it a file system first — one that supports
sparse files, like the server's own data directory: ext4, XFS, Btrfs or ZFS.
Format the LUN, mount it (by UUID, with `_netdev` in `fstab`) and use the
mount point as the store directory.

- One initiator per LUN: this fits nctier, which works with one Nextcloud
  server (clustered setups are a known limitation). Never mount the same
  LUN read-write from two machines.
- If the link to the NAS drops while the file system is mounted, stop the
  background jobs (`systemctl stop cron` or disable the jobs) before you
  remove or repair the device, and check the file system after reconnecting.
  Writes that did not arrive are the moment a ZFS snapshot on the target
  would save you.
- The mount hangs like any other when the target disappears; the caveats
  above apply.

#### SMB/CIFS

A CIFS mount of an SMB share works the same way, but it is the weakest of
the three: caching and locking behave differently from a local file system,
and under load it is less stable than NFS or iSCSI. Prefer NFS or iSCSI for
a NAS you control; use CIFS only when neither is available.

### Keeping the cold files safe

- **Encryption.** nctier stores cold files on the NAS as Nextcloud stores
  hot ones on its own disks: unencrypted, as it needs server-side
  encryption switched off. If the disks of the NAS could fall into other
  hands, encrypt the dataset (TrueNAS: *Encryption* when you add it).
- **Access.** Only the nctier user should read the dataset: besides the
  files, the manifest and the `.meta.json` files name them and their
  owners. Give it mode 700, for example `chmod 700 /mnt/tank/nctier`; nctier
  creates its directories in it that way. For a store set up with a release
  before 0.1.0-beta.5: `chmod -R go= /mnt/tank/nctier`. An S3 bucket must
  not be public; nctier needs only its own access key.
- **The way there.** Reach the NAS through a VPN, not over the internet.
- **Credentials.** The password, key and secret are stored encrypted in
  Nextcloud's database and never shown again. On the command line, give them
  as files (`--password-file`, `--secret-key-file`, `--private-key-file`,
  or `-` for standard input), not as options: those show in the process
  list, the shell history and Nextcloud's audit log.
- **Audit log.** With Nextcloud's app *Auditing / Logging* enabled, every
  `occ` command and every change on nctier's admin page is recorded in its
  audit log.

## 4. Setting up nctier

Everything is under **Administration settings → Cold storage (Beta)**. The
**Simple** view shows what most installations need; **Advanced** shows every
setting.

### 4.1 The connection

1. Choose **SFTP**, enter the NAS address, the user and the directory on
   the NAS (a path relative to the user's home, or absolute), and the
   password.
2. **Detect** the host key and compare the fingerprint with the NAS:
   `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` there. nctier never
   logs in to a server whose key does not match.
3. **Save**, then **Test connection**. It uploads, verifies, reads back and
   deletes a test object.
4. **Initialize store.** This writes nctier's marker to the directory. A
   store belongs to one Nextcloud instance; the marker keeps a copy of the
   instance (a test clone) from deleting its data.

### 4.2 Logging in with a key (optional)

**Generate key pair** and add the public key it shows to the NAS user
(*Credentials → Users → Edit → SSH public key* on TrueNAS). The key then
replaces the password; **Test connection** confirms it. To go back to the
password, type it in and save.

### 4.3 What moves

| Setting | Default | |
|---|---|---|
| Kinds of files | pictures, videos, archives, disk images | audio, documents and software when chosen; *Advanced* takes any MIME type, group (`image/*`) or ending (`*.iso`) |
| Move files not opened for | 60 days | since the last access and the last change |
| Users may keep files local | on | "Never move to cold storage" in the Files app |

*Advanced* has the rest: the minimum size (1 MiB), excluded folders, users
and groups, the time window (01:00–07:00), bandwidth limits, the most per
run (50 GiB), the settle period (15 minutes), local copies of opened files
(20 GiB, kept 30 days), the minimum free space (10 GiB) and how long data
stays on the NAS after it is no longer used (30 days, then 30 days in the
NAS trash). The [configuration reference](design.md#12-configuration-reference)
lists them all.

Excluded folders are relative to each user's files. A folder keeps
everything in it local; `*` and `?` also match across folders, so `*.tmp`
keeps such files local in every folder.

### 4.4 The first run

1. Set the mode to **Dry run** and click **Show what would be moved**: the
   number of files and bytes, largest first. Nothing changes.
2. When the list looks right, set the mode to **Active**. Tiering runs in
   the time window, in the background.

![The settings of the Simple view](screenshots/admin.png)

## 5. What happens then

- **Tiering** (every 15 minutes, in the time window): files that match are
  uploaded and verified on the NAS, the largest first. After the settle period they are
  verified again and replaced by a placeholder: a sparse file with the
  original size and date, which takes almost no space.
- **Opening a cold file** streams it from the NAS. A recall job then brings
  it back and keeps it locally for a while; over the local copy budget, the
  least recently used copies become cold again first.
- **Previews** are made before a file moves, so photo libraries stay
  browsable, also while the NAS is offline.
- **Housekeeping** (daily): a manifest of all cold files on the NAS for
  disaster recovery, and files kept local that are cold all the same come
  back. Weekly, a sweep checks every placeholder and an audit checks every
  object on the NAS: that it is there with the right size, on S3 with the
  right MD5. Where the NAS can hash files itself (SFTP with a shell, a
  mounted directory), the audit also hashes up to 20 GiB of them each week,
  those checked longest ago first. Data nothing refers to any more is
  deleted from the NAS only after two sweeps and the retention period,
  through the NAS trash.

Users see which files are cold and can keep files local; see the
[user guide](user-guide.md).

## 6. Watching it

- At the top of the admin page, *Where the data is* shows how the files in
  the user folders are spread: only on this server, on this server and on
  the NAS (local copies of cold files), and only on the NAS. Below the bar:
  how much of it lies on this server, how much nctier keeps on the NAS (its
  trash there included), and how full the disk of the data directory is.
  Cold files and local copies in group folders and other storages are not
  in the bar; the card names their size. *Show as a table* gives every
  value as text.

  ![Where the data is: the user folders by place, this server, the NAS](screenshots/usage.png)
- The admin page shows the state: cold files, local copies, objects on the
  NAS, the last sweep and health check, and problems.
- Administrators get a Nextcloud notification for every problem, once. An
  offline NAS is reported after 30 minutes, not at every reboot.
- The log (*Administration settings → Logging*, or `data/nextcloud.log`)
  has one warning when the NAS cannot be reached any more, "The cold
  storage cannot be reached: …", and one when it is back. Each file a user
  could not open meanwhile is logged at the level *info*, which Nextcloud
  writes only with `'loglevel' => 1` or lower in `config.php`.
- On the command line: `occ nctier:status`, `occ nctier:tier --dry-run`,
  and `occ nctier:inspect <path>` for what one file is.

## 7. When something goes wrong

**The NAS is offline.** Cold files fail with HTTP 503 ("temporarily
unavailable") until it is back; browsing, previews, uploads and edits keep
working, and so does restoring from the trash bin. Downloading a folder with
cold files as a ZIP file is refused until then. Tiering, recalls and
cleanup pause and resume by themselves.

Users are told what happened, in their language: "This file is stored on
the NAS, which cannot be reached at the moment. Try again later. If this
lasts, contact your administrator." Sync clients show it next to the file.
As browsers often show only a failed download, each user who tried also
gets one Nextcloud notification, which is withdrawn once the NAS is back,
and the Files app marks cold files as *Not available*. Visitors of public
links get the message without the administrator.

**Login refused.** The password or key is wrong; nctier says so and does not
treat it as an offline NAS. Fix it on the admin page. If the NAS then still
seems offline, OpenSSH may be refusing connections for a while after the
failed logins (see 3.).

**Data missing or changed on the NAS.** nctier names the objects on the
NAS by a random key, not by the file name, and never changes one. Do not
rename, edit or delete them there: an object that is gone or has other
content counts as missing. `occ nctier:audit` lists the files affected.
A user who opens one of them is told that its copy on the NAS is missing or
damaged and to contact you; the object counts as missing from then on, and
you get a notification.
Tiering and cleanup pause until the data is back, for example from a ZFS
snapshot, or until you accept the loss: delete the affected files in
Nextcloud (also from the trash bin), run `occ nctier:sweep`, then
`occ nctier:audit --forget-lost`.

**Database restored or lost.** `occ nctier:sweep` rebuilds nctier's tables
from the placeholders.

**Content saved next to a file.** A program that writes to the data
directory directly, past Nextcloud, may write to a file just as nctier
replaces it. nctier keeps what was written and puts it back; if that fails,
the admin page names a hidden file `.<name>.nctier-restore-<code>.part` next
to the file. Compare the two, move the hidden file into place if it holds
the newer content, run `occ files:scan` for the user, and delete what you
no longer need. nctier never removes such a file itself.

**Server lost.** The NAS holds a daily manifest of all cold files.
[`tools/nctier-restore.py`](../tools/nctier-restore.py) rebuilds a folder
tree from it, directly on the NAS, without Nextcloud (Python 3 only).

**Server-side encryption switched on.** nctier stops tiering. Nothing is
lost: cold files stay readable, and `occ nctier:recall --all` brings them
back. Nextcloud itself cannot read old versions of files written before
encryption was switched on, cold or not.

## 8. Removing nctier

Run `occ nctier:recall --all` first. It switches tiering off, brings back
every cold file, also in the trash bin, in versions, in group folders and in
external storages of type Local, keeps the minimum free space, and tells you
when nothing is left. Only then disable the app.

Disabling or removing the app does not bring cold files back: removing it in
the app list deletes only its folder. Without nctier, Nextcloud cannot open
cold files; it would serve their placeholders. If that happened, install
nctier again, the same version or a newer one: its settings, its tables and
the store are kept, and the cold files open again.
The data on the NAS stays where it is; delete it there when you no longer
need it.

## 9. Commands

| Command | |
|---|---|
| `nctier:status [--output=json]` | state, store, counts, problems |
| `nctier:store:configure --type=sftp\|s3\|local [options] [--keep]` | set the connection (`--keep` keeps options not given); give secrets with `--password-file`, `--secret-key-file` and `--private-key-file` (`-` for standard input), not on the command line |
| `nctier:store:test` | connection test; shows the host key fingerprint |
| `nctier:store:init [--adopt]` | initialise the store (`--adopt` an existing one) |
| `nctier:tier [--dry-run] [--force] [--user=] [--max-files=] [--max-bytes=]` | run tiering now (`--force` outside the time window and mode) |
| `nctier:evict [--force] [--max-files=]` | make local copies of cold files cold again |
| `nctier:recall <path>\|--file-id=\|--all` | bring files back |
| `nctier:inspect <path>` | what a file is: hot, cold, its object |
| `nctier:sweep [--gc] [--dry-run] [--confirm-instance]` | check every placeholder; collect garbage |
| `nctier:audit [--forget-lost]` | check every object on the NAS |
