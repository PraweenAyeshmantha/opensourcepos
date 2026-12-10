#!/usr/bin/env python3
import json
import re
import sys


def main():
    if len(sys.argv) != 5:
        raise ValueError('Usage: compose-check.py ORIGINAL CANDIDATE SERVICE IMAGE')
    original_path, candidate_path, service, image = sys.argv[1:]
    if not re.fullmatch(r'[a-zA-Z0-9_-]+', service):
        raise ValueError('Invalid service')
    if not re.fullmatch(r'ospos-toolkit:candidate-[a-f0-9]{32}', image):
        raise ValueError('Invalid candidate image')
    with open(original_path, encoding='utf-8') as handle:
        original = json.load(handle)
    with open(candidate_path, encoding='utf-8') as handle:
        candidate = json.load(handle)
    old_service = original['services'][service]
    new_service = candidate['services'][service]
    if not isinstance(old_service.get('image'), str) or new_service.get('image') != image:
        raise ValueError('Unexpected service image')
    if old_service['image'] == image:
        raise ValueError('Candidate image is already configured')
    new_service['image'] = old_service['image']
    if candidate != original:
        raise ValueError('Compose configuration differs beyond the target image')


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, KeyError, TypeError, json.JSONDecodeError) as error:
        print(f'Compose comparison failed: {error}', file=sys.stderr)
        sys.exit(1)
