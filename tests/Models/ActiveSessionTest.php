<?php

namespace Tests\Models;

use App\Models\ActiveSession;
use App\Models\Employee;
use CodeIgniter\Database\Config;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

class ActiveSessionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $seedOnce = true;
    protected $refresh = false;
    protected $namespace = null;
    private static bool $doneBootstrap = false;

    protected function setUp(): void
    {
        if (!self::$doneBootstrap) {
            Config::seeder($this->DBGroup)->call('App\Database\Seeds\TestDatabaseBootstrapSeeder');
            Config::connect($this->DBGroup)->close();
            self::$doneBootstrap = true;
        }
        parent::setUp();
        session()->remove(['active_session_token', 'active_session_updated']);
        $this->db->table('active_sessions')->truncate();
    }

    public function testTouchSession_RegistersAndReusesSession(): void
    {
        $sessions = model(ActiveSession::class);
        $sessions->touchSession(1);
        $token = session()->get('active_session_token');
        $sessions->touchSession(1);
        $this->assertSame($token, session()->get('active_session_token'));
        $this->assertSame(1, $this->db->table('active_sessions')->countAllResults());
        $sessions->endSession();
        $this->assertSame(0, $this->db->table('active_sessions')->countAllResults());
    }

    public function testTouchSession_RecordsSeparateSessions(): void
    {
        $sessions = model(ActiveSession::class);
        $sessions->touchSession(1);
        session()->remove(['active_session_token', 'active_session_updated']);
        $sessions->touchSession(1);
        $this->assertSame(2, $this->db->table('active_sessions')->countAllResults());
    }

    public function testCanViewActiveUsers_RequiresGrant(): void
    {
        $employee = model(Employee::class);
        $this->db->table('active_user_grants')->where('person_id', 1)->delete();
        $this->assertFalse($employee->canViewActiveUsers(1));
        $this->db->table('active_user_grants')->insert(['person_id' => 1]);
        $this->assertTrue($employee->canViewActiveUsers(1));
    }
}
