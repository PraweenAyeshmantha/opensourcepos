#!/usr/bin/env python3
"""Build a candidate overlay from a validated, complete release manifest."""

import argparse
import hashlib
import json
import os
import pathlib
import re
import shlex
import subprocess
import sys
import tarfile
import tempfile

from release_manifest import ManifestError, validate_manifest, verify_archive


OVERLAY_MOUNT = '/tmp/candidate-context'


def run(*args, input_bytes=None):
    result = subprocess.run(args, input=input_bytes, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)
    if result.returncode:
        detail = (result.stderr or b'').decode('utf-8', 'replace').strip().splitlines()[-1:]
        suffix = f': {detail[0][-300:]}' if detail else ''
        raise ManifestError(f'Command failed: {args[0]} {args[1]}{suffix}')
    return result.stdout


def apply_script(changes):
    """Shell script that applies every change in one image layer.

    Each file is installed root:www-data 0644 like the former per-file COPY,
    but existing directories keep their owner and mode, and a large release
    adds one layer instead of one per file (deep images hit the overlay
    mount limit)."""
    lines = ['set -eu']
    created = set()
    for change in changes:
        target = '/app/' + change['path']
        if change['new'] is None:
            lines.append(f'rm -f -- {shlex.quote(target)}')
            continue
        parts = change['path'].split('/')[:-1]
        for depth in range(1, len(parts) + 1):
            directory = '/app/' + '/'.join(parts[:depth])
            if directory in created:
                continue
            created.add(directory)
            quoted = shlex.quote(directory)
            lines.append(f'[ -d {quoted} ] || {{ mkdir -- {quoted} && chown root:www-data {quoted} && chmod 755 {quoted}; }}')
        source = shlex.quote(f'{OVERLAY_MOUNT}/overlay/{change["path"]}')
        quoted = shlex.quote(target)
        lines.append(f'rm -f -- {quoted}')
        lines.append(f'cp -- {source} {quoted}')
        lines.append(f'chown root:www-data {quoted}')
        lines.append(f'chmod 644 {quoted}')
    return '\n'.join(lines) + '\n'


def check_candidate(candidate, changes):
    for change in changes:
        path = '/app/' + change['path']
        if change['new'] is None:
            if subprocess.run(('docker', 'run', '--rm', '--network', 'none', '--entrypoint', 'sh', candidate, '-c', 'test ! -e "$1" && test ! -L "$1"', 'check', path),
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, check=False).returncode:
                raise ManifestError(f'Candidate still contains a removed file: {change["path"]}')
            continue
        data = run('docker', 'run', '--rm', '--network', 'none', '--entrypoint', 'cat', candidate, path)
        if blob_hash(data, change.get('kind') == 'image') != change['new']:
            raise ManifestError(f'Candidate file differs from the manifest: {change["path"]}')


def blob_hash(data, binary=False):
    # Text files may have been shipped from Windows checkouts with CRLF; binary images must match byte for byte.
    if not binary:
        data = data.replace(b'\r\n', b'\n')
    return hashlib.sha1(f'blob {len(data)}\0'.encode('ascii') + data).hexdigest()


def check_file(image, container, change):
    path = '/app/' + change['path']
    expected = change['old']
    link_check = 'p=$1; while [ "$p" != /app ]; do [ ! -L "$p" ] || exit 1; p=${p%/*}; done; [ ! -L /app ]'
    for command in (('docker', 'run', '--rm', '--network', 'none', '--entrypoint', 'sh', image, '-c', link_check, 'check', path),
                    ('docker', 'exec', container, 'sh', '-c', link_check, 'check', path)):
        if subprocess.run(command, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, check=False).returncode:
            raise ManifestError(f'Baseline path is a link or cannot be inspected: {change["path"]}')
    if expected is None:
        for command in (('docker', 'run', '--rm', '--network', 'none', '--entrypoint', 'sh', image, '-c', 'test ! -e "$1" && test ! -L "$1"', 'check', path),
                        ('docker', 'exec', container, 'sh', '-c', 'test ! -e "$1" && test ! -L "$1"', 'check', path)):
            result = subprocess.run(command, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, check=False)
            if result.returncode:
                raise ManifestError(f'New file is present or baseline could not be inspected: {change["path"]}')
        return
    for command in (('docker', 'run', '--rm', '--network', 'none', '--entrypoint', 'cat', image, path),
                    ('docker', 'exec', container, 'cat', path)):
        result = subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, check=False)
        if result.returncode != 0 or blob_hash(result.stdout, change.get('kind') == 'image') != expected:
            raise ManifestError(f'Baseline differs from the declared source: {change["path"]}')


def build(manifest_path, archive, releases, token):
    if not re.fullmatch(r'[0-9a-f]{32}', token):
        raise ManifestError('Invalid candidate identifier')
    manifest_path = pathlib.Path(manifest_path)
    with manifest_path.open(encoding='utf-8') as stream:
        manifest = json.load(stream)
    validate_manifest(manifest)
    for change in manifest['changes']:
        if change['kind'] == 'migration' and (change['old'] is not None or change['new'] is None):
            raise ManifestError('Only new migration files are supported')
    verify_archive(manifest, archive)
    releases = pathlib.Path(releases)
    releases.mkdir(mode=0o700, parents=True, exist_ok=True)
    record = releases / f'{token}.record'
    saved_manifest = releases / f'{token}.manifest.json'
    if record.exists() or record.is_symlink() or saved_manifest.exists() or saved_manifest.is_symlink():
        raise ManifestError('Candidate record already exists')
    container = run('docker', 'inspect', '-f', '{{.Id}}', 'stable-test-ospos').decode().strip()
    image = run('docker', 'inspect', '-f', '{{.Image}}', container).decode().strip()
    if not re.fullmatch(r'[0-9a-f]{64}', container) or not re.fullmatch(r'sha256:[0-9a-f]{64}', image):
        raise ManifestError('Invalid baseline container or image')
    if run('docker', 'image', 'inspect', '-f', '{{.Architecture}}', image).strip() != b'arm64':
        raise ManifestError('Baseline image is not ARM64')
    mounts = json.loads(run('docker', 'inspect', '-f', '{{json .Mounts}}', container))
    for mount in mounts:
        destination = mount['Destination']
        if (destination == '/app' or destination.startswith('/app/')) and destination not in ('/app/.env', '/app/public/uploads'):
            raise ManifestError('Unexpected application mount')
    diff = run('docker', 'diff', container).decode('utf-8').splitlines()
    for row in diff:
        path = row[2:]
        if path.startswith('/app/') and not path.startswith(('/app/writable/', '/app/public/uploads/')) and path not in ('/app/.env', '/app/writable', '/app/public/uploads'):
            raise ManifestError('Running application has changes outside its image')
    for change in manifest['changes']:
        check_file(image, container, change)
    tag = f'ospos-toolkit:candidate-{token}'
    base_tag = f'ospos-toolkit:migration-base-{token}'
    for checked_tag in (tag, base_tag):
        if subprocess.run(('docker', 'image', 'inspect', checked_tag), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0:
            raise ManifestError('Candidate or temporary base tag already exists')
    built = False
    manifest_created = False
    record_created = False
    base_tag_created = False
    try:
        run('docker', 'tag', image, base_tag)
        base_tag_created = True
        with tempfile.TemporaryDirectory(prefix='migration-build-', dir=releases) as name:
            scratch = pathlib.Path(name)
            with tarfile.open(archive, 'r:') as tar:
                for change in manifest['changes']:
                    if change['new'] is None:
                        continue
                    path = scratch / 'overlay' / change['path']
                    path.parent.mkdir(parents=True, exist_ok=True)
                    with tar.extractfile(change['path']) as source, path.open('wb') as destination:
                        while chunk := source.read(1024 * 1024):
                            destination.write(chunk)
                    path.chmod(0o644)
            (scratch / 'apply.sh').write_text(apply_script(manifest['changes']), encoding='utf-8')
            user = run('docker', 'image', 'inspect', '-f', '{{.Config.User}}', image).decode().strip()
            switch_user = user not in ('', 'root', '0', '0:0')
            dockerfile = [f'FROM {base_tag}']
            if switch_user:
                dockerfile.append('USER root')
            dockerfile.append(f'RUN --mount=type=bind,target={OVERLAY_MOUNT} ["/bin/sh", "{OVERLAY_MOUNT}/apply.sh"]')
            if switch_user:
                dockerfile.append(f'USER {user}')
            (scratch / 'Dockerfile').write_text('\n'.join(dockerfile) + '\n', encoding='utf-8')
            run('docker', 'build', '--network', 'none', '--quiet', '--tag', tag, str(scratch))
            built = True
        if run('docker', 'inspect', '-f', '{{.Id}}', 'stable-test-ospos').decode().strip() != container:
            raise ManifestError('Test container changed during build')
        if run('docker', 'image', 'inspect', '-f', '{{.Id}}', base_tag).decode().strip() != image:
            raise ManifestError('Temporary baseline tag changed during build')
        candidate = run('docker', 'image', 'inspect', '-f', '{{.Id}}', tag).decode().strip()
        if not re.fullmatch(r'sha256:[0-9a-f]{64}', candidate):
            raise ManifestError('Invalid candidate image identity')
        if run('docker', 'image', 'inspect', '-f', '{{.Architecture}}', candidate).strip() != b'arm64':
            raise ManifestError('Candidate image is not ARM64')
        layers = [int(run('docker', 'image', 'inspect', '-f', '{{len .RootFS.Layers}}', checked).strip()) for checked in (image, candidate)]
        if layers[1] != layers[0] + 1:
            raise ManifestError('Candidate image must add exactly one layer')
        check_candidate(candidate, manifest['changes'])
        for change in manifest['changes']:
            if change['new'] is not None and change['path'].endswith('.php'):
                run('docker', 'run', '--rm', '--network', 'none', '--entrypoint', 'php', candidate, '-l', '/app/' + change['path'])
        migration = any(change['kind'] == 'migration' for change in manifest['changes'])
        manifest_bytes = json.dumps(manifest, sort_keys=True, separators=(',', ':')).encode('utf-8')
        manifest_hash = hashlib.sha256(manifest_bytes).hexdigest()
        lines = [f'image={candidate}', f'base_image={image}', f'base_commit={manifest["base_commit"]}', f'source_commit={manifest["source_commit"]}', f'tag={tag}', f'migration_required={str(migration).lower()}', f'manifest_sha256={manifest_hash}']
        fd = os.open(saved_manifest, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        manifest_created = True
        with os.fdopen(fd, 'wb') as output:
            output.write(manifest_bytes)
        fd = os.open(record, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        record_created = True
        with os.fdopen(fd, 'w', encoding='utf-8') as output:
            output.write('\n'.join(lines) + '\n')
        return candidate
    except Exception:
        if record_created:
            record.unlink(missing_ok=True)
        if manifest_created:
            saved_manifest.unlink(missing_ok=True)
        if built:
            subprocess.run(('docker', 'image', 'rm', tag), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        raise
    finally:
        if base_tag_created:
            subprocess.run(('docker', 'image', 'rm', base_tag), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--manifest', required=True)
    parser.add_argument('--archive', required=True)
    parser.add_argument('--releases', required=True)
    parser.add_argument('--token', required=True)
    args = parser.parse_args()
    try:
        image = build(args.manifest, args.archive, args.releases, args.token)
    except (ManifestError, OSError, ValueError, tarfile.TarError) as exc:
        print(f'Candidate build refused: {exc}', file=sys.stderr)
        return 1
    print(f'Candidate image: {image}')
    return 0


if __name__ == '__main__':
    sys.exit(main())
