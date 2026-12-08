#!/usr/bin/env python3
"""Build a candidate overlay from a validated, complete release manifest."""

import argparse
import hashlib
import io
import json
import os
import pathlib
import re
import subprocess
import sys
import tarfile
import tempfile

from release_manifest import ManifestError, validate_manifest, verify_archive


# BuildKit cannot mount much more than ~488 layers ("mount options is too long"), and every release adds a layer per file.
FLATTEN_LAYER_THRESHOLD = 100
DIGEST_PRUNE = ('/proc', '/sys', '/dev', '/etc/hostname', '/etc/hosts', '/etc/resolv.conf', '/.dockerenv')


def command_error(args, stderr):
    lines = [line.strip() for line in stderr.decode('utf-8', 'replace').splitlines() if line.strip()]
    detail = ' | '.join(lines[-3:])[-600:]
    return f'Command failed: {args[0]} {args[1]}' + (f': {detail}' if detail else '')


def run(*args, input_bytes=None):
    result = subprocess.run(args, input=input_bytes, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)
    if result.returncode:
        raise ManifestError(command_error(args, result.stderr))
    return result.stdout


def layer_count(image):
    value = run('docker', 'image', 'inspect', '-f', '{{len .RootFS.Layers}}', image).decode().strip()
    if not value.isdigit():
        raise ManifestError('Cannot count image layers')
    return int(value)


def filesystem_digest(image):
    prune = ' -o '.join(f'-path {path}' for path in DIGEST_PRUNE)
    walk = f'find / -xdev \\( {prune} \\) -prune -o'
    # A directory's size reflects its block allocation history, not its contents, so it is left out.
    script = (f'set -eu; {walk} -type d -printf "%p\\t%y\\t%m\\t%U\\t%G\\n" -o -printf "%p\\t%y\\t%m\\t%U\\t%G\\t%s\\t%l\\n" | LC_ALL=C sort | sha256sum; '
              f'{walk} -type f -print0 | LC_ALL=C sort -z | xargs -0 -r sha256sum | sha256sum')
    output = run('docker', 'run', '--rm', '--network', 'none', '--user', '0:0', '--entrypoint', 'sh', image, '-c', script).decode().split()
    if len(output) != 4 or not all(re.fullmatch(r'[0-9a-f]{64}', value) for value in output[0::2]):
        raise ManifestError('Cannot fingerprint image filesystem')
    return output[0] + output[2]


def image_identity(image):
    data = json.loads(run('docker', 'image', 'inspect', '-f', '{{json .}}', image))
    return {'config': data.get('Config'), 'os': data.get('Os'), 'architecture': data.get('Architecture'), 'variant': data.get('Variant', ''), 'created': data.get('Created')}


def flatten(image, tag, workdir):
    """Re-create image as one layer with its exact runtime configuration, then prove the filesystem is unchanged."""
    source = image_identity(image)
    container = run('docker', 'create', '--network', 'none', '--entrypoint', 'true', image).decode().strip()
    layer = pathlib.Path(workdir) / 'layer.tar'
    try:
        digest = hashlib.sha256()
        with layer.open('wb') as output:
            export = subprocess.Popen(('docker', 'export', container), stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            while chunk := export.stdout.read(1024 * 1024):
                digest.update(chunk)
                output.write(chunk)
            stderr = export.stderr.read()
            if export.wait():
                raise ManifestError(command_error(('docker', 'export'), stderr))
    finally:
        cleanup = subprocess.run(('docker', 'rm', '-fv', container), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, check=False)
        if cleanup.returncode:
            raise ManifestError('Could not remove the temporary flattening container and its anonymous volumes')
    diff_id = 'sha256:' + digest.hexdigest()
    config = {'architecture': source['architecture'], 'os': source['os'], 'config': source['config'], 'created': source['created'],
              'rootfs': {'type': 'layers', 'diff_ids': [diff_id]},
              'history': [{'created_by': f'ospos-toolkit flatten of {image}'}]}
    if source['variant']:
        config['variant'] = source['variant']
    config_bytes = json.dumps(config, sort_keys=True, separators=(',', ':')).encode('utf-8')
    config_name = hashlib.sha256(config_bytes).hexdigest() + '.json'
    manifest_bytes = json.dumps([{'Config': config_name, 'RepoTags': [tag], 'Layers': ['layer/layer.tar']}]).encode('utf-8')
    archive = pathlib.Path(workdir) / 'image.tar'
    with tarfile.open(archive, 'w') as tar:
        for name, data in ((config_name, config_bytes), ('manifest.json', manifest_bytes)):
            info = tarfile.TarInfo(name)
            info.size = len(data)
            info.mode = 0o600
            tar.addfile(info, io.BytesIO(data))
        tar.add(layer, arcname='layer/layer.tar')
    layer.unlink()
    with archive.open('rb') as stream:
        result = subprocess.run(('docker', 'load', '--quiet'), stdin=stream, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)
    archive.unlink()
    if result.returncode:
        raise ManifestError(command_error(('docker', 'load'), result.stderr))
    loaded = image_identity(tag)
    if {**loaded, 'created': None} != {**source, 'created': None}:
        raise ManifestError('Flattened image configuration differs from the baseline')
    if layer_count(tag) != 1:
        raise ManifestError('Flattened image is not a single layer')
    if filesystem_digest(tag) != filesystem_digest(image):
        raise ManifestError('Flattened image filesystem differs from the baseline')


def blob_hash(data):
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
        if result.returncode != 0 or blob_hash(result.stdout) != expected:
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
    flat_tag = f'ospos-toolkit:flat-base-{token}'
    for checked_tag in (tag, base_tag, flat_tag):
        if subprocess.run(('docker', 'image', 'inspect', checked_tag), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0:
            raise ManifestError('Candidate or temporary base tag already exists')
    flatten_base = layer_count(image) + len(manifest['changes']) > FLATTEN_LAYER_THRESHOLD
    built = False
    manifest_created = False
    record_created = False
    base_tag_created = False
    flat_tag_created = False
    try:
        run('docker', 'tag', image, base_tag)
        base_tag_created = True
        build_base = base_tag
        if flatten_base:
            flat_tag_created = True
            with tempfile.TemporaryDirectory(prefix='flatten-', dir=releases) as name:
                flatten(base_tag, flat_tag, name)
            build_base = flat_tag
        with tempfile.TemporaryDirectory(prefix='migration-build-', dir=releases) as name:
            scratch = pathlib.Path(name)
            with tarfile.open(archive, 'r:') as tar:
                for change in manifest['changes']:
                    if change['new'] is None:
                        continue
                    path = scratch / change['path']
                    path.parent.mkdir(parents=True, exist_ok=True)
                    with tar.extractfile(change['path']) as source, path.open('wb') as destination:
                        while chunk := source.read(1024 * 1024):
                            destination.write(chunk)
                    path.chmod(0o644)
            dockerfile = [f'FROM {build_base}']
            for change in manifest['changes']:
                path = change['path']
                if change['new'] is None:
                    dockerfile.append(f'RUN rm -f -- /app/{path}')
                else:
                    dockerfile.append(f'COPY --chown=root:www-data {path} /app/{path}')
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
        for change in manifest['changes']:
            if change['new'] is not None and change['path'].endswith('.php'):
                run('docker', 'run', '--rm', '--network', 'none', '--entrypoint', 'php', candidate, '-l', '/app/' + change['path'])
        migration = any(change['kind'] == 'migration' for change in manifest['changes'])
        manifest_bytes = json.dumps(manifest, sort_keys=True, separators=(',', ':')).encode('utf-8')
        manifest_hash = hashlib.sha256(manifest_bytes).hexdigest()
        lines = [f'image={candidate}', f'base_image={image}', f'base_commit={manifest["base_commit"]}', f'source_commit={manifest["source_commit"]}', f'tag={tag}', f'migration_required={str(migration).lower()}', f'manifest_sha256={manifest_hash}', f'base_flattened={str(flatten_base).lower()}']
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
        if flat_tag_created:
            subprocess.run(('docker', 'image', 'rm', flat_tag), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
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
