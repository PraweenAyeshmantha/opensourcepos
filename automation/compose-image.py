#!/usr/bin/env python3
import os
import re
import sys

import yaml
from yaml.nodes import MappingNode, ScalarNode


def unique_value(mapping, name):
    if not isinstance(mapping, MappingNode):
        raise ValueError('Expected a YAML mapping')
    matches = [value for key, value in mapping.value if isinstance(key, ScalarNode) and key.value == name]
    if len(matches) != 1:
        raise ValueError(f'Expected exactly one {name} entry')
    return matches[0]


def main():
    if len(sys.argv) != 5:
        raise ValueError('Usage: compose-image.py SOURCE DESTINATION SERVICE IMAGE')
    source, destination, service, image = sys.argv[1:]
    if not re.fullmatch(r'[a-zA-Z0-9_-]+', service):
        raise ValueError('Invalid service')
    if not re.fullmatch(r'ospos-toolkit:candidate-[a-f0-9]{32}', image):
        raise ValueError('Invalid candidate image tag')
    with open(source, encoding='utf-8', newline='') as handle:
        original = handle.read()
    root = yaml.compose(original, Loader=yaml.SafeLoader)
    service_node = unique_value(unique_value(root, 'services'), service)
    image_node = unique_value(service_node, 'image')
    if not isinstance(image_node, ScalarNode) or image_node.tag != 'tag:yaml.org,2002:str':
        raise ValueError('Image must be a scalar string')
    updated = original[:image_node.start_mark.index] + "'" + image + "'" + original[image_node.end_mark.index:]
    if updated == original:
        raise ValueError('Candidate image is already configured')
    descriptor = os.open(destination, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(descriptor, 'w', encoding='utf-8', newline='') as handle:
        handle.write(updated)


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, yaml.YAMLError) as error:
        print(f'Compose preparation failed: {error}', file=sys.stderr)
        sys.exit(1)

