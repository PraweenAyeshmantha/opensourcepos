#!/usr/bin/env python3
"""Fingerprint copied upload names, file types, permissions and contents."""

import hashlib
import os
import pathlib
import stat
import sys


def fingerprint(root):
    root = pathlib.Path(root)
    if not root.is_dir() or root.is_symlink():
        raise ValueError('Invalid uploads directory')
    digest = hashlib.sha256()
    for directory, directories, files in os.walk(root, followlinks=False):
        for name in sorted(directories + files):
            path = pathlib.Path(directory) / name
            relative = path.relative_to(root).as_posix().encode('utf-8')
            info = path.lstat()
            if stat.S_ISDIR(info.st_mode):
                kind = b'd'
            elif stat.S_ISREG(info.st_mode):
                kind = b'f'
            else:
                raise ValueError('Unsupported upload entry')
            digest.update(kind + b'\0' + str(len(relative)).encode('ascii') + b':' + relative + b'\0')
            digest.update(oct(stat.S_IMODE(info.st_mode)).encode('ascii') + b'\0')
            if kind == b'f':
                digest.update(str(info.st_size).encode('ascii') + b'\0')
                with path.open('rb') as stream:
                    while chunk := stream.read(1024 * 1024):
                        digest.update(chunk)
        directories.sort()
    return digest.hexdigest()


if __name__ == '__main__':
    try:
        if len(sys.argv) != 2:
            raise ValueError('Supply one uploads directory')
        print(fingerprint(sys.argv[1]))
    except (OSError, UnicodeError, ValueError) as exc:
        print(f'Uploads fingerprint failed: {exc}', file=sys.stderr)
        sys.exit(1)
