#!/usr/bin/env python3
"""Verify an extracted Rise source handoff before dependency installation."""
import hashlib
import json
import os
import sys
from pathlib import Path, PurePosixPath

if sys.argv[2:] not in ([], ['--runtime']) or len(sys.argv) < 2:
    raise SystemExit('Usage: python3 scripts/verify-source-manifest.py SOURCE_SHA256.json [--runtime]')
runtime = sys.argv[2:] == ['--runtime']
root = Path(__file__).resolve().parent.parent
manifest = Path(sys.argv[1]).resolve()
expected = json.loads(manifest.read_text(encoding='utf-8'))
if not isinstance(expected, dict) or not expected:
    raise SystemExit('Empty or invalid source manifest.')
for name, digest in expected.items():
    path = PurePosixPath(name)
    if path.is_absolute() or '..' in path.parts or path.as_posix() != name:
        raise SystemExit('Unsafe manifest path.')
    if not isinstance(digest, str) or len(digest) != 64 or any(c not in '0123456789abcdef' for c in digest):
        raise SystemExit(f'Invalid SHA-256: {name}')
# The terminal installer pins the clean manifest before using this mode.
# Source entries are always checked, including files inside runtime directories.
def generated(name):
    if name in {'.env', 'public/storage', 'bootstrap/cache/packages.php', 'bootstrap/cache/services.php'}:
        return True
    return name.startswith(('vendor/', 'storage/', 'DB_BACKUPS/'))

actual = set()
for directory, folders, files in os.walk(root, followlinks=False):
    for leaf in folders + files:
        path = Path(directory) / leaf
        name = path.relative_to(root).as_posix()
        if path.is_symlink():
            if runtime and name == 'public/storage' and path.resolve() == root / 'storage/app/public':
                continue
            raise SystemExit(f'Unexpected symlink: {name}')
        if runtime and name in {'vendor', 'storage/framework', 'storage/logs'} and leaf in folders:
            folders.remove(leaf)
            actual.update(key for key in expected if key.startswith(name + '/') and (root / key).is_file())
        if path.is_file() and path != manifest and (name in expected or not runtime or not generated(name)):
            actual.add(name)
if actual != set(expected):
    raise SystemExit(f'Unexpected source paths. Missing: {sorted(expected.keys() - actual)}. Extra: {sorted(actual - expected.keys())}.')
for name, digest in expected.items():
    source = root / name
    if source.resolve() != source or hashlib.sha256(source.read_bytes()).hexdigest() != digest:
        raise SystemExit(f'Source hash mismatch: {name}')
scope = ' (runtime present)' if runtime else ''
print(f'PASS: {len(expected)} source hashes verified{scope}.')
