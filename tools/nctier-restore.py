#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
"""
Rebuild a folder tree from an nctier store, without Nextcloud.

For SFTP and local-directory stores the store is a plain directory on the NAS
(it contains nctier.json, objects/ and manifests/). Run this on the NAS:

    python3 nctier-restore.py /mnt/tank/nctier /mnt/tank/restored

Every file from the latest manifest is copied to OUTPUT/<owner>/<path>, its
SHA-256 is verified and its modification time restored.

Then every other object on the store is restored too, so that no data is
left behind: copies, old versions and trash bin items of cold files are not
in the manifest, nor are files tiered since it was written. They go to
OUTPUT/_unlisted/<owner>/<path>, under the path they had when they were
uploaded (from the object's .meta.json). --manifest-only skips this.

Nothing in the store is changed. Existing identical files are skipped, so
the tool can be re-run. Only Python's standard library is needed.
"""

import argparse
import gzip
import hashlib
import json
import os
import re
import shutil
import sys

# Object keys as nctier makes them: a manifest naming anything else could
# make this tool copy files from outside the store.
KEY = re.compile(r"[0-9a-f]{32}")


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
    parser.add_argument("--manifest-only", action="store_true", help="do not restore objects the manifest does not name")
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
    named = set()
    with gzip.open(manifest, "rt", encoding="utf-8") as lines:
        for number, line in enumerate(lines, 1):
            try:
                entry = json.loads(line)
                if not isinstance(entry.get("key"), str) or not KEY.fullmatch(entry["key"]):
                    raise ValueError("not an object key: %r" % (entry.get("key"),))
                named.add(entry["key"])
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

    unlisted = 0
    if not args.manifest_only:
        unlisted, unlisted_failed = restore_unlisted(args.store, args.output, named, args.dry_run)
        failed += unlisted_failed

    print("restored %d, already present %d, missing %d, failed %d; %d objects not in the manifest restored under _unlisted/"
          % (restored, skipped, missing, failed, unlisted))
    sys.exit(0 if missing == 0 and failed == 0 else 1)


def restore_unlisted(store, output, named, dry_run):
    """Restore every object the manifest does not name, by its metadata."""
    restored = failed = 0
    objects = os.path.join(store, "objects")
    if not os.path.isdir(objects):
        return 0, 0
    for directory, _, names in sorted(os.walk(objects)):
        for key in sorted(names):
            if key.endswith(".meta.json") or key in named:
                continue
            source = os.path.join(directory, key)
            meta = read_meta(source + ".meta.json")
            owner = str(meta.get("owner") or "_unknown_owner")
            relative = str(meta.get("path") or ("objects/" + key)).lstrip("/")
            if relative.startswith(owner + "/"):
                relative = relative[len(owner) + 1:]
            try:
                target = safe_join(output, "_unlisted", owner, relative)
            except ValueError as error:
                print("UNSAFE   object %s (%s)" % (key, error), file=sys.stderr)
                failed += 1
                continue
            expected = meta.get("sha256")
            if os.path.isfile(target):
                # Without metadata there is no checksum to verify against, but
                # an identical earlier restore is still recognised.
                if sha256_of(target) == (expected or sha256_of(source)):
                    continue
                target = target + "." + key[:8]
            if dry_run:
                print("would restore _unlisted/%s/%s" % (owner, relative))
                restored += 1
                continue
            os.makedirs(os.path.dirname(target), exist_ok=True)
            partial = target + ".nctier-restore"
            shutil.copyfile(source, partial)
            if expected is not None and sha256_of(partial) != expected:
                os.remove(partial)
                print("CORRUPT  object %s does not match its checksum" % key, file=sys.stderr)
                failed += 1
                continue
            os.replace(partial, target)
            if isinstance(meta.get("mtime"), int):
                os.utime(target, (meta["mtime"], meta["mtime"]))
            restored += 1
    return restored, failed


def read_meta(path):
    try:
        with open(path, encoding="utf-8") as handle:
            data = json.load(handle)
        return data if isinstance(data, dict) else {}
    except (OSError, ValueError):
        return {}


if __name__ == "__main__":
    main()
