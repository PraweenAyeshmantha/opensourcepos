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

    def test_blob_hash_keeps_binary_bytes(self):
        data = b'\x89PNG\r\n\x1a\n'
        self.assertEqual(hashlib.sha1(b'blob 8\0' + data).hexdigest(), candidate_build.blob_hash(data, True))

    @patch('candidate_build.run')
    def test_check_candidate_compares_images_byte_for_byte(self, run):
        data = b'\x89PNG\r\n\x1a\n'
        run.return_value = data
        candidate_build.check_candidate('candidate', [{'path': 'public/images/a.png', 'new': hashlib.sha1(b'blob 8\0' + data).hexdigest(), 'kind': 'image'}])
        with self.assertRaises(candidate_build.ManifestError):
            candidate_build.check_candidate('candidate', [{'path': 'public/images/a.png', 'new': candidate_build.blob_hash(data), 'kind': 'image'}])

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

    def test_apply_script_installs_files_without_touching_existing_directories(self):
        script = candidate_build.apply_script([
            {'path': 'app/Views/new dir/a.php', 'old': None, 'new': '1' * 40, 'kind': 'file'},
            {'path': 'app/Views/new dir/b.php', 'old': None, 'new': '2' * 40, 'kind': 'file'},
            {'path': 'public/js/old.js', 'old': '3' * 40, 'new': None, 'kind': 'file'}])
        lines = script.splitlines()
        self.assertEqual('set -eu', lines[0])
        self.assertEqual(1, lines.count("[ -d '/app/app/Views/new dir' ] || { mkdir -- '/app/app/Views/new dir' && chown root:www-data '/app/app/Views/new dir' && chmod 755 '/app/app/Views/new dir'; }"))
        self.assertIn("cp -- '/tmp/candidate-context/overlay/app/Views/new dir/a.php' '/app/app/Views/new dir/a.php'", lines)
        self.assertIn("chown root:www-data '/app/app/Views/new dir/b.php'", lines)
        self.assertIn("chmod 644 '/app/app/Views/new dir/b.php'", lines)
        self.assertIn('rm -f -- /app/public/js/old.js', lines)
        self.assertFalse(any(line.startswith(('chown', 'chmod')) and line.endswith(("/app/app'", ' /app/app')) for line in lines))

    def run_build(self, layers=(326, 327), candidate_content=None):
        content = b'<?php\n'
        digest = hashlib.sha1(b'blob ' + str(len(content)).encode() + b'\0' + content).hexdigest()
        manifest = {'base_commit': 'a' * 40, 'source_commit': 'b' * 40, 'changes': [
            {'path': 'app/Database/Migrations/20261207000000_Create.php', 'old': None, 'new': digest, 'kind': 'migration'}]}
        base_image = 'sha256:' + 'c' * 64
        candidate = 'sha256:' + 'd' * 64
        container = 'e' * 64
        seen = {}

        def fake_run(*args, **kwargs):
            if args[:3] == ('docker', 'inspect', '-f'):
                if args[-2] == '{{json .Mounts}}':
                    return b'[]'
                return (container if args[-1] == 'stable-test-ospos' else base_image).encode()
            if args[:4] == ('docker', 'image', 'inspect', '-f'):
                if args[-2] == '{{.Architecture}}':
                    return b'arm64'
                if args[-2] == '{{.Config.User}}':
                    return b'www-data'
                if args[-2] == '{{len .RootFS.Layers}}':
                    return str(layers[0] if args[-1] == base_image else layers[1]).encode()
                return base_image.encode() if ':migration-base-' in args[-1] else candidate.encode()
            if args[:2] == ('docker', 'diff'):
                return b''
            if args[:2] == ('docker', 'build'):
                context = pathlib.Path(args[-1])
                seen['dockerfile'] = (context / 'Dockerfile').read_text()
                seen['script'] = (context / 'apply.sh').read_text()
                seen['overlay'] = (context / 'overlay' / manifest['changes'][0]['path']).read_bytes()
                return b''
            if args[:2] == ('docker', 'run') and 'cat' in args:
                return content if candidate_content is None else candidate_content
            return b''

        with patch('candidate_build.run', side_effect=fake_run), \
                patch('candidate_build.subprocess.run') as process, \
                patch('candidate_build.check_file') as check_file, \
                tempfile.TemporaryDirectory() as name:
            process.return_value.returncode = 1
            root = pathlib.Path(name)
            manifest_file = root / 'manifest.json'
            manifest_file.write_text(json.dumps(manifest), encoding='utf-8')
            archive = root / 'candidate.tar'
            with tarfile.open(archive, 'w') as tar:
                info = tarfile.TarInfo(manifest['changes'][0]['path'])
                info.size = len(content)
                tar.addfile(info, io.BytesIO(content))
            try:
                result = candidate_build.build(manifest_file, archive, root / 'releases', 'f' * 32)
            finally:
                record_path = root / 'releases' / (('f' * 32) + '.record')
                seen['record'] = record_path.read_text() if record_path.exists() else None
            check_file.assert_called_once()
            return result, candidate, seen, content

    def test_build_records_migration_candidate_in_one_layer(self):
        result, candidate, seen, content = self.run_build()
        self.assertEqual(candidate, result)
        self.assertIn('migration_required=true\n', seen['record'])
        self.assertEqual(content, seen['overlay'])
        dockerfile = seen['dockerfile'].splitlines()
        self.assertEqual('USER root', dockerfile[1])
        self.assertEqual('RUN --mount=type=bind,target=/tmp/candidate-context ["/bin/sh", "/tmp/candidate-context/apply.sh"]', dockerfile[2])
        self.assertEqual('USER www-data', dockerfile[3])
        self.assertEqual(4, len(dockerfile))
        self.assertNotIn('COPY', seen['dockerfile'])

    def test_build_refuses_candidate_with_more_than_one_new_layer(self):
        with self.assertRaisesRegex(candidate_build.ManifestError, 'exactly one layer'):
            self.run_build(layers=(326, 328))

    def test_build_refuses_candidate_whose_file_differs(self):
        with self.assertRaisesRegex(candidate_build.ManifestError, 'differs from the manifest'):
            self.run_build(candidate_content=b'other')

    @patch('candidate_build.subprocess.run')
    def test_run_reports_last_error_line(self, process):
        process.return_value = unittest.mock.Mock(returncode=1, stdout=b'', stderr=b'step 1\nERROR: mount options is too long\n')
        with self.assertRaisesRegex(candidate_build.ManifestError, 'docker build: ERROR: mount options is too long'):
            candidate_build.run('docker', 'build', '.')

if __name__ == '__main__':
    unittest.main()
