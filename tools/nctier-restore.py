#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
"""
Rebuild a folder tree from an nctier store, without Nextcloud.

For SFTP and local-directory stores the store is a plain directory on the NAS
(it contains nctier.json, objects/ and manifests/). Run this on the NAS:

    python3 nctier-restore.py /mnt/tank/nctier /mnt/tank/restored

Every file from the latest manifest is copied to OUTPUT/<owner>/<path>, its
SHA-256 is verified and its modification time restored. Nothing in the store
is changed. Existing identical files are skipped, so the tool can be re-run.
Only Python's standard library is needed.
"""

import argparse
import gzip
import hashlib
import json
import os
import shutil
import sys


def object_path(store, key):
    return os.path.join(store, "objects", key[0:2], key[2:4], key)


def find_object(store, key):
    path = object_path(store, key)
    if os.path.isfile(path):
        return path
    trash = os.path.join(store, "trash")
    if os.path.isdir(trash):
        for day in sorted(os.listdir(trash), reverse=True):
            candidate = os.path.join(trash, day, key)
            if os.path.isfile(candidate):
                return candidate
    return None


def sha256_of(path):
    digest = hashlib.sha256()
    with open(path, "rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def safe_join(base, *parts):
    """Join without ever leaving base, whatever the manifest says."""
    target = os.path.normpath(os.path.join(base, *parts))
    if os.path.commonpath([os.path.abspath(base), os.path.abspath(target)]) != os.path.abspath(base):
        raise ValueError("path escapes the output directory: %r" % (parts,))
    return target


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("store", help="store directory (contains nctier.json)")
    parser.add_argument("output", help="where to put the restored files")
    parser.add_argument("--manifest", help="manifest file to use (default: the latest)")
    parser.add_argument("--dry-run", action="store_true", help="only report what would be restored")
    args = parser.parse_args()

    if not os.path.isfile(os.path.join(args.store, "nctier.json")):
        sys.exit("%s is not an nctier store (no nctier.json)" % args.store)

    manifest = args.manifest
    if manifest is None:
        latest = os.path.join(args.store, "manifests", "latest.txt")
        if not os.path.isfile(latest):
            sys.exit("No manifest found in the store")
        with open(latest, encoding="utf-8") as handle:
            manifest = os.path.join(args.store, "manifests", handle.read().strip())

    restored = skipped = missing = failed = 0
    with gzip.open(manifest, "rt", encoding="utf-8") as lines:
        for number, line in enumerate(lines, 1):
            try:
                entry = json.loads(line)
                owner = entry.get("owner") or "_unknown_owner"
                relative = entry["path"].lstrip("/")
                target = safe_join(args.output, owner, relative)
                source = find_object(args.store, entry["key"])
            except (ValueError, KeyError) as error:
                print("line %d: skipped (%s)" % (number, error), file=sys.stderr)
                failed += 1
                continue
            if source is None:
                print("MISSING  %s/%s (object %s)" % (owner, relative, entry["key"]), file=sys.stderr)
                missing += 1
                continue
            if os.path.isfile(target) and os.path.getsize(target) == entry["size"] and sha256_of(target) == entry["sha256"]:
                skipped += 1
                continue
            if args.dry_run:
                print("would restore %s/%s" % (owner, relative))
                restored += 1
                continue
            os.makedirs(os.path.dirname(target), exist_ok=True)
            partial = target + ".nctier-restore"
            shutil.copyfile(source, partial)
            if sha256_of(partial) != entry["sha256"]:
                os.remove(partial)
                print("CORRUPT  %s/%s (object %s does not match its checksum)" % (owner, relative, entry["key"]), file=sys.stderr)
                failed += 1
                continue
            os.replace(partial, target)
            os.utime(target, (entry["mtime"], entry["mtime"]))
            restored += 1

    print("restored %d, already present %d, missing %d, failed %d" % (restored, skipped, missing, failed))
    sys.exit(0 if missing == 0 and failed == 0 else 1)


if __name__ == "__main__":
    main()
