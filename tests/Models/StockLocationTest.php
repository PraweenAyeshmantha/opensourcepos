<?php

namespace Tests\Models;

use App\Models\Stock_location;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\PurchaseOrderFixtureTrait;

/**
 * @internal
 */
final class StockLocationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use EmployeeFixtureTrait;
    use PurchaseOrderFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
    }

    public function testSaveValue_RequiresPurchaseOrdersGrantForTheNewLocation(): void
    {
        $buyer   = $this->createEmployee(grants: [['permission_id' => 'purchase_orders', 'menu_group' => 'home']]);
        $cashier = $this->createEmployee(grants: [['permission_id' => 'sales', 'menu_group' => 'home']]);

        $permission = $this->locationPermission('purchase_orders', $this->createLocation('Shop'));

        $this->seeInDatabase('grants', ['permission_id' => $permission, 'person_id' => $buyer]);
        $this->dontSeeInDatabase('grants', ['permission_id' => $permission, 'person_id' => $cashier]);
    }

    public function testSaveValue_AcceptsRenamedLocationPermission(): void
    {
        $locationId = $this->createLocation('Shop');
        $renamed    = ['location_name' => 'Renamed_' . bin2hex(random_bytes(4)), 'deleted' => 0];

        $this->assertTrue(model(Stock_location::class)->save_value($renamed, $locationId));

        $this->assertSame("purchase_orders_{$renamed['location_name']}", $this->locationPermission('purchase_orders', $locationId));
    }
}
