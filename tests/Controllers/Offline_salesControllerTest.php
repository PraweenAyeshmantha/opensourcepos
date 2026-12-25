<?php

namespace Tests\Controllers;

use App\Libraries\CloudposPlan;
use App\Models\Appconfig;
use App\Models\OfflineDevice;
use App\Models\OfflineSale;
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

    private function signIn(array $extra = []): int
    {
        $personId = $this->createEmployee(grants: array_merge(self::SALES, $extra));
        $this->withSession(['person_id' => $personId, 'menu_group' => 'home']);

        return $personId;
    }

    private function catalog(string $token, string $query = ''): array
    {
        $response = $this->withHeaders(['X-Offline-Device' => $token])->get('/offline_sales/catalog' . $query);
        $response->assertStatus(200);

        return json_decode($response->getJSON(), true);
    }

    private function settings(array $settings): void
    {
        model(Appconfig::class)->batch_save($settings);
    }

    public function testCatalog_GivesPricesAndAPassForTheSignedInEmployee(): void
    {
        $this->settings(['offline_enabled' => '1']);
        $personId = $this->signIn();
        $itemId   = $this->createTestItem(HAS_NO_STOCK);
        $token    = model(OfflineDevice::class)->register('Till', 1)['token'];
        $device   = model(OfflineDevice::class)->findByToken($token);

        $list = $this->catalog($token);

        $pass = $this->signerFor($device)->readPass($list['pass']);
        $this->assertSame([$personId, 1], [$pass['employee_id'], $pass['location_id']]);
        $this->assertSame($list['now'] + 86400, $list['expires_at']);
        $this->assertContains($itemId, array_column($list['items'], 'id'));
        $this->assertSame($device->code, $list['device']['code']);
        $this->assertNotNull(model(OfflineDevice::class)->findByToken($token)->ready_at);
        $this->assertNull($this->catalog($token, "?version={$list['version']}&listed_at={$list['listed_at']}")['items']);

        // What the computer was given is accepted back without anything to check.
        $item = array_column($list['items'], null, 'id')[$itemId];
        $line = ['item_id' => $itemId, 'quantity' => '1', 'listed_at' => $list['listed_at']] + array_intersect_key($item, array_flip(['price', 'discount', 'discount_type', 'taxes', 'signature']));
        $sale = $this->offlineSale($device, $personId, [$line], $item['price'], '0', ['pass' => $list['pass'], 'made_at' => time()]);
        $this->assertSame([], json_decode($this->send($token, json_encode(['sales' => [$sale]]))->getJSON(), true)['results'][0]['flags']);
    }

    public function testCatalog_PassEndsWhenThePlanLocks(): void
    {
        $this->settings(['offline_enabled' => '1']);
        $this->signIn();
        $token = model(OfflineDevice::class)->register('Till', 1)['token'];
        $lock  = time() + 7200;
        CloudposPlan::useForTesting(CloudposPlan::fromArray(['kind' => 'trial', 'seat_limit' => 1, 'access_ends_at' => date(DATE_ATOM, $lock - 3600), 'grace_ends_at' => date(DATE_ATOM, $lock)]));

        try {
            $this->assertSame($lock, $this->catalog($token)['expires_at']);
        } finally {
            CloudposPlan::useForTesting(null);
        }
    }

    public function testCatalog_SaysWhenThisComputerMayNotSell(): void
    {
        $this->signIn();
        $device = model(OfflineDevice::class)->register('Till', 1);

        $this->settings(['offline_enabled' => '0']);
        $this->assertSame(['off' => 'disabled'], $this->catalog($device['token']));
        $this->settings(['offline_enabled' => '1', 'use_destination_based_tax' => '1']);
        $this->assertSame(['off' => 'tax'], $this->catalog($device['token']));
        $this->settings(['use_destination_based_tax' => '0']);
        model(OfflineDevice::class)->remove($device['device_id']);
        $this->assertSame(['off' => 'removed'], $this->catalog($device['token']));
        $this->withHeaders(['X-Offline-Device' => 'unknown'])->get('/offline_sales/catalog')->assertStatus(403);
    }

    public function testWorker_MayServeTheWholeShopWithoutTouchingTheSession(): void
    {
        $response = $this->get('/offline_sales/worker');

        $response->assertStatus(200);
        $response->assertHeader('Service-Worker-Allowed', parse_url(base_url(), PHP_URL_PATH));
        $this->assertStringContainsString('javascript', $response->response()->getHeaderLine('Content-Type'));
        $this->assertStringContainsString("addEventListener('fetch'", (string) $response->response()->getBody());
    }

    public function testPing_TellsWhetherTheEmployeeIsSignedIn(): void
    {
        $this->withSession([])->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get('/offline_sales/ping')->assertStatus(401);
        $this->signIn();
        $this->get('/offline_sales/ping')->assertStatus(200);
    }

    public function testList_NeedsItsOwnPermission(): void
    {
        $this->signIn();

        foreach (['get' => 'offline_sales', 'post' => 'offline_sales/check/1'] as $method => $path) {
            try {
                $this->assertTrue($this->{$method}($path)->isRedirect());
            } catch (RedirectException $redirect) {
                $this->assertStringContainsString('no_access', $redirect->getMessage());
            }
        }
    }

    public function testList_ShowsFlagsAndMarksThemChecked(): void
    {
        $this->signIn([['permission_id' => 'sales_offline', 'menu_group' => '--']]);
        $device = $this->createOfflineDevice('<b>Till</b>');
        $sale   = $this->offlineSale($device, $this->createEmployee(), [$this->offlineLine($device, $this->createTestItem(HAS_NO_STOCK))], '1.00');
        model(OfflineSale::class)->receive($device, $sale, 1);
        $id = (int) model(OfflineSale::class)->latest(1)[0]->offline_sale_id;

        $page = (string) $this->get('/offline_sales')->response()->getBody();
        $this->assertStringContainsString($sale['number'], $page);
        $this->assertStringContainsString(lang('Offline.flag_total'), $page);
        $this->assertStringContainsString('&lt;b&gt;Till', $page);
        $this->assertStringContainsString("offline_sales/check/{$id}", $page);

        $this->post("/offline_sales/check/{$id}")->assertRedirect();
        $this->assertStringNotContainsString("offline_sales/check/{$id}\"", (string) $this->get('/offline_sales')->response()->getBody());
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
