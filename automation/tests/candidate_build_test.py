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

    def build_candidate(self, layers, flatten=None):
        content = b'<?php\n'
        digest = hashlib.sha1(b'blob ' + str(len(content)).encode() + b'\0' + content).hexdigest()
        manifest = {'base_commit': 'a' * 40, 'source_commit': 'b' * 40, 'changes': [
            {'path': 'app/Database/Migrations/20261207000000_Create.php', 'old': None, 'new': digest, 'kind': 'migration'}]}
        base_image = 'sha256:' + 'c' * 64
        candidate = 'sha256:' + 'd' * 64
        container = 'e' * 64
        dockerfiles = []

        def fake_run(*args, **kwargs):
            if args[:3] == ('docker', 'inspect', '-f'):
                if args[-2] == '{{json .Mounts}}':
                    return b'[]'
                return (container if args[-1] == 'stable-test-ospos' else base_image).encode()
            if args[:4] == ('docker', 'image', 'inspect', '-f'):
                if args[-2] == '{{.Architecture}}':
                    return b'arm64'
                if args[-2] == '{{len .RootFS.Layers}}':
                    return str(layers).encode()
                return base_image.encode() if ':migration-base-' in args[-1] else candidate.encode()
            if args[:2] == ('docker', 'build'):
                dockerfiles.append((pathlib.Path(args[-1]) / 'Dockerfile').read_text(encoding='utf-8'))
            return b''

        with patch('candidate_build.check_file'), patch('candidate_build.subprocess.run') as process, \
                patch('candidate_build.run', side_effect=fake_run), patch('candidate_build.flatten', flatten or unittest.mock.Mock()) as flattened:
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
        return record, dockerfiles, flattened

    def test_build_records_migration_candidate(self):
        record, dockerfiles, flattened = self.build_candidate(layers=12)
        self.assertIn('migration_required=true\n', record)
        self.assertIn('base_flattened=false\n', record)
        self.assertTrue(dockerfiles[0].startswith('FROM ospos-toolkit:migration-base-'))
        flattened.assert_not_called()

    def test_build_flattens_deep_baseline_before_overlay(self):
        record, dockerfiles, flattened = self.build_candidate(layers=489)
        self.assertIn('base_flattened=true\n', record)
        flattened.assert_called_once()
        self.assertEqual(flattened.call_args.args[1], 'ospos-toolkit:flat-base-' + 'f' * 32)
        self.assertTrue(dockerfiles[0].startswith('FROM ospos-toolkit:flat-base-'))

    def test_build_refuses_when_flattening_fails(self):
        failing = unittest.mock.Mock(side_effect=candidate_build.ManifestError('Flattened image filesystem differs from the baseline'))
        with self.assertRaises(candidate_build.ManifestError):
            self.build_candidate(layers=489, flatten=failing)

    def test_run_reports_command_error_detail(self):
        with patch('candidate_build.subprocess.run') as process:
            process.return_value = unittest.mock.Mock(returncode=1, stdout=b'', stderr=b'step 1\nERROR: mount options is too long\n')
            with self.assertRaisesRegex(candidate_build.ManifestError, r'docker build: step 1 \| ERROR: mount options is too long'):
                candidate_build.run('docker', 'build', '.')

    def flatten_with(self, digests, loaded_config=None, cleanup_returncode=0):
        source = {'config': {'Env': ['A=1'], 'StopSignal': 'SIGWINCH'}, 'os': 'linux', 'architecture': 'arm64', 'variant': '', 'created': '2026-12-08T07:16:49+05:30'}
        loaded = dict(source, config=loaded_config or source['config'], created='2026-12-08T01:46:49Z')
        export = unittest.mock.Mock()
        export.stdout = io.BytesIO(b'layer-bytes')
        export.stderr = io.BytesIO(b'')
        export.wait.return_value = 0
        with tempfile.TemporaryDirectory() as name, \
                patch('candidate_build.run', return_value=b'f' * 64), \
                patch('candidate_build.subprocess.Popen', return_value=export), \
                patch('candidate_build.subprocess.run', return_value=unittest.mock.Mock(returncode=0, stderr=b'')) as process, \
                patch('candidate_build.image_identity', side_effect=[source, loaded]), \
                patch('candidate_build.layer_count', return_value=1), \
                patch('candidate_build.filesystem_digest', side_effect=digests):
            process.side_effect = lambda args, **kwargs: unittest.mock.Mock(returncode=cleanup_returncode if args[:2] == ('docker', 'rm') else 0, stderr=b'')
            candidate_build.flatten('base', 'flat', name)
            self.assertEqual([], list(pathlib.Path(name).iterdir()))
            return process

    def test_flatten_accepts_identical_filesystem_and_config(self):
        process = self.flatten_with(['x', 'x'])
        self.assertIn(('docker', 'load', '--quiet'), [call.args[0] for call in process.call_args_list])
        self.assertIn(('docker', 'rm', '-fv', 'f' * 64), [call.args[0] for call in process.call_args_list])

    def test_flatten_rejects_changed_filesystem(self):
        with self.assertRaisesRegex(candidate_build.ManifestError, 'filesystem differs'):
            self.flatten_with(['x', 'y'])

    def test_flatten_rejects_changed_configuration(self):
        with self.assertRaisesRegex(candidate_build.ManifestError, 'configuration differs'):
            self.flatten_with(['x', 'x'], loaded_config={'Env': ['A=2'], 'StopSignal': 'SIGWINCH'})

    def test_flatten_reports_container_cleanup_failure(self):
        with self.assertRaisesRegex(candidate_build.ManifestError, 'temporary flattening container'):
            self.flatten_with(['x', 'x'], cleanup_returncode=1)


if __name__ == '__main__':
    unittest.main()
