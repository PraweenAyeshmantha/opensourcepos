<?php

namespace Tests\Controllers;

use CodeIgniter\Database\Config;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use App\Models\Appconfig;
use App\Models\Employee;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\PurchaseOrderFixtureTrait;

/**
 * Test suite for Home controller password validation
 *
 * Tests the critical fix for password minimum length validation bypass
 * Issue: Code was checking hashed password length (always 60 chars) instead of actual password
 * Fix: Validate raw password length BEFORE hashing
 */
class HomeTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use EmployeeFixtureTrait;
    use PurchaseOrderFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private static bool $doneBootstrap = false;

    protected function setUp(): void
    {
        if (self::$doneBootstrap === false) {
            Config::seeder($this->DBGroup)->call('App\Database\Seeds\TestDatabaseBootstrapSeeder');
            Config::connect($this->DBGroup)->close();

            self::$doneBootstrap = true;
        }

        parent::setUp();
    }

    public function testGetActiveUsers_RequiresGrantWithoutEmployeeManagement(): void
    {
        $personId = $this->createEmployee(
            first_name: 'Active', last_name: 'Viewer',
            email: uniqid('viewer') . '@test.com', username: uniqid('viewer'),
            phone_number: '555-1234', grants: [['permission_id' => 'home', 'menu_group' => 'home']]
        );
        $this->withSession(['person_id' => $personId, 'menu_group' => 'home']);
        $this->get('/home/activeUsers')->assertRedirect();
        $this->db->table('active_user_grants')->insert(['person_id' => $personId]);
        $this->withSession(['person_id' => $personId, 'menu_group' => 'home']);
        $this->get('/home/activeUsers')->assertOK();
    }

    /**
     * Test password validation rejects passwords shorter than 8 characters
     *
     * @return void
     */
    public function testPasswordMinLength_Rejects7Characters(): void
    {
        $this->resetSession();

        // Attempt to change password to 7 characters
        $response = $this->post('/home/save', [
            'employee_id' => 1,
            'username' => 'admin',
            'current_password' => 'pointofsale',
            'password' => '1234567' // 7 characters
        ]);

        // Assert failure response
        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success'], 'Password with 7 chars should be rejected');
        $this->assertEquals(-1, $result['id']);

        // Verify password was not changed
        $employee = model(Employee::class);
        $admin = $employee->get_info(1);
        $this->assertTrue(password_verify('pointofsale', $admin->password),
            'Password should not have been changed');
    }

    /**
     * Test password validation accepts passwords with exactly 8 characters
     *
     * @return void
     */
    public function testPasswordMinLength_Accepts8Characters(): void
    {
        $this->resetSession();

        // Change password to exactly 8 characters
        $response = $this->post('/home/save', [
            'employee_id' => 1,
            'username' => 'admin',
            'current_password' => 'pointofsale',
            'password' => 'pa$$w0rd' // Exactly 8 characters including special chars
        ]);

        // Assert success response
        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success'], 'Password with 8 chars should be accepted');
        $this->assertEquals(1, $result['id']);

        // Verify password was changed
        $employee = model(Employee::class);
        $admin = $employee->get_info(1);
        $this->assertTrue(password_verify('pa$$w0rd', $admin->password),
            'Password with 8 chars should be accepted');

        // Restore original password
        $employee->change_password([
            'username' => 'admin',
            'password' => password_hash('pointofsale', PASSWORD_DEFAULT),
            'hash_version' => 2
        ], 1);
    }

    /**
     * Test password validation rejects empty password
     *
     * @return void
     */
    public function testPasswordMinLength_RejectsEmptyString(): void
    {
        $this->resetSession();

        // Attempt to set empty password
        $response = $this->post('/home/save', [
            'employee_id' => 1,
            'username' => 'admin',
            'current_password' => 'pointofsale',
            'password' => '' // Empty string
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success'], 'Empty password should be rejected');
        $this->assertEquals(-1, $result['id']);
    }

    /**
     * Password validation is a raw strlen() check with no whitespace
     * handling, so a password consisting entirely of spaces still counts
     * toward the length minimum.
     *
     * @return void
     */
    public function testPasswordMinLength_WhitespaceOnlyPasswordCountsTowardLength(): void
    {
        $this->resetSession();

        try {
            $response = $this->post('/home/save', [
                'employee_id' => 1,
                'username' => 'admin',
                'current_password' => 'pointofsale',
                'password' => '        ' // 8 spaces: exactly meets the byte-length minimum
            ]);

            $response->assertStatus(200);
            $result = json_decode($response->getJSON(), true);
            $this->assertTrue($result['success'], 'strlen()-based validation accepts 8 spaces as meeting the minimum length');
        } finally {
            // Restore original password
            $employee = model(Employee::class);
            $employee->change_password([
                'username' => 'admin',
                'password' => password_hash('pointofsale', PASSWORD_DEFAULT),
                'hash_version' => 2
            ], 1);
        }
    }

    /**
     * Test password validation accepts passwords with special characters
     * as long as they meet minimum length
     *
     * @return void
     */
    public function testPasswordMinLength_AcceptsSpecialCharacters(): void
    {
        $this->resetSession();

        $specialPassword = 'Str0ng!@#$'; // 11 characters with special chars

        $response = $this->post('/home/save', [
            'employee_id' => 1,
            'username' => 'admin',
            'current_password' => 'pointofsale',
            'password' => $specialPassword
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success'], 'Password with special chars should be accepted');
        $this->assertEquals(1, $result['id']);

        // Verify password works
        $employee = model(Employee::class);
        $admin = $employee->get_info(1);
        $this->assertTrue(password_verify($specialPassword, $admin->password));

        // Restore original password
        $employee->change_password([
            'username' => 'admin',
            'password' => password_hash('pointofsale', PASSWORD_DEFAULT),
            'hash_version' => 2
        ], 1);
    }

    /**
     * Regression test: Verify previous vulnerable behavior is fixed
     *
     * Before fix: 1-character passwords like "a" were accepted because
     * code checked len(hashed_password) which is always 60 for bcrypt
     * After fix: Raw password is validated before hashing
     *
     * @return void
     */
    public function testPasswordMinLength_RejectsPreviousBehavior(): void
    {
        $this->resetSession();

        // Attempt the previously vulnerable case: single character password
        $response = $this->post('/home/save', [
            'employee_id' => 1,
            'username' => 'admin',
            'current_password' => 'pointofsale',
            'password' => 'a' // Previously allowed due to bug
        ]);

        // This should now fail
        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success'], 'Single character password should be rejected (CVE fix)');
        $this->assertEquals(-1, $result['id']);

        // Verify password was NOT changed
        $employee = model(Employee::class);
        $admin = $employee->get_info(1);
        $this->assertTrue(password_verify('pointofsale', $admin->password),
            'Single character password should be rejected (CVE fix)');
    }

    public function testGetIndex_ShowsOfficeLinkForOfficeOnlyEmployee(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'grants' => [
                ['permission_id' => 'home', 'menu_group' => 'office'],
                ['permission_id' => 'office', 'menu_group' => 'office'],
                ['permission_id' => 'config', 'menu_group' => 'office']
            ]
        ]);

        $this->loginAs($employeeId);

        $response = $this->get('/home');

        $response->assertStatus(200);
        $this->assertStringContainsString('href="' . base_url('office') . '"', $response->getBody());
    }

    public function testGetIndex_HidesOfficeLinkWithoutOfficeGrant(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'grants' => [
                ['permission_id' => 'home', 'menu_group' => 'office'],
                ['permission_id' => 'config', 'menu_group' => 'office'],
            ]
        ]);

        $this->loginAs($employeeId);

        $response = $this->get('/home');

        $response->assertStatus(200);

        $this->assertStringNotContainsString(
            'href="' . base_url('office') . '"',
            $response->getBody()
        );
    }

    /**
     * Helper method to reset session
     *
     * @return void
     */
    protected function resetSession(): void
    {
        $this->withSession(['person_id' => 1]); // Admin user
    }

    /**
     * Create a non-admin employee for testing
     *
     * @param array $overrides Optional overrides for username, email, password, etc.
     * @return int The person_id of the created employee
     */
    protected function createNonAdminEmployee(array $overrides = []): int
    {
        $uniqueSuffix = uniqid();

        $personData = [
            'first_name'   => $overrides['first_name'] ?? 'NonAdmin',
            'last_name'    => $overrides['last_name'] ?? 'User',
            'email'        => $overrides['email'] ?? "nonadmin{$uniqueSuffix}@test.com",
            'phone_number' => $overrides['phone_number'] ?? '555-1234'
        ];

        $employeeData = [
            'username'      => $overrides['username'] ?? "nonadmin{$uniqueSuffix}",
            'password'      => password_hash($overrides['password'] ?? 'password123', PASSWORD_DEFAULT),
            'hash_version'  => 2,
            'language_code' => 'en',
            'language'      => 'english'
        ];

        $grantsData = $overrides['grants'] ?? [
            ['permission_id' => 'home', 'menu_group' => 'home'],
            ['permission_id' => 'customers', 'menu_group' => 'home'],
            ['permission_id' => 'sales', 'menu_group' => 'home']
        ];

        $employeeModel = model(Employee::class);
        $saved = $employeeModel->save_employee($personData, $employeeData, $grantsData, NEW_ENTRY);

        if (!$saved || empty($personData['person_id'])) {
            throw new RuntimeException('Failed to create non-admin employee for testing');
        }

        return (int) $personData['person_id'];
    }

    /**
     * Login as a specific user
     *
     * @param int $personId
     * @return void
     */
    protected function loginAs(int $personId): void
    {
        $this->withSession([
            'person_id'  => $personId,
            'menu_group' => 'home',
        ]);
    }

    // ========== BOLA Authorization Tests ==========

    /**
     * Test non-admin cannot view admin password change form
     * BOLA vulnerability fix.
     *
     * @return void
     */
    public function testNonAdminCannotViewAdminPasswordForm(): void
    {
        $nonAdminId = $this->createNonAdminEmployee();
        $this->loginAs($nonAdminId);

        $response = $this->get('/home/changePassword/1');

        $response->assertStatus(403);
    }

    /**
     * Test non-admin cannot change admin password
     * BOLA vulnerability fix.
     *
     * @return void
     */
    public function testNonAdminCannotChangeAdminPassword(): void
    {
        $nonAdminId = $this->createNonAdminEmployee();
        $this->loginAs($nonAdminId);

        $response = $this->post('/home/save/1', [
            'username' => 'admin',
            'current_password' => 'pointofsale',
            'password' => 'hacked123'
        ]);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        // Verify admin password was NOT changed
        $employee = model(Employee::class);
        $admin = $employee->get_info(1);
        $this->assertTrue(password_verify('pointofsale', $admin->password),
            'Admin password should not have been changed by non-admin');
    }

    /**
     * Test user can view their own password change form
     *
     * @return void
     */
    public function testUserCanViewOwnPasswordForm(): void
    {
        $nonAdminId = $this->createNonAdminEmployee();
        $this->loginAs($nonAdminId);

        $response = $this->get('/home/changePassword/' . $nonAdminId);

        $response->assertStatus(200);
        $response->assertSee('nonadmin');
        $this->assertStringContainsString('id="app-rail"', $response->getBody());
        $this->assertStringContainsString('type="submit"', $response->getBody());
    }

    public function testGetChangePassword_AjaxReturnsDialogWithoutPageShell(): void
    {
        $id = $this->createNonAdminEmployee();
        $this->loginAs($id);
        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get('/home/changePassword/' . $id);
        $response->assertStatus(200);
        $this->assertStringContainsString('id="employee_form"', $response->getBody());
        $this->assertStringNotContainsString('id="app-rail"', $response->getBody());
    }

    /**
     * Test user can change their own password
     *
     * @return void
     */
    public function testUserCanChangeOwnPassword(): void
    {
        $nonAdminId = $this->createNonAdminEmployee(['username' => 'nonadminchangeown']);
        $this->loginAs($nonAdminId);

        $response = $this->post('/home/save/' . $nonAdminId, [
            'username' => 'nonadminchangeown',
            'current_password' => 'password123',
            'password' => 'newpassword123'
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        // Verify password was changed
        $employee = model(Employee::class);
        $user = $employee->get_info($nonAdminId);
        $this->assertTrue(password_verify('newpassword123', $user->password));
    }

    /**
     * Test admin can view any user's password form
     *
     * @return void
     */
    public function testAdminCanViewAnyPasswordForm(): void
    {
        $nonAdminId = $this->createNonAdminEmployee();
        $this->resetSession(); // Login as admin

        $response = $this->get('/home/changePassword/' . $nonAdminId);

        $response->assertStatus(200);
        $response->assertSee('nonadmin');
    }

    /**
     * Test admin can change any user's password
     *
     * @return void
     */
    public function testAdminCanChangeAnyPassword(): void
    {
        $nonAdminId = $this->createNonAdminEmployee(['username' => 'nonadminadminchange']);
        $this->resetSession(); // Login as admin

        $response = $this->post('/home/save/' . $nonAdminId, [
            'username' => 'nonadminadminchange',
            'current_password' => 'pointofsale',
            'password' => 'adminset123'
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);

        // Verify password was changed
        $employee = model(Employee::class);
        $user = $employee->get_info($nonAdminId);
        $this->assertTrue(password_verify('adminset123', $user->password));
    }

    /**
     * Test default employee_id parameter uses current user
     *
     * @return void
     */
    public function testDefaultEmployeeIdUsesCurrentUser(): void
    {
        $nonAdminId = $this->createNonAdminEmployee();
        $this->loginAs($nonAdminId);

        // Calling without employee_id should use current user
        $response = $this->get('/home/changePassword');

        $response->assertStatus(200);
        $response->assertSee('nonadmin');
    }

    public function testGetIndex_AcceptsChristmasGreetingOnHome(): void
    {
        model(Appconfig::class)->batch_save(['seasonal_theme' => 'christmas', 'seasonal_period' => 'always']);
        $this->loginAs(1);
        $response = $this->get('/home');
        model(Appconfig::class)->batch_save(['seasonal_theme' => 'off']);
        $response->assertStatus(200);
        $this->assertStringContainsString('id="christmas-greeting"', $response->getBody());
        $this->assertStringContainsString('data-preference="christmas-' . ((int) seasonalGreetingYear() - 1) . '-1"', $response->getBody());
        $this->assertStringContainsString('class="seasonal-close"', $response->getBody());
        $this->assertStringContainsString('class="btn seasonal-continue"', $response->getBody());
        $this->assertStringContainsString(lang('Common.christmas_continue'), $response->getBody());
        $this->assertStringNotContainsString('id="newyear-greeting"', $response->getBody());
    }

    public function testGetIndex_AcceptsNewYearGreetingOnHome(): void
    {
        model(Appconfig::class)->batch_save(['seasonal_theme' => 'newyear', 'seasonal_period' => 'always']);
        $this->loginAs(1);
        $response = $this->get('/home');
        model(Appconfig::class)->batch_save(['seasonal_theme' => 'off']);
        $response->assertStatus(200);
        $body = $response->getBody();
        $this->assertStringContainsString('id="newyear-greeting"', $body);
        $this->assertStringContainsString('data-preference="newyear-' . seasonalGreetingYear() . '-1"', $body);
        $this->assertStringContainsString('images/new-year-greeting.webp', $body);
        $this->assertStringContainsString('images/new-year-greeting.png', $body);
        $this->assertStringContainsString(lang('Common.newyear_message'), $body);
        $this->assertStringNotContainsString('id="christmas-greeting"', $body);
        $this->assertFileExists(FCPATH . 'images/new-year-greeting.webp');
        $this->assertFileExists(FCPATH . 'images/new-year-greeting.png');
    }

    public function testGetIndex_AcceptsCustomVersionBesideOsposVersion(): void
    {
        $this->loginAs(1);

        $response = $this->get('/home');

        $response->assertStatus(200);
        $response->assertSee(config('App')->application_version);
        $response->assertSee('Custom build ' . CUSTOM_VERSION);
    }

    /**
     * Test non-admin cannot view another non-admin's password form
     * IDOR vulnerability fix.
     *
     * @return void
     */
    public function testNonAdminCannotViewOtherNonAdminPasswordForm(): void
    {
        $nonAdminId1 = $this->createNonAdminEmployee();
        $this->loginAs($nonAdminId1);

        $otherUserId = $this->createNonAdminEmployee([
            'username' => 'otheruser',
            'email' => 'other@test.com',
            'password' => 'password456'
        ]);

        $response = $this->get('/home/changePassword/' . $otherUserId);

        $response->assertStatus(403);
    }

    /**
     * Test non-admin cannot change another non-admin's password
     * IDOR vulnerability fix.
     *
     * @return void
     */
    public function testNonAdminCannotChangeOtherNonAdminPassword(): void
    {
        $nonAdminId1 = $this->createNonAdminEmployee();
        $this->loginAs($nonAdminId1);

        $victimId = $this->createNonAdminEmployee([
            'username' => 'victimuser',
            'email' => 'victim@test.com',
            'password' => 'victimpass123'
        ]);

        $response = $this->post('/home/save/' . $victimId, [
            'username' => 'victimuser',
            'current_password' => 'victimpass123',
            'password' => 'hacked123456'
        ]);

        $response->assertStatus(403);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        // Verify victim's password was NOT changed
        $employeeModel = model(Employee::class);
        $victim = $employeeModel->get_info($victimId);
        $this->assertTrue(password_verify('victimpass123', $victim->password),
            'Non-admin should not be able to change another non-admin password');
    }

    /**
     * Regression test: Home::__construct() previously
     * read the raw (single-decoded) URI segment to decide whether to skip
     * Secure_Controller's module-grant check for 'logout'. A route whose
     * double-decoded method name resolves to 'logout' must still be treated
     * as logout consistently - using the router's fully-resolved method name
     * removes any single-vs-double-decode mismatch as an attack surface.
     *
     * @return void
     */
    public function testLogoutStillBypassesGrantCheckAfterFix(): void
    {
        $nonAdminId = $this->createNonAdminEmployee([
            'username' => 'logoutnograntuser',
            'email' => 'logoutnograntuser@test.com',
            'grants' => []
        ]);
        $this->loginAs($nonAdminId);

        $response = $this->get('/home/logout');

        $response->assertRedirectTo('login');
    }

    /**
     * A non-'logout' Home method must still enforce Secure_Controller's
     * module-grant check (i.e. parent::__construct() is not skipped) for a
     * logged-in employee with no 'home' grant.
     *
     * @return void
     */
    public function testNonLogoutMethodStillEnforcesModuleGrantCheck(): void
    {
        $nonAdminId = $this->createNonAdminEmployee([
            'username' => 'nogranthome',
            'email' => 'nogranthome@test.com',
            'grants' => []
        ]);
        $this->loginAs($nonAdminId);

        $response = $this->get('/home/changePassword/' . $nonAdminId);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', $response->getRedirectUrl());
    }

    public function testGetIndex_AcceptsApplicationShellWithRailTopBarAndFooter(): void
    {
        $this->loginAs(1);

        $body = $this->get('/home')->getBody();

        $this->assertStringContainsString('href="' . base_url('css/app_shell.css?v=4') . '"', $body);
        $this->assertMatchesRegularExpression('/html\.app-shell \.wrapper > \.navbar \+ \.container \{\s*padding: 20px 39px 0;/', (string) file_get_contents(FCPATH . 'css/app_shell.css'));
        $this->assertMatchesRegularExpression('/<template id="app-shell-rail">\s*<nav class="app-rail" id="app-rail"/', $body);
        $this->assertSame(1, substr_count($body, 'id="app-rail"'));
        $this->assertStringContainsString('class="app-rail-link" title="' . lang('Module.sales') . '"', html_entity_decode($body));
        $this->assertLessThan(strpos($body, '<body>'), strpos($body, '<template id="app-shell-rail">'));
        $this->assertStringContainsString('<div class="topbar">', $body);
        $this->assertStringContainsString('<div id="footer">', $body);
        $this->assertStringContainsString(esc(lang('Common.custom_version', [CUSTOM_VERSION])), $body);
        $this->assertStringContainsString('const autoCollapse = false;', $body);
        $this->assertStringNotContainsString('html:not(.config-ready)', $body);
        $this->assertMatchesRegularExpression('/html\.app-shell \.module_item \{\s*margin-bottom: 24px;/', (string) file_get_contents(FCPATH . 'css/app_shell.css'));
    }

    public function testGetIndex_RequiresSeasonalSettingForDecorations(): void
    {
        model(Appconfig::class)->batch_save(['seasonal_theme' => 'off', 'seasonal_period' => 'always']);

        $response = $this->withSession(['person_id' => 1, 'menu_group' => 'home'])->get('/home');

        $response->assertStatus(200);
        $this->assertStringNotContainsString('seasonal-theme', $response->getBody());
        $this->assertStringNotContainsString('id="christmas-greeting"', $response->getBody());
    }

    public function testGetIndex_AcceptsChristmasDecorationsWhenEnabled(): void
    {
        model(Appconfig::class)->batch_save(['seasonal_theme' => 'christmas', 'seasonal_period' => 'always']);

        $response = $this->withSession(['person_id' => 1, 'menu_group' => 'home'])->get('/home');

        model(Appconfig::class)->batch_save(['seasonal_theme' => 'off']);

        $response->assertStatus(200);
        $body = $response->getBody();
        $this->assertStringContainsString('<style id="seasonal-theme" data-theme="christmas">', $body);
        $this->assertStringContainsString('@media screen {', $body);
        $this->assertStringContainsString('season-fall 6s', $body);
        $this->assertStringContainsString('prefers-reduced-motion', $body);
        $this->assertStringContainsString('Season\27 s', $body);
    }

    public function testGetIndex_RejectsChristmasDecorationsOutsideChosenDates(): void
    {
        model(Appconfig::class)->batch_save(['seasonal_theme' => 'christmas', 'seasonal_period' => 'dates', 'seasonal_start' => '2000-12-01', 'seasonal_end' => '2001-01-06']);

        $response = $this->withSession(['person_id' => 1, 'menu_group' => 'home'])->get('/home');

        model(Appconfig::class)->batch_save(['seasonal_theme' => 'off', 'seasonal_start' => '', 'seasonal_end' => '']);

        $response->assertStatus(200);
        $this->assertStringNotContainsString('seasonal-theme', $response->getBody());
        $this->assertStringNotContainsString('id="christmas-greeting"', $response->getBody());
    }

    public function testGetIndex_AcceptsScheduledThemeCoveringToday(): void
    {
        // The request switches PHP to the store timezone, so "today" must be taken there too.
        $timezone = model(Appconfig::class)->get_value('timezone', date_default_timezone_get());
        $today    = (new DateTimeImmutable('now', new DateTimeZone($timezone)))->format('Y-m-d');
        $schedule = ['seasonal_period' => 'dates', 'seasonal_theme' => 'off'];
        foreach (SEASONAL_THEMES as $theme) {
            $schedule["seasonal_{$theme}_enabled"] = $theme === 'vesak';
            $schedule["seasonal_{$theme}_start"] = $theme === 'vesak' ? $today : '';
            $schedule["seasonal_{$theme}_end"] = $theme === 'vesak' ? $today : '';
        }
        model(Appconfig::class)->batch_save($schedule);

        $response = $this->withSession(['person_id' => 1, 'menu_group' => 'home'])->get('/home');

        model(Appconfig::class)->batch_save(['seasonal_vesak_enabled' => false]);

        $response->assertStatus(200);
        $body = $response->getBody();
        $this->assertStringContainsString('<style id="seasonal-theme" data-theme="vesak">', $body);
        $this->assertStringContainsString('season-sway', $body);
        $this->assertStringContainsString('Happy\20 Vesak', $body);
        $this->assertStringNotContainsString('seasonal-greeting', $body);
    }

    public function testGetIndex_AcceptsGreetingDuringChristmasSchedule(): void
    {
        $timezone = model(Appconfig::class)->get_value('timezone', date_default_timezone_get());
        $today = (new DateTimeImmutable('now', new DateTimeZone($timezone)))->format('m-d');
        $schedule = ['seasonal_period' => 'dates', 'seasonal_theme' => 'off'];
        foreach (SEASONAL_THEMES as $theme) {
            $schedule["seasonal_{$theme}_enabled"] = $theme === 'christmas';
            $schedule["seasonal_{$theme}_start"] = $theme === 'christmas' ? $today : '';
            $schedule["seasonal_{$theme}_end"] = $theme === 'christmas' ? $today : '';
        }
        model(Appconfig::class)->batch_save($schedule);
        $response = $this->withSession(['person_id' => 1, 'menu_group' => 'home'])->get('/home');
        model(Appconfig::class)->batch_save(['seasonal_christmas_enabled' => false]);
        $response->assertStatus(200);
        $this->assertStringContainsString('id="christmas-greeting"', $response->getBody());
    }
    public function testPostSave_VerifiesCurrentUsersOwnPassword(): void
    {
        $nonAdminId = $this->createNonAdminEmployee([
            'username' => 'boundcheckuser',
            'password' => 'ownpass123',
        ]);
        $this->loginAs($nonAdminId);

        $response = $this->post('/home/save/' . $nonAdminId, [
            'username'         => 'admin',
            'current_password' => 'pointofsale',
            'password'         => 'newpass12345',
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);

        $employee = model(Employee::class);
        $user     = $employee->get_info($nonAdminId);
        $this->assertTrue(password_verify('ownpass123', $user->password));
    }

    public function testGetIndex_AcceptsLowStockBadgeForAllowedLocations(): void
    {
        $locationId      = $this->createLocation('Store');
        $otherLocationId = $this->createLocation('Warehouse');
        $this->db->table('items')->where('deleted', 0)->update(['deleted' => 1]);
        $this->createStockedItem($locationId, 1, 5, null);
        $this->createStockedItem($locationId, 5, 5, null);
        $this->createStockedItem($otherLocationId, 1, 5, null);
        $personId = $this->createEmployee(grants: [['permission_id' => 'home', 'menu_group' => 'home'], ...$this->moduleGrants('purchase_orders', $locationId)]);

        $body = $this->withSession(['person_id' => $personId, 'menu_group' => 'home'])->get('/home')->getBody();

        $this->assertMatchesRegularExpression('#id="low-stock-badge"[^>]*>2</a>#', $body);
        $this->assertStringContainsString('2 low-stock items', $body);
    }

    public function testGetIndex_AcceptsTileWithoutBadgeWhenNothingIsLow(): void
    {
        $this->db->table('items')->where('deleted', 0)->update(['deleted' => 1]);
        $personId = $this->createEmployee(grants: [['permission_id' => 'home', 'menu_group' => 'home'], ...$this->moduleGrants('purchase_orders', $this->createLocation('Store'))]);

        $body = $this->withSession(['person_id' => $personId, 'menu_group' => 'home'])->get('/home')->getBody();

        $this->assertStringContainsString('purchase_orders', $body);
        $this->assertStringNotContainsString('low-stock-badge', $body);
    }

    public function testGetIndex_RequiresPurchaseOrdersGrantForTheLowStockBadge(): void
    {
        $locationId = $this->createLocation('Store');
        $this->createStockedItem($locationId, 1, 5, null);
        $personId = $this->createEmployee(grants: [['permission_id' => 'home', 'menu_group' => 'home'], ...$this->moduleGrants('items', $locationId)]);

        $body = $this->withSession(['person_id' => $personId, 'menu_group' => 'home'])->get('/home')->getBody();

        $this->assertStringNotContainsString('low-stock-badge', $body);
    }
}
