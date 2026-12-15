#!/usr/bin/env python3
"""Inspect a committed release without silently omitting runtime changes."""

import argparse
import hashlib
import json
import re
import subprocess
import sys
import tarfile
from pathlib import PurePosixPath


class ManifestError(Exception):
    pass


def git(repo, *args):
    result = subprocess.run(['git', '-C', repo, *args], stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)
    if result.returncode:
        raise ManifestError('Git could not inspect the requested commits')
    return result.stdout


def entry(repo, commit, path):
    result = git(repo, 'ls-tree', '-z', commit, '--', path)
    if not result:
        return None
    parts = result.rstrip(b'\0').split(b'\t', 1)
    if len(parts) != 2 or parts[1].decode('utf-8') != path:
        raise ManifestError('Unexpected Git tree entry')
    fields = parts[0].decode('ascii').split()
    if len(fields) != 3 or fields[:2] != ['100644', 'blob'] or not re.fullmatch(r'[0-9a-f]{40}', fields[2]):
        raise ManifestError(f'Only regular non-executable files are supported: {path}')
    return fields[2]


def classify(path):
    if not re.fullmatch(r'[A-Za-z0-9_./-]+', path):
        raise ManifestError(f'Unsupported path: {path!r}')
    parts = PurePosixPath(path).parts
    if str(PurePosixPath(path)) != path or any(part in ('.', '..') or part.startswith('.') for part in parts):
        raise ManifestError(f'Hidden or unsafe path: {path}')
    if path.startswith(('tests/', 'docs/', 'automation/')) or path.endswith('.md'):
        return 'non-runtime'
    if path.startswith('app/') and path.endswith('.php'):
        return 'migration' if path.startswith('app/Database/Migrations/') else 'application'
    if path.startswith(('public/js/', 'public/css/')) and path.endswith(('.js', '.css')):
        return 'asset'
    if path.startswith('public/images/') and path.endswith(('.png', '.gif', '.jpg', '.jpeg', '.webp', '.ico')):
        return 'image'
    raise ManifestError(f'Runtime path requires a separate build review: {path}')


def create_manifest(repo, base, source):
    commits = []
    for ref in (base, source):
        value = git(repo, 'rev-parse', '--verify', f'{ref}^{{commit}}').decode('ascii').strip()
        if not re.fullmatch(r'[0-9a-f]{40}', value):
            raise ManifestError('Invalid commit identifier')
        commits.append(value)
    paths = git(repo, 'diff', '--name-only', '--no-renames', '-z', *commits, '--').split(b'\0')
    changes = []
    for raw in paths:
        if not raw:
            continue
        try:
            path = raw.decode('utf-8')
        except UnicodeDecodeError as exc:
            raise ManifestError('Non-UTF-8 path is unsupported') from exc
        kind = classify(path)
        if kind == 'non-runtime':
            continue
        old = entry(repo, commits[0], path)
        new = entry(repo, commits[1], path)
        if old == new:
            raise ManifestError(f'Invalid change: {path}')
        changes.append({'path': path, 'old': old, 'new': new, 'kind': kind})
    if not changes:
        raise ManifestError('No supported runtime changes found')
    return {'base_commit': commits[0], 'source_commit': commits[1], 'changes': changes}


def validate_manifest(manifest):
    if not isinstance(manifest, dict) or set(manifest) != {'base_commit', 'source_commit', 'changes'}:
        raise ManifestError('Invalid manifest format')
    for key in ('base_commit', 'source_commit'):
        if not isinstance(manifest[key], str) or not re.fullmatch(r'[0-9a-f]{40}', manifest[key]):
            raise ManifestError('Invalid manifest commit')
    changes = manifest['changes']
    if not isinstance(changes, list) or not changes or len(changes) > 10000:
        raise ManifestError('Invalid manifest change count')
    seen = set()
    for change in changes:
        if not isinstance(change, dict) or set(change) != {'path', 'old', 'new', 'kind'}:
            raise ManifestError('Invalid manifest entry')
        path = change['path']
        if not isinstance(path, str) or path in seen:
            raise ManifestError('Invalid or duplicate manifest path')
        seen.add(path)
        if classify(path) != change['kind'] or change['kind'] == 'non-runtime':
            raise ManifestError('Invalid runtime path type')
        for key in ('old', 'new'):
            value = change[key]
            if value is not None and (not isinstance(value, str) or not re.fullmatch(r'[0-9a-f]{40}', value)):
                raise ManifestError('Invalid blob identifier')
        if change['old'] == change['new']:
            raise ManifestError('Manifest entry has no change')


def verify_archive(manifest, archive):
    validate_manifest(manifest)
    expected = {change['path']: change['new'] for change in manifest['changes'] if change['new'] is not None}
    if len(expected) != sum(change['new'] is not None for change in manifest['changes']):
        raise ManifestError('Duplicate paths in manifest')
    found = set()
    with tarfile.open(archive, mode='r:') as tar:
        for member in tar:
            name = member.name.rstrip('/')
            if member.isdir():
                if not any(path.startswith(name + '/') for path in expected):
                    raise ManifestError(f'Unexpected archive directory: {name}')
                continue
            if not member.isfile() or name not in expected or name in found:
                raise ManifestError(f'Unexpected archive entry: {name}')
            content = tar.extractfile(member)
            if content is None:
                raise ManifestError(f'Archive entry cannot be read: {name}')
            digest = hashlib.sha1()
            digest.update(f'blob {member.size}\0'.encode('ascii'))
            while chunk := content.read(1024 * 1024):
                digest.update(chunk)
            if digest.hexdigest() != expected[name]:
                raise ManifestError(f'Archive content does not match candidate: {name}')
            found.add(name)
    if found != set(expected):
        raise ManifestError('Archive is missing candidate files')


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--repo', default='.')
    parser.add_argument('--base')
    parser.add_argument('--source')
    parser.add_argument('--manifest')
    parser.add_argument('--verify-archive')
    args = parser.parse_args()
    try:
        if args.manifest:
            if args.base or args.source:
                raise ManifestError('Supply a manifest or Git commits, not both')
            with open(args.manifest, encoding='utf-8') as stream:
                result = json.load(stream)
            validate_manifest(result)
        else:
            if not args.base or not args.source:
                raise ManifestError('Both Git commits are required')
            result = create_manifest(args.repo, args.base, args.source)
            validate_manifest(result)
        if args.verify_archive:
            verify_archive(result, args.verify_archive)
    except (ManifestError, UnicodeError, OSError, ValueError, tarfile.TarError) as exc:
        print(f'Release manifest refused: {exc}', file=sys.stderr)
        return 1
    print(json.dumps(result, sort_keys=True, separators=(',', ':')))
    return 0


if __name__ == '__main__':
    sys.exit(main())
