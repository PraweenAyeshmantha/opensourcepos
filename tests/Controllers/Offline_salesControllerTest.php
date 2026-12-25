<?php

namespace Tests\Controllers;

use App\Models\OfflineDevice;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\OfflineSaleFixtureTrait;

/**
 * @internal
 */
final class Offline_salesControllerTest extends CIUnitTestCase
{
    use DatabaseBootstrapTrait;
    use DatabaseTestTrait;
    use EmployeeFixtureTrait;
    use FeatureTestTrait;
    use ItemFixtureTrait;
    use OfflineSaleFixtureTrait;

    private const SALES = [
        ['permission_id' => 'sales', 'menu_group' => 'home'],
        ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
    ];

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
    }

    private function send(string $token, string $body): TestResponse
    {
        return $this->withHeaders(['X-Offline-Device' => $token, 'Content-Type' => 'application/json'])->withBody($body)->post('/offline_sales/receive');
    }

    public function testReceive_SavesTheGoodSalesAroundABadOne(): void
    {
        $this->withSession(['person_id' => $this->createEmployee(grants: self::SALES), 'menu_group' => 'home']);
        $token   = model(OfflineDevice::class)->register('Till', 1)['token'];
        $device  = model(OfflineDevice::class)->findByToken($token);
        $cashier = $this->createEmployee();
        $good    = fn (): array => $this->offlineSale($device, $cashier, [$this->offlineLine($device, $this->createTestItem(HAS_NO_STOCK))], '100.00');
        $bad     = $this->offlineSale($device, $cashier, [$this->offlineLine($device, 4_000_000)], '100.00');
        $sales   = [$good(), $bad, 'nonsense', $good()];

        $response = $this->send($token, json_encode(['sales' => $sales]));

        $response->assertStatus(200);
        $results = json_decode($response->getJSON(), true)['results'];
        $this->assertSame(['saved', 'held', 'refused', 'saved'], array_column($results, 'status'));
        $this->assertSame([$sales[0]['id'], $bad['id'], null, $sales[3]['id']], array_column($results, 'id'));
    }

    public function testReceive_RefusesUnknownComputerAndBadBody(): void
    {
        $this->withSession(['person_id' => $this->createEmployee(grants: self::SALES), 'menu_group' => 'home']);
        $token = model(OfflineDevice::class)->register('Till', 1)['token'];

        $this->send('', '{"sales":[]}')->assertStatus(403);
        $this->send(str_repeat('0', 64), '{"sales":[]}')->assertStatus(403);
        $this->send($token, 'not json')->assertStatus(400);
        $this->send($token, '{"sales":{"a":1}}')->assertStatus(400);
        $this->send($token, json_encode(['sales' => array_fill(0, 51, [])]))->assertStatus(400);
        $this->send($token, '{"sales":[]}')->assertStatus(200);
    }

    public function testReceive_NeedsSignInAndSalesPermission(): void
    {
        $token = model(OfflineDevice::class)->register('Till', 1)['token'];

        $this->withSession([])->withHeaders(['X-Offline-Device' => $token, 'X-Requested-With' => 'XMLHttpRequest'])->withBody('{"sales":[]}')
            ->post('/offline_sales/receive')->assertStatus(401);

        $this->withSession(['person_id' => $this->createEmployee(grants: [['permission_id' => 'items', 'menu_group' => 'home']]), 'menu_group' => 'home']);

        try {
            $this->assertTrue($this->send($token, '{"sales":[]}')->isRedirect());
        } catch (RedirectException $redirect) {
            $this->assertStringContainsString('no_access', $redirect->getMessage());
        }
    }
}
