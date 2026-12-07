import pathlib
import sys
import tempfile
import unittest

sys.path.insert(0, str(pathlib.Path(__file__).parents[1]))
import uploads_fingerprint


class UploadsFingerprintTest(unittest.TestCase):
    def test_fingerprint_changes_when_file_content_changes(self):
        with tempfile.TemporaryDirectory() as directory:
            path = pathlib.Path(directory) / 'receipt.txt'
            path.write_text('before', encoding='utf-8')
            before = uploads_fingerprint.fingerprint(directory)
            path.write_text('after', encoding='utf-8')
            self.assertNotEqual(before, uploads_fingerprint.fingerprint(directory))

    def test_fingerprint_rejects_symbolic_links(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            (root / 'target').write_text('value', encoding='utf-8')
            (root / 'link').symlink_to(root / 'target')
            with self.assertRaises(ValueError):
                uploads_fingerprint.fingerprint(directory)


if __name__ == '__main__':
    unittest.main()
