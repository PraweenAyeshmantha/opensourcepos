<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;
use Config\Database;
use RuntimeException;

class TestDatabaseBootstrapSeeder extends Seeder
{
    public static function reset(): void
    {
        if (ENVIRONMENT !== 'testing') {
            throw new RuntimeException('TestDatabaseBootstrapSeeder can only run in the testing environment.');
        }

        $config = config('Database');
        $group  = $config->tests;
        $dbName = $group['database'];

        if ($dbName === '' || !str_contains(strtolower($dbName), 'test')) {
            throw new RuntimeException("Refusing to reset non-test database: {$dbName}");
        }

        $shared = Database::connect('tests');

        while ($shared->transDepth > 0) {
            if (!$shared->transRollback()) {
                throw new RuntimeException('Could not close the test database transaction before resetting the schema.');
            }
        }
        $shared->resetTransStatus();
        $shared->close();

        $serverConn = Database::connect([
            'hostname' => $group['hostname'],
            'username' => $group['username'],
            'password' => $group['password'],
            'DBDriver' => $group['DBDriver'],
            'database' => null,
            'charset'  => $group['charset'] ?? 'utf8mb4',
            'DBCollat' => $group['DBCollat'] ?? 'utf8mb4_general_ci',
        ], false);

        $serverConn->query("DROP DATABASE IF EXISTS `{$dbName}`");
        $serverConn->query("CREATE DATABASE IF NOT EXISTS `{$dbName}`");
        $serverConn->close();

        $shared->resetDataCache();
    }

    public function run(): void
    {
        self::reset();
    }
}
