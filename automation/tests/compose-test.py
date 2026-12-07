#!/usr/bin/env python3
import json
import pathlib
import subprocess
import sys
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parent.parent
IMAGE = 'ospos-toolkit:candidate-' + 'a' * 32


class ComposeGuardTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.path = pathlib.Path(self.directory.name)
        self.addCleanup(self.directory.cleanup)

    def run_helper(self, name, *args):
        return subprocess.run([sys.executable, str(ROOT / name), *map(str, args)], capture_output=True, text=True, check=False)

    def test_image_edit_preserves_unrelated_text(self):
        source = self.path / 'source.yml'
        output = self.path / 'out.yml'
        source.write_text('services:\n  test:\n    image: old:tag # keep\n    ports: ["8080:80"]\n', encoding='utf-8')
        result = self.run_helper('compose-image.py', source, output, 'test', IMAGE)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(output.read_text(encoding='utf-8'), "services:\n  test:\n    image: '" + IMAGE + "' # keep\n    ports: [\"8080:80\"]\n")

    def test_image_edit_rejects_duplicate_image(self):
        source = self.path / 'source.yml'
        output = self.path / 'out.yml'
        source.write_text('services:\n  test:\n    image: one\n    image: two\n', encoding='utf-8')
        result = self.run_helper('compose-image.py', source, output, 'test', IMAGE)
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse(output.exists())

    def test_compare_rejects_unrelated_change(self):
        source = self.path / 'source.json'
        output = self.path / 'out.json'
        source.write_text(json.dumps({'services': {'test': {'image': 'old', 'ports': ['80:80']}}}), encoding='utf-8')
        output.write_text(json.dumps({'services': {'test': {'image': IMAGE, 'ports': ['81:80']}}}), encoding='utf-8')
        result = self.run_helper('compose-check.py', source, output, 'test', IMAGE)
        self.assertNotEqual(result.returncode, 0)

    def test_compare_accepts_only_image_change(self):
        source = self.path / 'source.json'
        output = self.path / 'out.json'
        source.write_text(json.dumps({'services': {'test': {'image': 'old', 'ports': ['80:80']}}}), encoding='utf-8')
        output.write_text(json.dumps({'services': {'test': {'image': IMAGE, 'ports': ['80:80']}}}), encoding='utf-8')
        result = self.run_helper('compose-check.py', source, output, 'test', IMAGE)
        self.assertEqual(result.returncode, 0, result.stderr)


if __name__ == '__main__':
    unittest.main()
