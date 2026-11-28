#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 VentumPhoenix
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Tests for nctier-restore.py: python3 tools/test_nctier_restore.py"""

import gzip
import hashlib
import json
import os
import secrets
import subprocess
import sys
import tempfile
import unittest

TOOL = os.path.join(os.path.dirname(os.path.abspath(__file__)), "nctier-restore.py")


def make_store(root, files, corrupt=(), missing=(), trashed=()):
    """Create a store directory like nctier writes it, plus a manifest."""
    with open(os.path.join(root, "nctier.json"), "w") as handle:
        json.dump({"format": "nctier-store", "version": 1, "storeId": "x", "instanceId": "y"}, handle)
    lines = []
    for owner, path, content in files:
        key = secrets.token_hex(16)
        directory = os.path.join(root, "objects", key[0:2], key[2:4])
        if path in trashed:
            directory = os.path.join(root, "trash", "2026-11-28")
        os.makedirs(directory, exist_ok=True)
        if path not in missing:
            with open(os.path.join(directory, key), "wb") as handle:
                handle.write(b"tampered" + content[8:] if path in corrupt else content)
        lines.append(json.dumps({"owner": owner, "path": path, "size": len(content), "mtime": 1600000000,
                                 "sha256": hashlib.sha256(content).hexdigest(), "key": key, "state": "cold"}))
    os.makedirs(os.path.join(root, "manifests"), exist_ok=True)
    with gzip.open(os.path.join(root, "manifests", "2026-11-28.jsonl.gz"), "wt") as handle:
        handle.write("\n".join(lines) + "\n")
    with open(os.path.join(root, "manifests", "latest.txt"), "w") as handle:
        handle.write("2026-11-28.jsonl.gz\n")


def run(*args):
    return subprocess.run([sys.executable, TOOL, *args], capture_output=True, text=True)


class RestoreTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.store = os.path.join(self.temp.name, "store")
        self.out = os.path.join(self.temp.name, "out")
        os.makedirs(self.store)

    def tearDown(self):
        self.temp.cleanup()

    def test_restores_verified_files_with_mtime(self):
        content = os.urandom(200_000)
        make_store(self.store, [("alice", "files/Photos/a.jpg", content), ("bob", "files/b.mp4", os.urandom(1000))])
        result = run(self.store, self.out)
        self.assertEqual(result.returncode, 0, result.stderr)
        restored = os.path.join(self.out, "alice", "files", "Photos", "a.jpg")
        with open(restored, "rb") as handle:
            self.assertEqual(handle.read(), content)
        self.assertEqual(int(os.path.getmtime(restored)), 1600000000)
        self.assertIn("restored 2", result.stdout)
        # Running again changes nothing.
        self.assertIn("already present 2", run(self.store, self.out).stdout)

    def test_objects_in_trash_are_found(self):
        make_store(self.store, [("alice", "files/old.jpg", os.urandom(5000))], trashed=("files/old.jpg",))
        result = run(self.store, self.out)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(os.path.isfile(os.path.join(self.out, "alice", "files", "old.jpg")))

    def test_corrupt_and_missing_objects_are_reported_not_restored(self):
        make_store(self.store, [("alice", "files/bad.jpg", os.urandom(5000)), ("alice", "files/gone.jpg", os.urandom(5000))],
                   corrupt=("files/bad.jpg",), missing=("files/gone.jpg",))
        result = run(self.store, self.out)
        self.assertEqual(result.returncode, 1)
        self.assertIn("CORRUPT", result.stderr)
        self.assertIn("MISSING", result.stderr)
        self.assertFalse(os.path.exists(os.path.join(self.out, "alice", "files", "bad.jpg")))

    def test_paths_cannot_escape_the_output_directory(self):
        make_store(self.store, [("alice", "../../escape.jpg", os.urandom(100))])
        result = run(self.store, self.out)
        self.assertEqual(result.returncode, 1)
        self.assertFalse(os.path.exists(os.path.join(self.temp.name, "escape.jpg")))

    def test_refuses_a_directory_that_is_not_a_store(self):
        os.remove(os.path.join(self.store, "nctier.json")) if os.path.exists(os.path.join(self.store, "nctier.json")) else None
        result = run(self.store, self.out)
        self.assertNotEqual(result.returncode, 0)


if __name__ == "__main__":
    unittest.main()
