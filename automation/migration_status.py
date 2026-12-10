#!/usr/bin/env python3
"""Verify an isolated migration run against its committed migration manifest."""

import argparse
import hashlib
import json
import re
import sys

from release_manifest import ManifestError, validate_manifest


def parse_status(text):
    rows = {}
    for line in text.splitlines():
        fields = [field.strip() for field in line.split('|')]
        if len(fields) < 8 or not re.fullmatch(r'[0-9]{14}', fields[2]):
            continue
        key = (fields[1], fields[2], fields[3])
        if key in rows:
            raise ManifestError('Duplicate migration status entry')
        rows[key] = fields[5]
    if not rows:
        raise ManifestError('Migration status is missing or unreadable')
    return rows


def expected_migrations(manifest):
    validate_manifest(manifest)
    expected = set()
    versions = set()
    for item in manifest['changes']:
        if item['kind'] != 'migration':
            continue
        if item['old'] is not None or item['new'] is None:
            raise ManifestError('Only new migrations are supported')
        match = re.fullmatch(r'app/Database/Migrations/([0-9]{14})_([A-Za-z][A-Za-z0-9_]*)\.php', item['path'])
        if not match:
            raise ManifestError('Unsupported migration filename')
        if match.group(1) in versions:
            raise ManifestError('Duplicate migration version')
        versions.add(match.group(1))
        expected.add(('App', match.group(1), match.group(2)))
    if not expected:
        raise ManifestError('No migrations in candidate manifest')
    return expected


def applied(value):
    return bool(re.match(r'^[0-9]{4}-[0-9]{2}-[0-9]{2}', value))


def verify_before(manifest, text):
    expected = expected_migrations(manifest)
    rows = parse_status(text)
    pending = {key for key, date in rows.items() if not applied(date)}
    if pending != expected:
        raise ManifestError('Pending migrations differ from the candidate manifest')
    return rows


def verify_after(manifest, before, after):
    expected = expected_migrations(manifest)
    old = verify_before(manifest, before)
    new = parse_status(after)
    if set(old) != set(new) or any(not applied(date) for date in new.values()):
        raise ManifestError('Migration status changed unexpectedly or remains pending')
    for key in set(old) - expected:
        if old[key] != new[key]:
            raise ManifestError('Previously applied migration history changed')


def fingerprint(manifest, status):
    expected = expected_migrations(manifest)
    rows = parse_status(status)
    normalized = [[*key, ('applied' if applied(date) else 'pending') if key in expected else date]
                  for key, date in sorted(rows.items())]
    return hashlib.sha256(json.dumps(normalized, separators=(',', ':')).encode('utf-8')).hexdigest()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--manifest', required=True)
    parser.add_argument('--before', required=True)
    parser.add_argument('--after')
    parser.add_argument('--fingerprint', choices=('before', 'after'))
    args = parser.parse_args()
    try:
        with open(args.manifest, encoding='utf-8') as stream:
            manifest = json.load(stream)
        with open(args.before, encoding='utf-8') as stream:
            before = stream.read()
        if args.after:
            with open(args.after, encoding='utf-8') as stream:
                after = stream.read()
            verify_after(manifest, before, after)
        else:
            verify_before(manifest, before)
            after = None
        if args.fingerprint == 'after' and after is None:
            raise ManifestError('After status is required')
    except (ManifestError, OSError, ValueError) as exc:
        print(f'Migration status refused: {exc}', file=sys.stderr)
        return 1
    if args.fingerprint:
        print(fingerprint(manifest, before if args.fingerprint == 'before' else after))
    else:
        print('Migration status verified')
    return 0


if __name__ == '__main__':
    sys.exit(main())
