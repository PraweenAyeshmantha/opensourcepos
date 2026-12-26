<?php

declare(strict_types=1);

namespace Tests\Config;

use CodeIgniter\Session\Handlers\DatabaseHandler;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\Session;

/**
 * @internal
 */
final class SessionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = bin2hex(random_bytes(20));
    }

    protected function tearDown(): void
    {
        Database::connect()->table('sessions')->where('id', config(Session::class)->cookieName . ':' . $this->id)->delete();
        parent::tearDown();
    }

    public function testSessionSurvivesAChangeOfInternetAddress(): void
    {
        $config = new Session();
        $this->assertSame(DatabaseHandler::class, $config->driver);

        $ipv6 = new DatabaseHandler($config, '2001:db8::10');
        $ipv6->open('', $config->cookieName);
        $ipv6->read($this->id);
        $this->assertTrue($ipv6->write($this->id, 'person_id|i:1;'));
        $ipv6->close();

        $ipv4 = new DatabaseHandler($config, '203.0.113.10');
        $ipv4->open('', $config->cookieName);
        $this->assertTrue($ipv4->validateId($this->id));
        $this->assertSame('person_id|i:1;', $ipv4->read($this->id));
        $this->assertTrue($ipv4->write($this->id, 'person_id|i:2;'));
        $this->assertSame('person_id|i:2;', $ipv4->read($this->id));
        $ipv4->close();
    }

    public function testRenewingTheSessionIdKeepsTheOldSession(): void
    {
        $this->assertFalse((new Session())->regenerateDestroy);
    }
}
