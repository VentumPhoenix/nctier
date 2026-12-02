# nctier — Design

Status: design baseline for version 0.1 (targets Nextcloud 31 to 35).
This document is the reference for how nctier works and why. Code that
contradicts it is a bug in one of the two.

---

## 1. Goal

A Nextcloud app that keeps recently used files on the Nextcloud server's fast
local disk (the *hot tier*) and moves files that have not been used for a long
time to a slower, cheaper *cold tier*, typically a NAS at home (TrueNAS or
anything else that speaks SFTP or S3). Nextcloud, its clients and its users keep
seeing every file exactly where it was. Installing the app from the App Store,
entering the NAS connection and choosing a policy is all an administrator has
to do.

### Non-goals (for 0.1)

- Server-side encryption (`encryption` app) — refused, see §13.
- Object-store primary storage (S3 as Nextcloud's main storage) — refused, there
  is no local disk to tier from.
- Clustered setups with several application servers sharing one data
  directory.
- Setting up network connectivity to the NAS (VPN, tunnel). The NAS must be
  reachable from the Nextcloud server; nctier only needs host and credentials.
- Group folders as a *tiering source*. Placeholders that end up in group folders
  are still served correctly (§6), but the tiering job only picks files from
  users' home folders in 0.1.

---

## 2. Safety principles

Losing or corrupting data is the one failure this project must not have. Every
design decision below is checked against these rules.

| # | Rule |
|---|---|
| P1 | **A local copy is replaced only after the remote copy is proven correct and durable.** "Proven" means size and cryptographic hash verified *on the remote side*, and "durable" means re-verified after a settle period (§7.2). |
| P2 | **Remote objects are immutable and written once.** Every upload goes to a fresh random key. Nothing ever overwrites an object, so a bug cannot corrupt data that other files depend on. |
| P3 | **The local file system is the source of truth for references.** Every placeholder carries the identity of its remote object in a signed header. The database is an index that can be lost and rebuilt; it is never the only record of where data lives. |
| P4 | **Deleting remote data requires positive evidence of non-use, collected twice, separated by a retention period**, followed by a remote trash period. Any doubt (incomplete scan, unreadable placeholder, missing object, store identity conflict) stops deletion entirely. |
| P5 | **Fail closed.** When something is unclear — unreadable header, unreachable NAS, unexpected file change — the operation stops and leaves data as it was. A read that cannot be served correctly fails; it never returns wrong bytes. |
| P6 | **Never change what Nextcloud and sync clients see.** Size, mtime, file id and ETag of a file are identical before and after tiering, recall and eviction. |
| P7 | **Every step is crash-safe.** Each state transition is a single atomic file-system operation (`rename`) or is idempotent and recoverable. |
| P8 | **Assume our own bookkeeping can be wrong.** Safety-critical decisions are re-verified against the file system and the remote store at the moment they are made. |

---

## 3. Architecture overview

```
                 Nextcloud 31–35 (PHP)                            NAS (TrueNAS, …)
 ┌──────────────────────────────────────────────────────┐        ┌──────────────────┐
 │ WebDAV / Web UI / apps / occ / cron                  │        │ <root>/          │
 │        │                                             │        │   nctier.json    │
 │        ▼                                             │        │   objects/ab/cd/ │
 │  View / Node API                                     │  SFTP  │   tmp/           │
 │        │                                             │  or S3 │   trash/         │
 │        ▼                                             │◄──────►│   manifests/     │
 │  storage wrappers (quota, trashbin, …)               │        └──────────────────┘
 │        │                                             │
 │        ▼                                             │
 │  nctier TieringWrapper ── placeholder? ── yes ──► remote read stream
 │        │ no                                          │
 │        ▼                                             │
 │  Local / Home storage ──► data directory (hot tier)  │
 │                                                      │
 │  background jobs: tier · recall · evict · sweep/GC · health · audit
 └──────────────────────────────────────────────────────┘
```

Components:

- **Placeholder** — the local stand-in for a cold file: same path, same size,
  same mtime, a signed 4 KiB header pointing at the remote object, and a sparse
  hole for the rest. See §4.
- **Remote store** — SFTP, S3 or a local directory (e.g. an NFS mount), behind a
  common interface. See §5.
- **TieringWrapper** — a Nextcloud storage wrapper that detects placeholders on
  content access and serves them from the remote store. See §6.
- **Services and jobs** — tiering (hot → cold), recall (cold → cached), eviction
  (cached → cold), sweep and garbage collection, audit, health. See §7–§10.

Everything runs inside Nextcloud as an ordinary app. No root, no FUSE, no
system services, no changes outside the data directory.

---

## 4. Placeholders

### 4.1 Why placeholders, not virtual entries

The alternative would be to delete the local file and let the wrapper pretend
it still exists. That breaks as soon as the wrapper is not in the call path:
`occ files:scan`, any code path that inspects the disk directly, or the app
being disabled would see missing files and delete their file-cache entries —
taking shares, tags, comments, favourites and version history with them.

A placeholder is a real file with the original size and mtime. Nextcloud's
scanner compares size and storage mtime; both are unchanged, so it keeps the
file id and reuses the ETag (verified against `OC\Files\Cache\Scanner` in
31.0.14, and by the integration tests up to 35). Sync clients see no change.

### 4.2 Format (version 1)

A placeholder is a regular file of exactly the original size *N*:

```
offset 0      4 KiB header block
              ├─ magic: "\x00\xffNCTIER-PLACEHOLDER/1\n"          (23 bytes)
              ├─ human-readable notice (ASCII, explains what this file is)
              ├─ "--\n"
              ├─ JSON line: {"v":1,"store":"<uuid>","key":"<32 hex>",
              │              "size":N,"sha256":"…","md5":"…",
              │              "mtime":M,"created":T}
              ├─ "mac:" + hex(HMAC-SHA256(key, bytes[0 .. end of JSON line]))
              └─ NUL padding up to 4096
offset 4096   hole (sparse, no blocks allocated) up to N
```

- **Magic** starts with `\x00\xff`, so no text file ever matches by accident.
- **Notice** tells anyone who opens the raw file (for example while the app is
  disabled) that the content lives in cold storage and is safe.
- **HMAC** is keyed with a value derived from Nextcloud's `secret`
  (`config.php`). A user cannot forge a placeholder that points at somebody
  else's object, and the key survives a database restore.
- **Minimum size**: only files of at least 64 KiB are ever tiered, so a
  placeholder always has room for its header and the probe in §4.3 can skip
  all smaller files.
- **Permissions and owner** are copied from the original file.

### 4.3 Detection

A file is a placeholder if and only if it is at least 64 KiB long and its first
bytes are the magic. Detection happens on *content* access only (open for
reading, `file_get_contents`, `hash`, `getLocalFile`, copy). For a normal file
the extra cost is reading 23 bytes from a handle that is opened anyway.

If the magic matches but the header does not parse, the HMAC is wrong or the
sizes disagree, the file is treated as a **damaged placeholder**: reads fail,
an administrator is notified, and garbage collection is suspended (P4, P5).

A user can upload such a file too: one built to look like a placeholder, or
a raw placeholder from an old backup. It cannot point at anybody's data,
because its signature cannot be right, but it does suspend garbage
collection for the whole instance until an administrator deletes it; the
notification names the path. Nothing is lost meanwhile, deletions only
wait. This is the price of P4: an unreadable placeholder might be a real
one whose object is still needed.

Detection deliberately does not depend on the database, on sparseness or on
file modes. A placeholder copied byte for byte by any code path (Nextcloud has
several, see §6.3) is still recognised, and so is a placeholder restored from a
backup.

### 4.4 Creating and replacing placeholders

A placeholder is never written in place. It is built as a temporary file in the
same directory, named `.<name>.nctier-<random>.part`, then `fsync`ed, given the
original mtime and permissions, and finally moved over the original with an
atomic `rename()`. Nextcloud's scanner ignores `*.part` files. A crash leaves
either the original or the complete placeholder, never a mixture. The same
pattern is used in reverse to restore content (recall).

---

## 5. Remote stores

### 5.1 Layout

```
<root>/nctier.json                    store marker
<root>/objects/<k0k1>/<k2k3>/<key>    object data (key = 32 random hex chars)
<root>/objects/…/<key>.meta.json      SFTP/local only: object metadata
<root>/tmp/<key>.<random>.upload      SFTP/local only: uploads in progress
<root>/trash/<yyyy-mm-dd>/<key>       soft-deleted objects (§9.4)
<root>/manifests/<date>.jsonl.gz      daily path → object manifest (§10.4)
<root>/instances/<instance>.json      heartbeat for clone detection (§9.6)
```

Keys are random, not content hashes. Content addressing would allow
de-duplication but would also mean that two files can share one key that a
faulty upload could overwrite (P2). Random keys make every object belong to
exactly one upload.

S3 stores object metadata as `x-amz-meta-*` headers on the object instead of a
`.meta.json` file. For S3, `tmp/` is not needed: an object only becomes visible
once its upload is complete.

### 5.2 Store marker and identity

`nctier.json` holds the format version, a random `storeId` and the Nextcloud
`instanceid`. A store is only used if its marker matches the configuration. The
store's root must be empty, or not yet exist, when it is initialised; nctier's
own directories count as empty as long as they hold no object, as a
connection test can leave them. nctier refuses to adopt a non-empty directory
without a marker, so it never writes into somebody's existing photo share by
mistake, and it never takes a location with nctier objects but no marker for
a new store. Every placeholder records the
`storeId`, so a placeholder can never be served from the wrong store.

Pointing the configuration at a new, empty location while objects of the
configured store exist is refused as well. A new store id would leave every
existing placeholder pointing at a store nctier no longer uses: the data
would still exist, but Nextcloud could not open it. If the NAS merely moved
(new address), the configuration must point at the existing store location,
whose marker then matches. In 0.1, switching to a different store requires
bringing all files back first.

### 5.3 Verification

| Store | During upload | After upload |
|---|---|---|
| S3 | every request carries `Content-MD5`; the server rejects corrupted bodies | `HEAD`: size equal, ETag equal to the expected MD5 or multipart ETag, and each part's ETag checked. With SSE-KMS or SSE-C the ETag is no MD5: such buckets are refused, with that reason; SSE-S3 keeps it |
| SFTP | SHA-256 computed over the bytes actually sent | remote size equal **and** SHA-256 computed on the NAS (`sha256sum`/`sha256` via SSH exec) — or, where exec is not allowed, the object is read back and hashed |
| Local dir | SHA-256 over bytes sent, `fsync` | size and SHA-256 re-read |

For SFTP, uploads are written to `tmp/` and renamed into `objects/` only after
verification. The SFTP rename fails if the target exists, which enforces P2.

A hash on the NAS reads the whole object from its disks, which takes minutes
for a large one on hard disks: the time allowed grows with the size (at
10 MiB/s, plus the connection timeout). A hash that does not come back in
that time, or at all (a file the NAS cannot read just now), says nothing
about the content. It is no verification failure: the upload, the eviction
or the audit's check is tried again later, and nothing is marked missing.
The same holds for an object in a local directory that cannot be read just
now (no read permission, an I/O error of the mount).

### 5.4 Settle-then-commit

A NAS acknowledges a write before the data is necessarily on disk (ZFS commits
transaction groups every few seconds). If it lost power in that window while
the local copy had already been replaced, the file would be gone. So an upload
only makes a file CACHED (§7). The local file is replaced in a later run, after
a settle period (default 15 minutes), and only after the remote object has been
checked again: size, plus remote hash where the store supports it.

### 5.5 Reads

Placeholders are served through a seekable PHP stream that reads ranges from
the remote store (S3 `Range` GET, chunked SFTP reads), so HTTP range requests
and video seeking work. A round trip to a NAS behind a VPN takes tens of
milliseconds, so on SFTP the stream sends many read requests of 32 KiB at
once, as OpenSSH's `sftp` does: 8 after opening or a jump, so that the first
bytes come quickly, then twice as many each time up to 64, which is 2 MiB per
round trip. It reads every answer before it returns data, so no request is
outstanding when the connection is used for something else. After a timeout
or a failure with requests outstanding, it closes the connection: an answer
still on its way could otherwise be taken for that of a later request, and
its bytes for those of another file. The next operation connects anew.

When a file is read sequentially from start to end, the stream hashes the
data and holds back the final chunk until the SHA-256 matches the
placeholder. A corrupted object therefore never reaches a client complete:
the transfer aborts short of `Content-Length`. Such an object is marked
missing, as in §7.3.

### 5.6 Connection details

- **SFTP**: password or key authentication. The app can generate an RSA key
  pair and show the public key to paste into the NAS user's `authorized_keys`.
  The host key fingerprint is pinned on first use and must be confirmed by the
  administrator; a changed host key stops all store access.
- **S3**: endpoint, region, bucket, optional prefix, path-style addressing
  (default on, needed for MinIO and most self-hosted servers), TLS verification
  (default on; Nextcloud's trusted certificates are honoured). The SDK's
  automatic CRC checksums are switched to "when required" because many
  S3-compatible servers reject them.
- **Local directory**: for a NAS mounted into the server (NFS/SMB). Marked as
  advanced, because a hanging mount blocks PHP processes.

### 5.7 Security

The NAS, and whoever administers it, is trusted with the cold files, as the
server's own disks are with the hot ones: objects are stored as they are,
unencrypted, since nctier needs server-side encryption switched off. The
manifest and the `.meta.json` of each object name files and owners, so that
they can be restored without Nextcloud (§10). What nctier promises:

- **Users reach no other user's data.** Placeholders are signed with an HMAC
  whose key is derived from the instance's `secret` (§4.2): a user cannot
  forge one that points at another object. The app's endpoints find files
  by their id in the folder of the user who asks, and keeping a file local
  needs the right to change it.
- **Only the NAS user reads the store.** Directories nctier creates on an
  SFTP NAS have mode 700, those in a local store 770 (the web server's
  group). The administrator sets the mode of the store's root.
- **Nobody between the server and the NAS reads or changes anything.** SFTP
  checks the pinned host key before it sends credentials; S3 verifies TLS
  certificates by default. Content is verified by SHA-256 or MD5 on upload,
  and by SHA-256 on every full read (§5.3, §5.5).
- **Credentials stay on the server.** They are stored as sensitive app
  config, which Nextcloud encrypts in the database; the admin page gets them
  only as `***`. `occ nctier:store:configure` reads them from files or
  standard input, since options are visible in the process list, the shell
  history and Nextcloud's audit log.
- **Changes are recorded.** Nextcloud's audit log (app admin_audit) records
  every occ command, and nctier adds what an administrator changes on its
  page: the connection (secrets only by name), the settings, a new key pair,
  the initialisation of a store.
- **The restore tool stays in its directories.** It takes only object keys
  that nctier makes and writes only below its output directory, whatever a
  manifest says.

Libraries: nctier uses the `aws/aws-sdk-php` and `phpseclib/phpseclib` that
Nextcloud bundles, behind its own `RemoteStore` interface. Nextcloud 31
bundles phpseclib 2 (namespace `phpseclib`), later releases phpseclib 3
(namespace `phpseclib3`), which throws exceptions where version 2 returned
false. `SftpSession` hides the difference: it gives the SFTP store the
behaviour of version 2 with either, so a dropped connection is an offline
NAS with both. The read stream sends its own SFTP packets (§5.5); phpseclib
starts its SFTP subsystem only with the first of its own calls, so
`SftpSession` starts it before the first such packet of a connection.

The test suite runs against an OpenSSH server with shell access, a chrooted
SFTP-only server, and RustFS as the S3-compatible server. MinIO no longer
publishes community container images, so it is not part of the test matrix
and is no longer a natural recommendation for a NAS. On TrueNAS, SFTP is the
simplest and best-verified option.

---

## 6. The storage wrapper

### 6.1 Where it is applied

The wrapper is registered from a `BeforeFileSystemSetupEvent` listener, the
same mechanism `files_trashbin` uses, with a high priority so that it sits
directly above the physical storage, below quota, trash bin and other
wrappers. The app declares `<types><filesystem/></types>`, so it is loaded in
every context that touches files: web, WebDAV, public links, cron and `occ`.

It wraps every mount whose storage is backed by `OC\Files\Storage\Local`:
user homes, the root storage (group folders live there), and external storages
of type *Local*. Shared mounts are skipped (`getMountType() === 'shared'`),
because they already reach the owner's wrapped storage, and so are storages
that already contain the wrapper. Only home storages are tiering *sources*. All
other wrapped storages only *serve* placeholders that arrive there through a
move or copy.

### 6.2 Intercepted operations

Everything not listed passes through unchanged. In particular, all metadata
operations (`stat`, `filesize`, `filemtime`, `getMetaData`,
`getDirectoryContent`, `getETag`, `file_exists`, …) need no special handling,
because the placeholder already has the right size and mtime.

| Operation | Placeholder behaviour |
|---|---|
| `fopen(r)` | probe; if placeholder → seekable remote stream (§5.5); record access; queue a background recall if the policy allows |
| `fopen(w, w+, x, x+)` | pass-through: the content is replaced, the placeholder disappears naturally |
| `fopen(r+, a, a+, c, c+)` | probe; if placeholder → synchronous recall first (or fail if the NAS is offline), then pass through. A partial write must never land in a placeholder |
| `file_get_contents` | probe; if placeholder → read the remote object completely, verify SHA-256 |
| `hash` | probe; if placeholder → stored SHA-256/MD5, otherwise hash the remote stream |
| `getLocalFile` | probe; if placeholder → synchronous recall and return the real path (or a verified temporary copy if the cache budget does not allow a recall) |
| `copy` (same storage) | files: placeholder → *copy-on-write*: a new placeholder with the same header, no transfer. Directories: own recursion, so that nested placeholders are copied the same way (Nextcloud's generic recursion would make dense copies) |
| `copyFromStorage` (as target) | when the source is Local-backed: same as `copy`, resolving the source's physical path the way `Local::copyFromStorage` does; otherwise pass-through (a stream copy that reads through the source wrapper) |
| `moveFromStorage` (as target) | pass-through, except where Local would `rename()` placeholders across mounts: `rename()` copies every byte there, so the placeholders are copied sparse with their times (as in `copyFromStorage`) and the source is removed, as `rename()` does. Whether two paths share a mount, a hard link tells (it only works within one); its temporary name is one Nextcloud ignores |
| `rename`, `unlink`, `rmdir`, `touch`, `writeStream`, `file_put_contents` | pass-through. A rename moves the placeholder and its header together |

### 6.3 Paths that bypass wrappers (verified in Nextcloud 31.0.14; the integration tests cover them up to 35)

| Path | What happens | Why it is safe |
|---|---|---|
| `Local::copyFromStorage` / `moveFromStorage` for Local-backed sources: raw `copy()` / `rename()` of the physical file | the header travels with the bytes | every Local-backed target is wrapped, so copies are caught in §6.2 before Local's raw path. Moves keep the placeholder intact |
| `Local::rename` falling back to copy+unlink across file systems | dense (non-sparse) copy of the placeholder | still a valid placeholder, served and referenced like any other; it uses its full size on disk until it is recalled or deleted (re-sparsifying is on the roadmap, §16) |
| `Common::copy` recursing inside Local for directory copies | would make dense copies | wrapper implements directory copy itself (§6.2) |
| versions: `View::copy` before overwrite, `moveFromStorage` on rollback | copy → copy-on-write placeholder in `files_versions`; rollback → rename | old content stays referenced by the version, restore works without transfer |
| trash bin: `moveFromStorage` into `files_trashbin` | rename | the placeholder lives on in the trash; restore is a rename back |
| `View::fopen` returns false | Nextcloud removes the cache entry only if the file is physically missing | a placeholder always exists physically, so an offline NAS never causes cache loss |

### 6.4 Overhead on hot files

Only content reads of files ≥ 64 KiB pay for the probe: reading 23 bytes from
the handle that is being opened anyway, then a seek back. There are no
database queries on the hot path. Access tracking (§8.1) uses Nextcloud's
`BeforeNodeReadEvent` and writes at most once per file per day.

---

## 7. Lifecycle

Three states, three transitions:

```
          upload + verify                 evict (settled, unchanged,
   HOT ───────────────────────► CACHED ──── re-verified) ───────────► COLD
    ▲                            │  ▲                                  │
    │  local content changed     │  │        recall (download, verify) │
    └────────────────────────────┘  └──────────────────────────────────┘
```

- **HOT** — a normal local file without a remote copy. No index row.
- **CACHED** — the local file holds the full content *and* a verified,
  identical remote copy exists. Index row with the object and a snapshot of the
  local `stat`.
- **COLD** — the local file is a placeholder. Index row with the object.

Tiering a file means uploading it (HOT → CACHED) and, once the upload has
settled, evicting it (CACHED → COLD). A file read back from the NAS becomes
CACHED again, and is later evicted with no upload at all, because its remote
copy is still valid. So "commit after upload" and "evict after recall" are the
same code path, with the same checks.

A CACHED file that is modified simply becomes HOT. Eviction detects the change
(size, mtime, SHA-256), so writes to cached files need no interception.

### 7.1 Upload (HOT → CACHED)

For each candidate (§8):

1. Resolve the file through the user's file system. Skip it unless it is a
   regular file (not a symlink, link count 1) whose size and mtime match the
   file cache.
2. Skip it if it is already a placeholder (the index is repaired instead).
3. Optionally make sure previews exist (§8.3), so the gallery keeps working
   while the NAS is offline.
4. Insert an object row (state *uploading*) with a fresh random key.
5. Record the file's `stat` (inode, size, mtime, ctime). Stream the file to
   the store while computing SHA-256 and MD5. S3 uploads carry `Content-MD5`
   per part.
6. Verify remotely (§5.3). On failure, delete the object (it is unique and
   unreferenced) and move on.
7. `stat` the file again: if it changed during the upload, delete the object
   and move on.
8. Mark the object *present* (`verified_at`, `last_ref_at` = now). Write the
   index row: CACHED, object, `stat` snapshot, `cached_at = now`.

### 7.2 Eviction (CACHED → COLD)

Eligible when the object has settled (`verified_at` older than the settle
period, §5.4) and either the file is cold by policy (§8.2), or it was not read
for the cache TTL, or the cache is over budget (least recently used first).

1. Re-verify the object remotely: size, plus remote hash where available. If
   it is missing or wrong, the file goes back to HOT and an administrator is
   alerted.
2. Take Nextcloud's **shared** lock on the file, which blocks writers.
3. `stat` the file. It must equal the snapshot, otherwise the file changed:
   back to HOT. Then re-hash it: the SHA-256 must equal the object's,
   otherwise back to HOT.
4. Build the placeholder temp file (§4.4), `fsync` it, read its header back
   and verify it.
5. Upgrade to the **exclusive** lock. If that fails, the file is in use, so
   skip it this time.
6. `stat` once more, keep a read handle on the original, then `rename()` the
   placeholder into place. Afterwards `fstat` the old handle: if size or mtime
   changed after all (a writer that bypassed locking), restore the original
   from the handle and abort.
7. Index row → COLD, write the log entry, release the lock.

| Crash after step | State left behind | Recovery |
|---|---|---|
| 1–5 | original intact, maybe a stale `.part` | retried next run; `.part` cleaned after 24 h |
| 6 (rename done) | placeholder in place, index still says CACHED | eviction and sweep re-index from the header |
| upload, before step 8 | object *uploading*, never referenced | deleted by housekeeping after 24 h |

### 7.3 Recall (COLD → CACHED)

Triggered by a read (queued, background) or synchronously for `r+`/`a` opens and
`getLocalFile`.

1. Check free space: N plus the configured minimum must be available. Check
   the cache budget.
2. Download into a temp file in the same directory, hashing as it goes.
   Verify SHA-256 and size against the header. On a hash mismatch the
   object is marked missing (§9.5), which alerts administrators and pauses
   tiering and GC; the recall aborts. A download that ends early is a
   failed recall, retried later: it can be a dropped connection.
3. Give the temp file the placeholder's current mtime and permissions, then
   `fsync`.
4. Take the exclusive lock. Re-read the placeholder: same object key, same
   `stat` as before the download. Otherwise abort.
5. `rename()` the temp file over the placeholder. Index → CACHED with a fresh
   `stat` snapshot.

---

## 8. Policy

### 8.1 Access tracking

Nextcloud does not record when a file was last read, so nctier does. A
listener on `BeforeNodeReadEvent` stores the last access per file id. It
ignores CLI and cron contexts, so background scanners never keep files hot,
and requests for previews (§8.5). It writes at most once per file per day
(throttled through the distributed cache), and daily housekeeping forgets
the reads of deleted files. For files without a recorded access, the last
access is `max(mtime, upload time, filesystem atime if enabled)`.

### 8.2 Candidates

A file is a candidate when all of these hold:

- it lives in a user's home under `files/`
- its type matches the configured list. Entries are MIME types
  (`application/zip`), MIME groups (`image/*`) or file name endings
  (`*.iso`): Nextcloud knows no MIME type for many large formats such as disk
  images. The default is the storage hogs: pictures (raw photos included),
  videos, archives and disk images. Audio, documents and software can be
  added (`lib/Service/FileTypes.php`)
- it is at least the minimum size (default 1 MiB, never below 64 KiB)
- it was last accessed, and last modified, more than *min age* ago (default 60
  days)
- it is not excluded by user, group or path rules. Path patterns are
  relative to the user's files; a folder excludes everything below it, and
  `*` and `?` also match `/` (`fnmatch` without `FNM_PATHNAME`), so `*.tmp`
  excludes such files in every folder. Matching too much only keeps files
  local

The selection is a paginated query on the file cache, the largest files
first. That is the order of the file cache's index on storage, size and file
id, so each page is read from the index in order and the query stops after
one page, however many files the server holds. Files in excluded or
kept-local folders are left out after the query; the next page starts after
them all the same.

### 8.3 Previews before tiering

Optionally (default on) the tiering job asks Nextcloud for the configured
preview sizes (default 256 px square and 1024 px) while the file is still
local. Nextcloud derives other sizes from its stored maximum preview without
touching the original, so browsing photo libraries keeps working while the NAS
is offline.

### 8.4 Modes and limits

- `off` → `dry-run` → `active`. A dry run reports what would move: the
  number of files and bytes, and the largest files. New installations start
  `off`.
- While the environment check reports an error, the admin page does not
  switch to `active`; tiering would not run then anyway (§14).
- Time window (default 01:00–07:00), upload and download bandwidth limits,
  maximum bytes per run. A file larger than that goes on its own at the
  start of a run, so it never blocks the files after it.
- Recall on access (default on), cache budget (default 20 GiB), cache TTL
  (default 30 days), minimum free local space (default 10 GiB).

### 8.5 What users see, and keeping files local

Only files move. Folders always stay on the server, so browsing never needs
the NAS. A cold picture keeps its previews on the server (§8.3), so photo
libraries show thumbnails and full-screen previews; the original is fetched
from the NAS when somebody opens or downloads it. A preview that does not
exist yet is made from a temporary copy of the original: the picture stays
cold, and making the preview is no use of it (§8.1). Previews are recognised
by their routes (thumbnails and the viewer, public shares, trash, versions,
Photos, Memories), never by a WebDAV path, which is the user's own.

Every file has a state:

- **hot**: only on the server
- **cached**: on the server, with a verified copy on the NAS (after an upload
  that has not settled yet, or after a recall)
- **cold**: a placeholder; the content is on the NAS

The Files app shows it. The file list marks cold files with a cloud and
files kept local with a pin. The sidebar tab "Cold storage" shows the state,
says why a file is not moved (its type, its size), has the box "Never move
this file to cold storage" and, for a cold file, "Bring it back now". Both
come from WebDAV properties, `nc:nctier-state` (`hot`, `cached`, `cold`,
`folder`) and `nc:nctier-pinned`; a folder listing costs one database query
for all its children.

The listing reads the state from nctier's index, so the index follows what
users do at once, not only with the next sweep. A copy of a cold file is a
placeholder for the same object and is indexed as cold when Nextcloud has
given it a file id; an overwritten cold file loses its row and is hot;
restoring a cold version, which moves the old placeholder into place, makes
the file cold again. A write costs one index lookup; only files of at least
64 KiB are read, and only their first bytes, through their own storage.

A user can **keep a file or a folder local**. A folder kept local covers
everything below it. Kept-local files are never uploaded and never evicted:
an eviction asks again under the file's lock, just before the swap, so a
file kept local while it runs stays local. Keeping a cold file local brings
it back, also over the cache budget. So does moving, copying or restoring a
cold file from the trash bin into a folder kept local, or restoring a cold
version there, and daily housekeeping brings back whatever is kept local but
cold all the same (a recall that failed, a change behind Nextcloud's back).
Pins are stored by file id (`nctier_pins`), so they survive renames
and moves; pins of deleted files are removed daily. Only users who may
change a file can keep it local, and the administrator can switch the
feature off.

---

## 9. References and garbage collection

### 9.1 What counts as a reference

An object is referenced if any of these holds:

- a placeholder anywhere in the data directory, or in a Local external storage,
  names it
- any index row names it — CACHED rows always, COLD rows until the sweep has
  checked them (§9.2)
- its `last_ref_at` is recent

Placeholders are the authority (P3). Index rows only add references, they
never remove any.

Timestamps have one-second resolution. Whenever two events fall into the
same second, the rules treat their order as unknown and keep the object.

### 9.2 Sweep

A sweep walks every location where placeholders can exist:

- the whole data directory, except Nextcloud's own `appdata_<instanceid>`
  (only that one directory: a user may be called `appdata_something`) and
  the files at its top level. Those are Nextcloud's own (the SQLite
  database, logs); no storage keeps files there. Opening the SQLite
  database and closing it again would release the locks the sweeping
  process itself holds on it (POSIX locks belong to the process), and a
  concurrent write could corrupt it.
- user homes outside the data directory (custom home paths)
- all Local external storage roots

For each file of at least 64 KiB, it reads the first bytes and parses any
placeholder header. Objects it finds get `last_seen_sweep = sweep id`. Missing
object rows are inserted (needed after a database restore), and objects that
garbage collection had already moved towards deletion are flagged for
restoration.

The index then serves as an independent second source. For every COLD row
whose object the sweep did not see, the file is checked directly:

- **not a placeholder any more** (deleted or overwritten): the row is stale
  and removed
- **still a placeholder for that object**: the sweep missed a location, so it
  counts as incomplete
- **outside a home folder**: cannot be checked, so the row is kept, which
  keeps the object referenced

A sweep is **complete** only if every root was walked without errors, every
storage location could be resolved, and no damaged placeholder was found.
Incomplete sweeps never lead to deletions. When `localstorage.allowsymlinks`
is enabled, the sweep follows symlinks with loop protection; a link whose
target is gone is passed by, as Nextcloud passes it.

Every decision about time uses Nextcloud's clock and the times in its
database: the settle period, the retention period, the day of the remote
trash. The NAS's clock dates only the temporary uploads on the store, which
housekeeping removes when they are a day old: a NAS clock that is off by
minutes or hours changes nothing.

Temporary files of nctier (`.<name>.nctier-<hex>.part`) older than a day are
removed on the way. Files preserving a concurrent writer's content
(`.nctier-restore-*`) are never removed automatically: they hold user data
that could not be put back in place. The sweep reports them; the health
check shows them on the admin page and notifies administrators, who move
the content into place by hand.

### 9.3 Deletion rule

After a complete sweep *S*, an object is moved to remote trash only if all of
these hold:

1. an earlier complete sweep (a different sweep, recorded as
   `unreferenced_sweep`) already found it unreferenced, at least *retention*
   (default 30 days) before *S* started
2. *S* did not see it either
3. no index row refers to it
4. `last_ref_at` is older than the first unreferenced sighting
5. GC is not suspended (see below)

Even with a retention of zero, two different sweeps are required.

The transition is a conditional database update (`present → trashing` only if
the conditions still hold). Every operation that creates a reference — a
copy-on-write, or re-indexing — bumps `last_ref_at` with a conditional update
on the same row, so the two cannot interleave.

GC is suspended by any of these: an incomplete last sweep, an unresolved audit
finding, a damaged placeholder, a store marker mismatch, an instance identity
conflict (§9.6), or the administrator's "never delete" setting.

Suspending GC stops deletions only. An object that a sweep flagged because a
placeholder for it reappeared is still brought back from the remote trash
(§9.4), because that never deletes anything. Only a read-only store, or a
store that cannot be reached or whose marker does not match, prevents it.

### 9.4 Remote trash

"Deleting" an object moves it to `trash/<date>/`: a rename on SFTP and local
stores, a server-side copy plus delete on S3. Objects are purged after the
remote trash period (default 30 days). If a sweep ever finds a placeholder for
a trashed object, the object is restored automatically; this is logged as a
warning and recorded in the event log.

The day of the trash is recorded when trashing begins (`present → trashing`),
before the object moves. A collection that stops in between (a crash, a
timeout) leaves the object "trashing"; collections never overlap, so the next
one settles it: an object still among the objects is present again, any other
is trashed on the recorded day, from where it can be restored and is purged
like any other. The audit counts objects being trashed as known.

### 9.5 Audit

Weekly, and on demand, the audit lists the store and compares it with the
database. A referenced object that is missing or has the wrong size is
critical: GC is suspended, tiering pauses and administrators are notified.
Tiering means uploads and evictions alike, and `--force` does not override
it: no further local copy is replaced while the store is known to lose data.
Recalls keep working. Objects on the store that the database does not know
are reported, never deleted.

The audit compares sizes, because listing the store is cheap and hashing
every object is not. It compares content too where that downloads nothing:

- S3 lists the MD5 of every object uploaded in one part (up to 64 MiB), and
  the audit compares it with the database.
- Where the store hashes an object itself (SFTP with a shell, a local
  directory), each audit hashes some: those never checked, then those
  checked longest ago, up to 20 GiB or 2000 objects, so that every object is
  checked in turn.

An object with other content counts as missing. Damaged content that no
audit has hashed yet is caught when the object is read or recalled (the
read fails, §5.5), and when it is verified again before an eviction, which
also marks it missing.

Nothing stops tiering or a collection while the audit runs. A referenced
object that the listing does not show is asked for directly before it counts
as missing, up to 1000 of them per audit: it may have been uploaded after the
listing, and some S3 servers list new objects late. An object that a
collection takes to the remote trash while its content is checked is not
counted as missing either.

The audit names the files that need a missing object. There are two ways
out:

- **The object comes back** (restored from a NAS snapshot, a remount): the
  next audit finds it intact — the right size and the right content, hashed
  on the store, compared with the MD5 in an S3 listing, or else read back —
  and everything resumes. An object that was marked missing because its
  content was wrong stays missing even if its size is right.
- **The data is lost for good**: the administrator deletes the affected files
  in Nextcloud, including their trash bin items and versions, runs a sweep
  and then `occ nctier:audit --forget-lost`. That marks a missing object as
  deleted only if the latest complete sweep found no placeholder for it, no
  index row names it, and nothing referenced it since that sweep started:
  the same kind of evidence that garbage collection needs (§9.3). It deletes
  nothing; it only stops waiting for data that will not come back.

### 9.6 Clone protection

A copy of a production instance (for staging, say) has the same database,
`instanceid` and `storeId`. Its garbage collector would happily delete objects
that production still needs. Every run therefore writes a heartbeat with a
random per-run nonce to `instances/<instanceid>.json`, and each instance keeps
the nonces it wrote. Before deleting anything, GC reads the heartbeat. A nonce
it did not write means another instance is using the store under the same
identity: GC suspends and administrators are notified. If the alarm is
false (after a database restore the instance no longer knows its own last
nonce), `occ nctier:sweep --confirm-instance` writes a new heartbeat.

A *read-only* store setting is provided for intentional clones, such as a
staging copy that shares the production store. Such an instance only reads
cold files. It writes nothing at all to the store: no uploads, heartbeats,
manifests (which would replace production's disaster-recovery list),
garbage collection or test objects.

---

## 10. Operations

### 10.1 NAS offline

| Action | Behaviour |
|---|---|
| browse, previews of tiered photos | works (previews are local) |
| upload, edit, delete | works (always local) |
| restore from the trash bin, restore a version | works (placeholders are moved, not read) |
| open or download a cold file | fails cleanly with 503 (retryable) and a message for the user; never wrong bytes |
| download a folder with cold files as a ZIP file | refused with 503 before it starts: the NAS is asked once, because a ZIP file is streamed and a file that cannot be read in the middle would only break it. Without cold files it works |
| tiering, recall, eviction, GC | pause |

A circuit breaker in the distributed cache makes requests fail fast instead of
each waiting for a TCP timeout. It closes after a minute, or as soon as a
check succeeds. Without Redis or Memcached the distributed cache is the web
server's APCu, which cron and `occ` do not share: a breaker opened by a web
request then closes after the minute or with the connection test of the
admin page, not with `occ nctier:store:test`. Health checks run every 5 minutes; when the
store is offline for longer than 30 minutes, administrators are notified; a
NAS that merely reboots is not worth a message.

**What users are told.** A user who cannot open a cold file learns why and
what to do, in their language (`ColdFileProblem`):

| Problem | Message |
|---|---|
| the NAS cannot be reached | "This file is stored on the NAS, which cannot be reached at the moment. Try again later. If this lasts, contact your administrator." |
| its object is missing or has the wrong size or content | "This file cannot be opened because its copy on the NAS is missing or damaged. Contact your administrator." The object is marked missing (§9.5), which tells the administrators |
| anything else (a store that cannot be used, a damaged placeholder) | "This file cannot be opened at the moment because of a problem with the storage. Contact your administrator." |

Visitors of public links get the message without the administrator, who is
not theirs. The message reaches users three ways:

- **WebDAV.** A plugin asks the NAS before a GET of a cold file starts and
  answers 503 with the message, and `Retry-After` while the NAS is offline;
  sync clients show it next to the file. The open that follows does not ask
  the NAS again. Without the plugin, Nextcloud would answer "Could not open
  file … file does seem to exist" and log every such download as a critical
  error with a stack trace. A HEAD request reads nothing and is answered as
  always: the Files app asks with HEAD before a download and removes a file
  that fails it from the list, as if it had been deleted.
- **A notification.** Browsers often show only a failed download, and
  apps like the PDF viewer or an office suite their own message. So the
  user also gets a Nextcloud notification, which the desktop client and the
  mobile apps show too: one for each kind of problem, however many files
  fail. Those about an offline NAS are withdrawn once it is back. A preview
  that cannot be made sends none.
- **The Files app.** While the NAS is known to be offline, cold files are
  marked *Not available*, and the sidebar says why.

**What is logged.** The outage once when it starts ("The cold storage cannot
be reached: …", a warning) and once when it ends, by whichever process
notices it; each file that could not be opened meanwhile at the level info;
a missing or damaged object as critical. The database records since when
the NAS cannot be reached, unlike the breaker shared by every process with
or without Redis: a successful check, or a cold file that opens, ends it.

A tiering run whose store goes away in the middle stops at the first file
that finds it gone and opens the breaker, instead of waiting for the same
timeout with every other file. An upload cut off that way is not deleted on
the unreachable store; its row stays "uploading" and housekeeping removes it
once the store is back.

A store that answers but refuses access (a wrong SFTP password or key, a
wrong S3 secret, a TLS certificate Nextcloud does not trust) is not
offline: it is reported as a configuration problem and does not trip the
circuit breaker. A connection that drops in the
middle of a transfer is offline: the upload leaves no object, the read
fails short of the full size and is retried later.

### 10.2 Background jobs

| Job | Interval | Work |
|---|---|---|
| `TierJob` | 15 min | uploads (HOT → CACHED) and evictions (CACHED → COLD) within the time window and budgets |
| `RecallJob` | 5 min | drain the recall queue, with growing retry delays |
| `MaintenanceJob` | daily | sweep and GC weekly, audit weekly, manifest and log pruning daily |
| `HealthJob` | 5 min | store reachability and marker, environment, disk space; administrator notifications |

All heavy jobs hold a database lease, so overlapping cron runs or background
workers never run the same job twice. Nextcloud must use system cron.

Administrators get a Nextcloud notification when a problem appears (store
offline, marker mismatch, missing objects, damaged placeholders, incomplete or
overdue sweeps, low disk space). The notification is withdrawn once the
problem is resolved. Users are notified when a cold file of theirs cannot be
opened (§10.1).

### 10.3 Commands

| Command | Purpose |
|---|---|
| `nctier:status [--output=json]` | configuration, store state, counts |
| `nctier:store:configure`, `nctier:store:test`, `nctier:store:init [--adopt]` | set up the cold storage |
| `nctier:tier [--dry-run] [--force] [--user] [--max-files] [--max-bytes]` | run the tiering pipeline now |
| `nctier:evict` | run evictions now |
| `nctier:recall <path>…  \| --file-id … \| --all` | bring files back |
| `nctier:inspect <path>` | tiering state, placeholder header, object, history |
| `nctier:sweep [--gc] [--dry-run] [--confirm-instance]` | sweep and garbage collection |
| `nctier:audit [--forget-lost]` | compare the store with the database; give up on lost objects nothing refers to any more (§9.5) |

### 10.4 Disaster recovery

- **Database lost or restored from an older backup** — placeholders carry
  their object identity; `occ nctier:sweep` rebuilds the object table, and
  the next tiering run indexes the cold files it finds in users' files
  again instead of uploading them.
- **Server lost completely** — the store keeps a daily manifest (path, user,
  size, mtime, SHA-256, object key) of the cold files the index knows,
  copies of cold files included, leaving out files changed since they were
  tiered (their size or time on disk differs from the index row, which
  records both as Nextcloud does). `tools/nctier-restore.py` rebuilds a
  folder tree from a store directory and a manifest. Then it restores every
  other object on the store under `_unlisted/<owner>/<path at upload>`, from
  the object's metadata: old versions and trash bin items of cold files have
  no manifest entry, and neither have files tiered since the last manifest. So no data on the NAS
  is left behind. The tool runs directly on the NAS for SFTP and local
  stores and needs no Nextcloud.
- **Accidental deletion** — data stays on the NAS for retention plus the
  remote trash period. ZFS snapshots of the NAS dataset are strongly
  recommended as an additional, independent safety net.

Backups of the Nextcloud server contain placeholders, not cold content. The
NAS dataset is part of the backup scope.

### 10.5 Removing the app

`occ nctier:recall --all` prepares the removal:

1. It finds every placeholder wherever the sweep looks for one: in every
   user's home directory, also in the trash bin and in versions, in group
   folders, and in external storages of type Local. The index is not enough:
   it does not know copies, trash bin items or versions (P3).
2. It refuses to start unless they all fit, each on the disk it comes back
   to, with the minimum free space to spare.
3. It switches tiering off, so that nothing goes cold again, and brings
   every file back with the usual checks.
4. It runs a sweep over every location where placeholders can exist, and
   reports success only if the sweep is complete and found none. Anything
   left, such as a file whose object cannot be read, is listed by path.

Only then can the app be disabled safely. If the app is disabled while
placeholders exist, no data is lost, but cold files cannot be opened (they
show the placeholder notice) until the app is enabled again. Nextcloud
disables apps that are incompatible with a new server version, so nctier must
be updated before Nextcloud. The documentation and the admin page say so
prominently.

---

## 11. Data model

| Table | Key | Purpose |
|---|---|---|
| `nctier_objects` | id; unique (store_id, object_key) | every remote object: size, hashes, state (uploading/present/trashing/trashed/deleted/missing), created/verified/last_ref/trashed timestamps, last_seen_sweep, unreferenced_since |
| `nctier_files` | fileid | index of local files with tiering state (cached/cold), object id, local stat snapshot, timestamps |
| `nctier_access` | fileid | last recorded access |
| `nctier_queue` | fileid | recall requests |
| `nctier_runs` | id | job runs and sweeps: kind, status, timestamps, stats, nonce |
| `nctier_log` | id | audit trail of state transitions (pruned after N days) |
| `nctier_leases` | name | mutual exclusion for jobs |
| `nctier_pins` | fileid | files and folders users keep local (§8.5) |

Settings live in app config. Store credentials are encrypted with Nextcloud's
`ICrypto` and flagged as sensitive.

---

## 12. Configuration reference

| Setting | Default | Notes |
|---|---|---|
| store type and connection | — | SFTP, S3 or local directory |
| mode | `off` | `off` / `dry-run` / `active` |
| file types | pictures, videos, archives, disk images | MIME types, groups (`image/*`) or name endings (`*.iso`) |
| minimum size | 1 MiB | never below 64 KiB |
| minimum age | 60 days | since last access and last modification |
| exclusions | none | users, groups, path patterns (§8.2) |
| only these groups | everybody | |
| file system access times | on | reads the file system saw count as use (§8.1) |
| previews before tiering | on | sizes 256 (crop), 1024 |
| time window | 01:00–07:00 | empty = always |
| bandwidth up / down | unlimited | KiB/s |
| max bytes per run | 50 GiB | |
| settle period | 15 min | |
| recall on access | on | |
| cache budget / TTL | 20 GiB / 30 days | |
| minimum free local space | 10 GiB | recalls stop below |
| GC retention | 30 days | |
| remote trash period | 30 days | |
| never delete | off | disables GC entirely |
| read-only store | off | for intentional clones |
| SFTP verification | auto | remote hash if exec works, else read-back |
| users may keep files local | on | §8.5 |

---

## 13. Interplay with Nextcloud features

| Feature | Behaviour |
|---|---|
| Sync clients | no ETag changes of files, no re-downloads; reading a cold file is just slower. Swapping a placeholder in or out changes the directory's mtime on disk, so a full `occ files:scan` afterwards gives the folder a new ETag: clients list it again and download nothing |
| Shares, public links | served through the owner's wrapped storage |
| Versions | copy-on-write: old content stays referenced, restore without transfer |
| Trash bin | placeholders move into and out of the trash; space on the NAS is released after trash expiry, retention and remote trash |
| Quota | unchanged: quotas count logical size |
| Previews | generated before tiering; served locally |
| Photos / Memories / Recognize / full-text search | anything that reads all originals in the background recalls them; run those indexers before enabling tiering, or exclude the files. Background reads are not counted as access |
| Antivirus | files are scanned on upload while hot |
| Server-side encryption | not supported, tiering refuses to start. Disable tiering and recall everything before enabling encryption. Switched on anyway, nothing is lost: cold files stay readable and copyable, tiering stops, and `occ nctier:recall --all` brings everything back, versions included. Nextcloud then flags old versions of files written before as encrypted, which they are not, so it cannot read them, cold or not; their content stays intact on disk |
| End-to-end encryption | works: encrypted files are opaque blobs, excluded by default MIME filter |
| Group folders | served correctly; not a tiering source in 0.1. A cold file moved into a group folder stays a sparse placeholder. A copy into one is made by the group folder's own wrappers (quota, ACL), which nctier must not bypass: it is a valid placeholder written byte for byte, so it uses its full size on disk. Keeping such a file local, "Bring it back now" and `recall --all` bring it back; it then stays local. The sweep checks their index rows like those of home folders |
| External storages (non-Local) | not touched |
| Object storage as primary | not supported |

---

## 14. Failure modes

| Failure | Outcome |
|---|---|
| NAS power loss right after upload | the settle period and re-verification catch it before the local copy is replaced |
| upload corrupted in transit | the remote hash or `Content-MD5` rejects it |
| file modified during upload | the stat or hash comparison under lock aborts the commit |
| writer bypassing Nextcloud locks during commit | the post-rename `fstat` detects it and restores from the open handle |
| crash anywhere | atomic renames plus idempotent jobs; the sweep re-indexes |
| database restored or lost | placeholders are self-describing; the sweep rebuilds |
| app disabled | the placeholder notice is shown instead of content; no data loss; versions keep references |
| NAS object deleted externally | the audit detects it: GC and tiering suspended, alert naming the affected files (§9.5) |
| NAS object changed externally, same size | the audit detects it where that downloads nothing (S3 MD5, hash on the NAS), otherwise the next read, recall or re-verification does; then as deleted (§9.5) |
| wrong or foreign store configured | marker mismatch: store refused |
| instance cloned | heartbeat nonce conflict: GC suspended |
| bug in reference tracking | two sweeps, retention, remote trash, plus NAS snapshots |
| local file system without sparse-file support | self-test refuses tiering (placeholders would use full space) |

---

## 15. Testing

Data safety is only as good as its tests. Four layers:

1. **Unit tests** (PHPUnit, no Nextcloud): placeholder codec and HMAC, stream
   wrappers (seek, ranges, hash hold-back), GC rules, the time window, the
   local-directory store. PHP 8.1–8.5. The policy as a whole (modes,
   exclusions, limits, ages) is tested against a real instance.
2. **Integration tests** (PHPUnit inside a real Nextcloud container: 31 with
   MariaDB, PostgreSQL, SQLite and without Redis, 32 to 35 with MariaDB, and
   the development branch as an early warning that may fail): every
   row of §6.2 and §6.3 against real storages — versions, trash, shares,
   rename/copy/move, `files:scan`, DAV size checks — using a local-directory
   store.
3. **Fault injection**: named fault points in every multi-step operation
   (`upload.after`, `evict.before_rename`, `evict.swapped`,
   `recall.downloaded`, `gc.before_trash`, …). Tests crash the operation at
   each point and assert that recovery converges with no data loss. Tests
   can also run their own code at a point, so that another party acts at
   exactly the critical moment: a reader holding the file open, a writer
   that ignores locks, a client uploading over WebDAV, a copy made while
   garbage collection trashes the object.
4. **End-to-end tests over HTTP** (Docker Compose: Nextcloud 31 to 35, MariaDB,
   Redis, RustFS as the S3 server, two SFTP servers — one with shell access,
   one SFTP-only). The tests talk to the container's web server the way sync
   clients and browsers do: WebDAV `PROPFIND` (ETag, size, mtime, file id of
   files and their folders unchanged through tiering, recall and eviction),
   downloads and range requests compared byte for byte, `503` while the NAS
   is offline while listing, uploads, edits and deletes keep working, share
   recipients and public links. Every store implementation also passes the
   same contract tests against the real servers.

A **model-based randomised test** (`tests/Integration/ModelBasedTest.php`)
runs random sequences of create, overwrite, append, rename, copy, delete,
restore from the trash bin, version restore, a second user copying files
out of a share and deleting those copies, tier, recall, evict, sweep and
GC with zero retention, a lost index, crashes at the fault points and the
store going offline and online. A model records what every file must
contain. After every step it checks these invariants:

- every file reads back exactly the expected bytes, or fails cleanly while
  offline
- every placeholder anywhere (files, trash bin, versions) has its object on
  the store, recorded as present, so no referenced object is ever trashed
- a version only ever holds content its file really had
- file ids, sizes, mtimes and ETags are unchanged by tiering operations, even
  when they crash
- no temporary files are left behind

Each run uses a random seed and prints it on failure;
`NCTIER_MODEL_SEED=<seed>` replays the sequence, `NCTIER_MODEL_STEPS` sets
its length.

An upgrade test (`dev/test-upgrade.sh`) installs the latest published
release in a Nextcloud of its own, makes files cold with it, switches to the
current code and runs `occ upgrade`: settings must be kept, cold files must
stay cold and read back byte for byte, and the new version must work on the
old data.

CI runs unit tests and linting on every push, and the integration and
end-to-end suites on every push to `main` and nightly: on Nextcloud 31 with
MariaDB, with PostgreSQL, with SQLite, and with MariaDB but without Redis
(database locking, no distributed cache), on Nextcloud 32 to 35 with
MariaDB, and, allowed to fail, on Nextcloud's development branch; the
browser tests on 31 and 35; and the upgrade test.
[test-coverage.md](test-coverage.md) maps every behaviour of this document to
the test that covers it.

---

## 16. Roadmap after 0.1

- group folders as a tiering source
- resumable uploads for very large files
- several stores, and migration between stores
- WebDAV and SMB stores
- optional client-side encryption of objects
- per-user opt-in/opt-out in personal settings
- dry-run report broken down per user and file type
- re-sparsifying dense placeholders
