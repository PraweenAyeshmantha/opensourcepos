<?php

namespace Tests\Database\Seeds;

use App\Database\Seeds\TestDatabaseBootstrapSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

class TestDatabaseBootstrapSeederTest extends CIUnitTestCase
{
    public function testReset_ReleasesSharedConnectionBeforeDroppingSchema(): void
    {
        $db = Database::connect('tests');
        $db->query('CREATE TABLE IF NOT EXISTS bootstrap_reset_probe (id INT PRIMARY KEY) ENGINE=InnoDB');
        $db->transBegin();
        $db->query('SELECT * FROM bootstrap_reset_probe')->getResult();

        TestDatabaseBootstrapSeeder::reset();

        $this->assertFalse($db->tableExists('bootstrap_reset_probe'));
        $this->assertSame(0, $db->transDepth);
        $db->close();
    }
}
