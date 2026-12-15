import importlib.util
import io
import pathlib
import subprocess
import tarfile
import tempfile
import unittest


spec = importlib.util.spec_from_file_location('release_manifest', pathlib.Path(__file__).parents[1] / 'release_manifest.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class ReleaseManifestTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.repo = pathlib.Path(self.temp.name)
        self.git('init', '-q')
        self.git('config', 'user.name', 'Fixture')
        self.git('config', 'user.email', 'fixture@example.invalid')
        self.write('app/Controllers/Example.php', '<?php echo 1;\n')
        self.git('add', '.')
        self.git('commit', '-qm', 'base')
        self.base = self.git('rev-parse', 'HEAD').strip()

    def tearDown(self):
        self.temp.cleanup()

    def git(self, *args):
        return subprocess.check_output(['git', '-C', str(self.repo), *args], text=True)

    def write(self, name, content):
        path = self.repo / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content, encoding='utf-8')

    def commit(self):
        self.git('add', '-A')
        self.git('commit', '-qm', 'change')
        return self.git('rev-parse', 'HEAD').strip()

    def test_manifest_includes_new_migration_asset_and_deleted_file(self):
        (self.repo / 'app/Controllers/Example.php').unlink()
        self.write('app/Database/Migrations/20261207000000_Create.php', '<?php\n')
        self.write('public/js/example.js', 'const ready = true;\n')
        manifest = module.create_manifest(str(self.repo), self.base, self.commit())
        changes = {change['path']: change for change in manifest['changes']}
        self.assertEqual('migration', changes['app/Database/Migrations/20261207000000_Create.php']['kind'])
        self.assertIsNone(changes['public/js/example.js']['old'])
        self.assertIsNone(changes['app/Controllers/Example.php']['new'])

    def test_manifest_includes_binary_image(self):
        path = self.repo / 'public/images/greeting.png'
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(b'\x89PNG\r\n\x1a\n\x00')
        manifest = module.create_manifest(str(self.repo), self.base, self.commit())
        self.assertEqual('image', manifest['changes'][0]['kind'])

    def test_manifest_rejects_svg_image(self):
        self.write('public/images/greeting.svg', '<svg></svg>\n')
        with self.assertRaises(module.ManifestError):
            module.create_manifest(str(self.repo), self.base, self.commit())

    def test_manifest_rejects_dependency_changes(self):
        self.write('composer.lock', '{}')
        with self.assertRaises(module.ManifestError):
            module.create_manifest(str(self.repo), self.base, self.commit())

    def test_manifest_rejects_private_runtime_file(self):
        self.write('app/.env', 'fixture')
        with self.assertRaises(module.ManifestError):
            module.create_manifest(str(self.repo), self.base, self.commit())

    def test_verify_archive_accepts_exact_git_archive(self):
        self.write('public/js/example.js', 'const ready = true;\n')
        source = self.commit()
        manifest = module.create_manifest(str(self.repo), self.base, source)
        archive = self.repo / 'release.tar'
        with archive.open('wb') as output:
            subprocess.run(['git', '-C', str(self.repo), 'archive', '--format=tar', source, '--', 'public/js/example.js'], stdout=output, check=True)
        module.verify_archive(manifest, archive)

    def test_verify_archive_rejects_extra_file(self):
        self.write('public/js/example.js', 'const ready = true;\n')
        source = self.commit()
        manifest = module.create_manifest(str(self.repo), self.base, source)
        archive = self.repo / 'release.tar'
        with tarfile.open(archive, 'w') as tar:
            payload = b'unexpected'
            info = tarfile.TarInfo('../escape')
            info.size = len(payload)
            tar.addfile(info, io.BytesIO(payload))
        with self.assertRaises(module.ManifestError):
            module.verify_archive(manifest, archive)

    def test_validate_manifest_rejects_unsafe_and_duplicate_paths(self):
        self.write('public/js/example.js', 'const ready = true;\n')
        manifest = module.create_manifest(str(self.repo), self.base, self.commit())
        duplicate = dict(manifest, changes=manifest['changes'] * 2)
        with self.assertRaises(module.ManifestError):
            module.validate_manifest(duplicate)
        entry = dict(manifest['changes'][0], path='public/js/../escape.js')
        with self.assertRaises(module.ManifestError):
            module.validate_manifest(dict(manifest, changes=[entry]))

    def test_validate_manifest_rejects_forged_kind(self):
        self.write('public/js/example.js', 'const ready = true;\n')
        manifest = module.create_manifest(str(self.repo), self.base, self.commit())
        entry = dict(manifest['changes'][0], kind='migration')
        with self.assertRaises(module.ManifestError):
            module.validate_manifest(dict(manifest, changes=[entry]))


if __name__ == '__main__':
    unittest.main()
