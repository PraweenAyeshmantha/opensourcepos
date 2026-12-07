import pathlib
import hashlib
import io
import json
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch


sys.path.insert(0, str(pathlib.Path(__file__).parents[1]))
import candidate_build


class CandidateBuildTest(unittest.TestCase):
    def test_blob_hash_normalizes_windows_line_endings(self):
        self.assertEqual(candidate_build.blob_hash(b'one\r\ntwo\r\n'), candidate_build.blob_hash(b'one\ntwo\n'))

    @patch('candidate_build.subprocess.run')
    def test_check_file_rejects_uninspectable_new_path(self, run):
        run.side_effect = [unittest.mock.Mock(returncode=0), unittest.mock.Mock(returncode=0), unittest.mock.Mock(returncode=1)]
        with self.assertRaises(candidate_build.ManifestError):
            candidate_build.check_file('image', 'container', {'path': 'public/js/new.js', 'old': None})

    @patch('candidate_build.subprocess.run')
    def test_check_file_rejects_linked_baseline_path(self, run):
        run.return_value.returncode = 1
        with self.assertRaises(candidate_build.ManifestError):
            candidate_build.check_file('image', 'container', {'path': 'app/Test.php', 'old': '0' * 40})

    @patch('candidate_build.subprocess.run')
    def test_check_file_rejects_changed_baseline_contents(self, run):
        run.side_effect = [unittest.mock.Mock(returncode=0), unittest.mock.Mock(returncode=0), unittest.mock.Mock(returncode=0, stdout=b'different')]
        with self.assertRaises(candidate_build.ManifestError):
            candidate_build.check_file('image', 'container', {'path': 'app/Test.php', 'old': '0' * 40})

    @patch('candidate_build.check_file')
    @patch('candidate_build.subprocess.run')
    @patch('candidate_build.run')
    def test_build_records_migration_candidate(self, run, process, check_file):
        content = b'<?php\n'
        digest = hashlib.sha1(b'blob ' + str(len(content)).encode() + b'\0' + content).hexdigest()
        manifest = {'base_commit': 'a' * 40, 'source_commit': 'b' * 40, 'changes': [
            {'path': 'app/Database/Migrations/20261207000000_Create.php', 'old': None, 'new': digest, 'kind': 'migration'}]}
        base_image = 'sha256:' + 'c' * 64
        candidate = 'sha256:' + 'd' * 64
        container = 'e' * 64

        def fake_run(*args, **kwargs):
            if args[:3] == ('docker', 'inspect', '-f'):
                if args[-2] == '{{json .Mounts}}':
                    return b'[]'
                return (container if args[-1] == 'stable-test-ospos' else base_image).encode()
            if args[:4] == ('docker', 'image', 'inspect', '-f'):
                if args[-2] == '{{.Architecture}}':
                    return b'arm64'
                return base_image.encode() if ':migration-base-' in args[-1] else candidate.encode()
            if args[:2] == ('docker', 'diff'):
                return b''
            return b''

        run.side_effect = fake_run
        process.return_value.returncode = 1
        with tempfile.TemporaryDirectory() as name:
            root = pathlib.Path(name)
            manifest_file = root / 'manifest.json'
            manifest_file.write_text(json.dumps(manifest), encoding='utf-8')
            archive = root / 'candidate.tar'
            with tarfile.open(archive, 'w') as tar:
                info = tarfile.TarInfo(manifest['changes'][0]['path'])
                info.size = len(content)
                tar.addfile(info, io.BytesIO(content))
            result = candidate_build.build(manifest_file, archive, root / 'releases', 'f' * 32)
            self.assertEqual(candidate, result)
            record = (root / 'releases' / (('f' * 32) + '.record')).read_text()
            self.assertIn('migration_required=true\n', record)
            check_file.assert_called_once()


if __name__ == '__main__':
    unittest.main()
