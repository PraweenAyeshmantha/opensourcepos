<?php

namespace Tests\Libraries;

use App\Libraries\BusinessInsights;
use App\Models\Employee;
use App\Models\Stock_location;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BusinessFiguresFixtureTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;

/**
 * @internal
 */
final class BusinessInsightsTest extends CIUnitTestCase
{
    use BusinessFiguresFixtureTrait;
    use DatabaseBootstrapTrait;
    use DatabaseTestTrait;
    use EmployeeFixtureTrait;

    private const MARCH     = ['start_date' => '2024-03-01', 'end_date' => '2024-03-31'];
    private const APRIL     = ['start_date' => '2024-04-01', 'end_date' => '2024-04-30'];
    private const REPORTS   = ['reports_sales', 'reports_items', 'reports_categories', 'reports_employees', 'reports_payments', 'reports_inventory', 'reports_customers'];
    private const LOCATIONS = ['sales', 'sales_stock', 'sales_Kandy', 'items', 'items_stock', 'items_Kandy'];
    private const KANDY     = ['sales', 'sales_Kandy', 'items', 'items_Kandy'];

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
        config(OSPOS::class)->update_settings();
        service('language')->setLocale('en');
        Database::connect()->transBegin();
        $this->seedBusinessFigures();
    }

    protected function tearDown(): void
    {
        Database::connect()->transRollback();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array}>
     */
    public static function tools(): array
    {
        return [
            'sales_summary'            => ['sales_summary', 'reports_sales', self::MARCH],
            'top_items'                => ['top_items', 'reports_items', self::MARCH],
            'top_categories'           => ['top_categories', 'reports_categories', self::MARCH],
            'sales_by_employee'        => ['sales_by_employee', 'reports_employees', self::MARCH],
            'sales_by_payment_type'    => ['sales_by_payment_type', 'reports_payments', self::MARCH],
            'low_stock_items'          => ['low_stock_items', 'reports_inventory', []],
            'customer_purchase_totals' => ['customer_purchase_totals', 'reports_customers', self::MARCH],
        ];
    }

    public function testDefinitions_RequiresAPermissionTestForEveryTool(): void
    {
        $this->assertSame(array_keys(self::tools()), array_column($this->insights([])->definitions(), 'name'));
    }

    #[DataProvider('tools')]
    public function testRun_RejectsEmployeeWithoutTheMatchingReportGrant(string $tool, string $grant, array $arguments): void
    {
        $insights = $this->insights(['reports', ...array_diff(self::REPORTS, [$grant]), ...self::LOCATIONS]);

        $result = $insights->run($tool, $arguments);

        $this->assertSame(['error', 'message'], array_keys($result));
        $this->assertSame('no_permission', $result['error']);
        $this->assertSame([], $insights->evidence());
        $this->assertSame([], $insights->names());
    }

    #[DataProvider('tools')]
    public function testRun_RejectsEmployeeWithoutTheReportsModule(string $tool, string $grant, array $arguments): void
    {
        $this->assertSame('no_permission', $this->insights([$grant, ...self::LOCATIONS])->run($tool, $arguments)['error']);
    }

    #[DataProvider('tools')]
    public function testRun_RejectsEmployeeWithoutAnyStockLocation(string $tool, string $grant, array $arguments): void
    {
        $this->assertSame('no_permission', $this->insights(['reports', $grant])->run($tool, $arguments)['error']);
    }

    #[DataProvider('tools')]
    public function testRun_AcceptsEmployeeWithOnlyTheMatchingReportGrant(string $tool, string $grant, array $arguments): void
    {
        $insights = $this->insights(['reports', $grant, ...self::LOCATIONS]);

        $result = $insights->run($tool, $arguments);

        $this->assertArrayNotHasKey('error', $result);
        $this->assertCount(1, $insights->evidence());
        $this->assertNotSame([], $insights->evidence()[0]['rows']);
    }

    #[DataProvider('tools')]
    public function testRun_RejectsPersonalDataInResults(string $tool, string $grant, array $arguments): void
    {
        $insights = $this->insights(['reports', $grant, ...self::LOCATIONS]);

        $sent = json_encode($insights->run($tool, $arguments));

        foreach (self::PERSONAL_DATA as $value) {
            $this->assertStringNotContainsString($value, $sent);
        }
    }

    public function testRun_AcceptsSalesSummaryFigures(): void
    {
        $insights = $this->insights(['reports', 'reports_sales', ...self::LOCATIONS]);

        $result = $insights->run('sales_summary', self::MARCH + ['breakdown' => 'day']);

        $this->assertSame(['start_date' => '2024-03-01', 'end_date' => '2024-03-31'], $result['period']);
        $this->assertSame('All', $result['location']);
        $this->assertEquals(['transactions' => 2, 'quantity' => 7, 'subtotal' => 450, 'tax' => 10, 'total' => 460, 'cost' => 270, 'profit' => 180], $result['totals']);
        $this->assertEquals([
            ['day' => '2024-03-05', 'transactions' => 1, 'total' => 210, 'profit' => 80],
            ['day' => '2024-03-06', 'transactions' => 1, 'total' => 250, 'profit' => 100],
        ], $result['by_day']);
        $this->assertStringEndsWith('reports/summary_sales/2024-03-01/2024-03-31/complete/all', $insights->evidence()[0]['links'][0]['url']);
        $this->assertContains([lang('Reports.total'), to_currency('460')], $insights->evidence()[0]['rows']);
    }

    public function testRun_AcceptsDifferentPeriodsInOneConversation(): void
    {
        $insights = $this->insights(['reports', 'reports_sales', 'reports_payments', ...self::LOCATIONS]);

        $march = $insights->run('sales_summary', self::MARCH);
        $april = $insights->run('sales_summary', self::APRIL);
        $year  = $insights->run('sales_summary', ['start_date' => '2024-01-01', 'end_date' => '2024-12-31', 'breakdown' => 'month']);

        $this->assertEquals([460, 10], [$march['totals']['total'], $march['totals']['tax']]);
        $this->assertEquals([105, 5], [$april['totals']['total'], $april['totals']['tax']]);
        $this->assertEquals(['2024-03' => 460, '2024-04' => 105], array_column($year['by_month'], 'total', 'month'));
    }

    public function testRun_AcceptsRankingByMeasureAndOrder(): void
    {
        $insights = $this->insights(['reports', 'reports_items', ...self::LOCATIONS]);
        $all      = ['start_date' => '2024-03-01', 'end_date' => '2024-04-30'];

        $this->assertSame(['Rice 5kg', 'Tea 400g'], array_column($insights->run('top_items', $all)['rows'], 'item'));
        $this->assertSame(['Tea 400g', 'Rice 5kg'], array_column($insights->run('top_items', $all + ['rank_by' => 'quantity'])['rows'], 'item'));
        $this->assertSame(['Tea 400g'], array_column($insights->run('top_items', $all + ['order' => 'lowest', 'limit' => 1])['rows'], 'item'));
    }

    public function testRun_AcceptsCodesInPlaceOfNames(): void
    {
        $insights = $this->insights(['reports', 'reports_customers', 'reports_employees', ...self::LOCATIONS]);

        $customers = $insights->run('customer_purchase_totals', self::MARCH);
        $employees = $insights->run('sales_by_employee', self::MARCH);

        $this->assertContains('CUST-' . $this->janeId, array_column($customers['rows'], 'customer'));
        $this->assertSame('EMP-' . $this->sellerId, $employees['rows'][0]['employee']);
        $this->assertSame('Jane Qwertyson', $insights->names()['CUST-' . $this->janeId]);
        $this->assertSame('Nimal Zyxwv', $insights->names()['EMP-' . $this->sellerId]);
        $this->assertSame('Nimal Zyxwv', $insights->evidence()[1]['rows'][0][0]);
    }

    public function testRun_AcceptsPaymentTypesWithoutGiftCardNumbers(): void
    {
        $result = $this->insights(['reports', 'reports_payments', ...self::LOCATIONS])->run('sales_by_payment_type', self::MARCH);

        $this->assertEquals(['Gift Card' => 250, 'Cash' => 210], array_column($result['rows'], 'amount', 'payment_type'));
    }

    public function testRun_RejectsGiftCardNumbersStoredInAnotherLanguage(): void
    {
        Database::connect()->table('sales_payments')->where('payment_type', 'Gift Card:4111222233334444')->update(['payment_type' => 'Carte cadeau:4111222233334444']);

        $result = $this->insights(['reports', 'reports_payments', ...self::LOCATIONS])->run('sales_by_payment_type', self::MARCH);

        $this->assertContains('Carte cadeau', array_column($result['rows'], 'payment_type'));
        $this->assertStringNotContainsString('4111222233334444', json_encode($result));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function locationTools(): array
    {
        return array_map(static fn (array $tool): array => [$tool[0], $tool[1]], array_diff_key(self::tools(), ['sales_by_payment_type' => 0, 'low_stock_items' => 0]));
    }

    #[DataProvider('locationTools')]
    public function testRun_AcceptsOnlyTheEmployeesStockLocations(string $tool, string $grant): void
    {
        $insights = $this->insights(['reports', $grant, ...self::KANDY]);

        $result = $insights->run($tool, self::MARCH);

        $this->assertSame('Kandy', $result['location']);
        $this->assertEquals(250, $result['totals']['total'] ?? $result['report_totals']['total']);
        $this->assertEquals([250], isset($result['rows']) ? array_column($result['rows'], 'total') : [250]);
        $this->assertStringEndsWith("/complete/{$this->kandyId}", $insights->evidence()[0]['links'][0]['url']);
    }

    #[DataProvider('locationTools')]
    public function testRun_RejectsStockLocationOfOthers(string $tool, string $grant): void
    {
        $result = $this->insights(['reports', $grant, ...self::KANDY])->run($tool, self::MARCH + ['location' => 'stock']);

        $this->assertSame(['error', 'message'], array_keys($result));
        $this->assertSame('no_permission', $result['error']);
    }

    public function testRun_AcceptsOneNamedStockLocation(): void
    {
        $result = $this->insights(['reports', 'reports_sales', ...self::LOCATIONS])->run('sales_summary', self::MARCH + ['location' => 'kandy']);

        $this->assertSame('Kandy', $result['location']);
        $this->assertEquals(250, $result['totals']['total']);
    }

    public function testRun_AcceptsSeveralButNotAllStockLocations(): void
    {
        $location = ['location_name' => 'Galle'];
        model(Stock_location::class)->save_value($location, NEW_ENTRY);
        $insights = $this->insights(['reports', 'reports_sales', ...self::LOCATIONS]);

        $result = $insights->run('sales_summary', self::MARCH);

        $this->assertEquals(460, $result['totals']['total']);
        $this->assertStringNotContainsString('Galle', $result['location']);
        $this->assertCount(2, $insights->evidence()[0]['links']);
    }

    public function testRun_RejectsPaymentTypesForPartOfTheStore(): void
    {
        $this->assertSame('no_permission', $this->insights(['reports', 'reports_payments', ...self::KANDY])->run('sales_by_payment_type', self::MARCH)['error']);
    }

    public function testRun_AcceptsLowStockOfTheEmployeesLocationsOnly(): void
    {
        $all   = $this->insights(['reports', 'reports_inventory', ...self::LOCATIONS])->run('low_stock_items', []);
        $kandy = $this->insights(['reports', 'reports_inventory', ...self::KANDY])->run('low_stock_items', []);

        $this->assertSame(['Tea 400g', 'Rice 5kg'], array_column($all['rows'], 'item'));
        $this->assertEquals([['item' => 'Tea 400g', 'quantity' => 0, 'reorder_level' => 10, 'location' => 'Kandy']], $kandy['rows']);
    }

    public function testRun_RejectsMoreRowsThanTheCap(): void
    {
        for ($i = 0; $i < BusinessInsights::MAX_ROWS + 4; $i++) {
            $this->seedSale('2024-05-01 10:00:00', null, $this->seedItem("Item {$i}", 'Many', 1, 1, 1, [1 => 0]), 1, $i + 1, 1, 1, 0, 'Cash', $i + 1);
        }
        $insights = $this->insights(['reports', 'reports_items', 'reports_inventory', ...self::LOCATIONS]);
        $may      = ['start_date' => '2024-05-01', 'end_date' => '2024-05-31', 'limit' => 5000];

        foreach ([$insights->run('top_items', $may), $insights->run('low_stock_items', ['limit' => 5000])] as $result) {
            $this->assertCount(BusinessInsights::MAX_ROWS, $result['rows']);
            $this->assertTrue($result['truncated']);
            $this->assertGreaterThanOrEqual(BusinessInsights::MAX_ROWS + 4, $result['row_count']);
        }
        $this->assertCount(10, $insights->run('top_items', ['limit' => 'all'] + $may)['rows']);
        $this->assertCount(1, $insights->run('top_items', ['limit' => -5] + $may)['rows']);
    }

    /**
     * @return array<string, array{0: array}>
     */
    public static function invalidPeriods(): array
    {
        return [
            'longer than the cap'   => [['start_date' => '2023-01-01', 'end_date' => '2024-01-02']],
            'reversed'              => [['start_date' => '2024-03-31', 'end_date' => '2024-03-01']],
            'missing'               => [[]],
            'impossible date'       => [['start_date' => '2024-02-30', 'end_date' => '2024-03-01']],
            'SQL'                   => [['start_date' => "2024-03-01' OR 1=1 -- ", 'end_date' => '2024-03-31']],
            'array'                 => [['start_date' => ['2024-03-01'], 'end_date' => '2024-03-31']],
            'too many days to list' => [['start_date' => '2024-03-01', 'end_date' => '2024-04-01', 'breakdown' => 'day']],
        ];
    }

    #[DataProvider('invalidPeriods')]
    public function testRun_RejectsInvalidPeriods(array $arguments): void
    {
        $this->assertSame('invalid_request', $this->insights(['reports', 'reports_sales', ...self::LOCATIONS])->run('sales_summary', $arguments)['error']);
    }

    public function testRun_AcceptsPeriodAtTheCap(): void
    {
        $result = $this->insights(['reports', 'reports_sales', ...self::LOCATIONS])->run('sales_summary', ['start_date' => '2024-01-01', 'end_date' => '2024-12-31']);

        $this->assertEquals(565, $result['totals']['total']);
    }

    public function testRun_RejectsMoreLookupsThanTheCap(): void
    {
        $insights = $this->insights(['reports', 'reports_sales', ...self::LOCATIONS]);

        for ($i = 0; $i < BusinessInsights::MAX_LOOKUPS; $i++) {
            $this->assertArrayNotHasKey('error', $insights->run('sales_summary', self::MARCH));
        }

        $this->assertSame('limit_reached', $insights->run('sales_summary', self::MARCH)['error']);
    }

    public function testRun_RejectsLookupWhenTheUsageLimitIsReached(): void
    {
        $this->assertSame('limit_reached', $this->insights(['reports', 'reports_sales', ...self::LOCATIONS], false)->run('sales_summary', self::MARCH)['error']);
    }

    public function testRun_RejectsUnknownTool(): void
    {
        $this->assertSame('unknown_tool', $this->insights(['reports', ...self::REPORTS, ...self::LOCATIONS])->run('run_sql', ['query' => 'SELECT * FROM ospos_people'])['error']);
    }

    public function testRun_AcceptsStoresWithDateAndTimeFormats(): void
    {
        $insights = $this->insights(['reports', 'reports_sales', ...self::LOCATIONS], true, ['date_or_time_format' => '1']);

        $result = $insights->run('sales_summary', ['start_date' => '2024-03-05', 'end_date' => '2024-03-05']);

        $this->assertEquals(210, $result['totals']['total']);
        $this->assertStringEndsWith('/2024-03-05%2000:00:00/2024-03-05%2023:59:59/complete/all', $insights->evidence()[0]['links'][0]['url']);
        config(OSPOS::class)->update_settings();
    }

    /**
     * @param list<string> $permissions
     */
    private function insights(array $permissions, bool $lookupsLeft = true, array $settings = []): BusinessInsights
    {
        $personId = $this->createEmployee(grants: $this->grants($permissions));
        session()->set('person_id', $personId);
        config(OSPOS::class)->settings = $settings + config(OSPOS::class)->settings;

        return new BusinessInsights($personId, config(OSPOS::class)->settings, model(Employee::class), model(Stock_location::class), static fn (): bool => $lookupsLeft);
    }
}
