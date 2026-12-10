import pathlib
import sys
import unittest

sys.path.insert(0, str(pathlib.Path(__file__).parents[1]))
import migration_status


class MigrationStatusTest(unittest.TestCase):
    def setUp(self):
        self.manifest = {'base_commit': 'a' * 40, 'source_commit': 'b' * 40, 'changes': [
            {'path': 'app/Database/Migrations/20261207000000_CreateAiChatUsage.php', 'old': None, 'new': 'c' * 40, 'kind': 'migration'}]}
        self.before = ('| App | 20261206000000 | CreatePromotions | development | 2026-12-06 09:27:21 | 5 |\n'
                       '| App | 20261207000000 | CreateAiChatUsage | development | --- | --- |\n')
        self.after = self.before.replace('| --- | --- |', '| 2026-12-07 20:00:00 | 6 |')

    def test_verify_after_accepts_exact_new_migration(self):
        migration_status.verify_after(self.manifest, self.before, self.after)

    def test_verify_before_rejects_unexpected_pending_migration(self):
        unexpected = self.before + '| App | 20261208000000 | Other | development | --- | --- |\n'
        with self.assertRaises(migration_status.ManifestError):
            migration_status.verify_before(self.manifest, unexpected)

    def test_verify_after_rejects_pending_migration(self):
        with self.assertRaises(migration_status.ManifestError):
            migration_status.verify_after(self.manifest, self.before, self.before)

    def test_verify_after_rejects_altered_previous_history(self):
        altered = self.after.replace('2026-12-06 09:27:21', '2026-12-05 09:27:21')
        with self.assertRaises(migration_status.ManifestError):
            migration_status.verify_after(self.manifest, self.before, altered)

    def test_fingerprint_ignores_new_migration_execution_time(self):
        later = self.after.replace('2026-12-07 20:00:00', '2026-12-08 10:00:00')
        self.assertEqual(migration_status.fingerprint(self.manifest, self.after), migration_status.fingerprint(self.manifest, later))
        self.assertNotEqual(migration_status.fingerprint(self.manifest, self.before), migration_status.fingerprint(self.manifest, later))


if __name__ == '__main__':
    unittest.main()
