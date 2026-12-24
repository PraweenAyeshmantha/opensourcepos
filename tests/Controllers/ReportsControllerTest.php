<?php

namespace Tests\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use App\Database\Seeds\TestDatabaseBootstrapSeeder;
use App\Models\ApprovalLog;
use App\Models\Employee;
use Config\OSPOS;
use Tests\Support\RewardCustomerFixtureTrait;

/**
 * Regression tests for the reports permission bypass
 *
 * Reports::__construct() previously derived the report method name from
 * $request->getUri()->getSegment(2), which CodeIgniter decodes once, while
 * the router decodes the same path a second time before dispatch. Encoding
 * the report name's underscore as %255F meant the constructor saw no
 * underscore, skipped the has_grant() check entirely, and the router still
 * dispatched to the real (double-decoded) method — letting any authenticated
 * employee read reports they had no grant for.
 */
class ReportsControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use RewardCustomerFixtureTrait;
    use FeatureTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private static bool $doneBootstrap = false;

    public function testConstruct_RejectsDetailedSalesRowWithoutGrant(): void
    {
        $employeeId = $this->createNonAdminEmployee(['grants' => [
            ['permission_id' => 'reports', 'menu_group' => 'home'],
            ['permission_id' => 'reports_customers', 'menu_group' => 'home'],
        ]]);
        $this->loginAs($employeeId);
        $response = $this->get('/reports/get_detailed_sales_row/1');
        $response->assertRedirect();
        $this->assertStringContainsString('no_access', $response->getRedirectUrl());
    }

    /**
     * Set up test environment
     */
    protected function setUp(): void
    {
        if (self::$doneBootstrap === false) {
            TestDatabaseBootstrapSeeder::reset();

            self::$doneBootstrap = true;
        }

        parent::setUp();

        config(OSPOS::class)->update_settings();
    }

    /**
     * Create a non-admin employee for testing
     *
     * @param array $overrides
     * @return int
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
            ['permission_id' => 'customers', 'menu_group' => 'home'],
            ['permission_id' => 'sales', 'menu_group' => 'home']
        ];

        $employeeModel = model(Employee::class);
        $saved = $employeeModel->save_employee($personData, $employeeData, $grantsData, NEW_ENTRY);

        $this->assertTrue($saved, 'Failed to save non-admin employee fixture.');
        $this->assertArrayHasKey('person_id', $personData, 'Saved employee fixture missing person_id.');

        return (int) $personData['person_id'];
    }

    /**
     * Log in as the given employee
     *
     * @param int $personId
     * @return void
     */
    /**
     * The encoded name matches no defined report route. CodeIgniter 4.7.5+
     * refuses auto-routing to a controller with defined routes (404); older
     * versions reached the controller's grant check (redirect to no_access).
     * Either is a denial; the report must never be served.
     */
    private function assertRequestDenied(string $uri): void
    {
        try {
            $response = $this->get($uri);
        } catch (PageNotFoundException) {
            $this->addToAssertionCount(1);

            return;
        }

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', $response->getRedirectUrl());
    }
    protected function loginAs(int $personId): void
    {
        $this->withSession([
            'person_id'  => $personId,
            'menu_group' => 'home',
        ]);
    }

    /**
     * A non-admin employee with no reports_customers grant must be denied
     * access to the summary_customers report.
     *
     * @return void
     */
    public function testNonAdminWithoutReportGrantIsDeniedSummaryCustomers(): void
    {
        $nonAdminId = $this->createNonAdminEmployee([
            'grants' => [
                ['permission_id' => 'reports_sales', 'menu_group' => 'home']
            ]
        ]);
        $this->loginAs($nonAdminId);

        $response = $this->get('/reports/summary_customers');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', $response->getRedirectUrl());
    }

    /**
     * Regression test for the double-URL-encoding bypass itself: replacing
     * the underscore with %255F must not change the outcome versus the
     * plain request in testNonAdminWithoutReportGrantIsDeniedSummaryCustomers().
     *
     * @return void
     */
    public function testDoubleEncodedUnderscoreCannotBypassSummaryCustomersGrantCheck(): void
    {
        $nonAdminId = $this->createNonAdminEmployee([
            'grants' => [
                ['permission_id' => 'reports_sales', 'menu_group' => 'home']
            ]
        ]);
        $this->loginAs($nonAdminId);

        $this->assertRequestDenied('/reports/summary%255Fcustomers');
    }

    /**
     * Same bypass attempt against a different report prefix, to confirm the
     * fix isn't narrowly specific to the summary_ prefix's regex path.
     *
     * @return void
     */
    public function testDoubleEncodedUnderscoreCannotBypassDetailedSalesGrantCheck(): void
    {
        $nonAdminId = $this->createNonAdminEmployee([
            'grants' => [
                ['permission_id' => 'reports_customers', 'menu_group' => 'home']
            ]
        ]);
        $this->loginAs($nonAdminId);

        $this->assertRequestDenied('/reports/detailed%255Fsales');
    }

    /**
     * An employee with the reports_customers grant must be able to access
     * the summary_customers report.
     *
     * @return void
     */
    public function testEmployeeWithReportGrantCanAccessSummaryCustomers(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'reportviewer',
            'email'    => 'reportviewer@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_customers', 'menu_group' => 'home']
            ]
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/summary_customers');

        $response->assertStatus(200);
    }

    /**
     * An employee with the base reports grant plus a submodule grant must be
     * able to access the base /reports listing route (no submodule id derivable).
     *
     * @return void
     */
    public function testEmployeeWithReportsGrantCanAccessBaseReportsIndex(): void
    {
        $employeeId = $this->createNonAdminEmployee([
            'username' => 'reportsindexviewer',
            'email'    => 'reportsindexviewer@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_customers', 'menu_group' => 'home']
            ]
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports');

        $response->assertStatus(200);
    }

    /**
     * Seed a customer whose company_name holds an attacker-controlled XSS payload.
     * company_name is stored raw on save (not nameize()'d), mirroring what an
     * attacker with customer-management permission can persist.
     *
     * @param string $companyName
     * @return int
     */
    protected function createCustomerWithCompanyName(string $companyName): int
    {
        $db = \Config\Database::connect();

        $db->table('people')->insert([
            'first_name'   => 'Mallory',
            'last_name'    => 'Attacker',
            'phone_number' => '555-0100',
            'email'        => 'mallory-' . uniqid() . '@test.com',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $personId = (int) $db->insertID();

        $db->table('customers')->insert([
            'person_id'    => $personId,
            'employee_id'  => 1,
            'company_name' => $companyName,
            'points'       => 0,
        ]);

        return $personId;
    }

    /**
     * A customer's company_name may hold an attacker-controlled XSS payload.
     * The Specific Customer report input page must render it as escaped text in
     * the dropdown label, never as live HTML (form_dropdown() does not escape).
     *
     * @return void
     */
    public function testSpecificCustomerReportEscapesCustomerCompanyName(): void
    {
        $payload = '<img src=x onerror=alert(1)>';
        $this->createCustomerWithCompanyName($payload);

        $employeeId = $this->createNonAdminEmployee([
            'username' => 'specificreportviewer',
            'email'    => 'specificreportviewer@test.com',
            'grants'   => [
                ['permission_id' => 'reports', 'menu_group' => 'home'],
                ['permission_id' => 'reports_customers', 'menu_group' => 'home']
            ]
        ]);
        $this->loginAs($employeeId);

        $response = $this->get('/reports/specific_customers');

        $response->assertStatus(200);
        $body = (string) $response->getBody();

        $this->assertStringContainsString('Mallory', $body, 'Seeded customer missing from the Specific Customer report dropdown.');
        $this->assertStringNotContainsString($payload, $body, 'Raw XSS payload leaked into the Specific Customer report dropdown.');
    }

    public function testDetailedApprovals_RejectsEmployeeWithoutGrant(): void
    {
        $this->loginAs($this->createNonAdminEmployee(['grants' => [
            ['permission_id' => 'reports', 'menu_group' => 'home'],
            ['permission_id' => 'reports_sales', 'menu_group' => 'home'],
        ]]));

        $response = $this->get('/reports/detailed_approvals/2041-01-01/2041-12-31');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access', $response->getRedirectUrl());
    }

    public function testDetailedApprovals_AcceptsEmployeeWithGrant(): void
    {
        $viewerId = $this->createNonAdminEmployee(['first_name' => 'Owner', 'grants' => [
            ['permission_id' => 'reports', 'menu_group' => 'home'],
            ['permission_id' => 'reports_approvals', 'menu_group' => 'home'],
        ]]);
        model(ApprovalLog::class)->record('discount', 'approved', $viewerId, $viewerId, '25.00', ['percent' => '25.00', 'gross' => '100.00'], 'Loyal customer', '127.0.0.1', 41);
        $this->db->table('approval_log')->where('sale_id', 41)->update(['created_at' => '2041-06-01 10:00:00']);
        $this->loginAs($viewerId);

        $response = $this->get('/reports/detailed_approvals/2041-06-01/2041-06-01/0/all/0');

        $response->assertStatus(200);
        $response->assertSee('Loyal customer');
        $response->assertSee('POS 41');
        $response->assertSee(lang('Approvals.outcome_approved'));
    }

    public function testDetailedApprovals_RejectsMalformedDate(): void
    {
        $this->loginAs($this->createNonAdminEmployee(['grants' => [
            ['permission_id' => 'reports', 'menu_group' => 'home'],
            ['permission_id' => 'reports_approvals', 'menu_group' => 'home'],
        ]]));

        $response = $this->get('/reports/detailed_approvals/2041-06-01/not-a-date');

        $response->assertRedirect();
    }

    public function testDetailedLoyalty_RejectsEmployeeWithoutGrant(): void
    {
        $this->loginAs($this->createNonAdminEmployee(['grants' => [
            ['permission_id' => 'reports', 'menu_group' => 'home'],
            ['permission_id' => 'reports_customers', 'menu_group' => 'home'],
        ]]));

        foreach (['detailed_loyalty', 'detailedLoyalty'] as $report) {
            try {
                $response = $this->get("/reports/{$report}");
                $this->assertStringNotContainsString(lang('Reports.loyalty_worth'), (string) $response->response()->getBody());
                $response->assertRedirect();
            } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
                $this->assertSame('detailedLoyalty', $report);
            }
        }
    }

    public function testDetailedLoyalty_ListsOnlyMembersWithPoints(): void
    {
        $this->db->table('customers')->update(['points' => 0], '1 = 1');
        $member  = $this->createRewardCustomer(150.25, 2);
        $deleted = $this->createRewardCustomer(70, 2);
        $this->createRewardCustomer(0, 2);
        $this->db->table('customers')->where('person_id', $member)->update(['mobile' => '+94770000001']);
        $this->db->table('customers')->where('person_id', $deleted)->update(['deleted' => 1]);
        config(OSPOS::class)->settings['loyalty_point_value'] = '2';
        $this->loginAs($this->createNonAdminEmployee(['grants' => [
            ['permission_id' => 'reports', 'menu_group' => 'home'],
            ['permission_id' => 'reports_loyalty', 'menu_group' => 'home'],
        ]]));

        $response = $this->get('/reports/detailed_loyalty');

        $response->assertStatus(200);
        $response->assertSee('+94770000001');
        $response->assertSee('1 member holds');
        $response->assertSee('300.50');
    }
}
