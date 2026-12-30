<?php

namespace Tests\Models;

use App\Models\Employee;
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

    public function testSaveValue_GrantsNewLocationOnlyToModuleHolders(): void
    {
        $modules = ['items', 'sales', 'receivings', 'purchase_orders'];
        $holder  = $this->createEmployee(grants: array_map(static fn (string $module): array => ['permission_id' => $module, 'menu_group' => 'home'], $modules));
        $other   = $this->createEmployee(grants: [['permission_id' => 'customers', 'menu_group' => 'home']]);

        $locationId = $this->createLocation('Branch');

        foreach ($modules as $module) {
            $permission = $this->locationPermission($module, $locationId);
            $this->seeInDatabase('grants', ['permission_id' => $permission, 'person_id' => $holder]);
            $this->dontSeeInDatabase('grants', ['permission_id' => $permission, 'person_id' => $other]);
            $this->assertFalse(model(Employee::class)->has_module_grant($module, $other), "{$module} must stay locked");
        }
    }

    public function testSaveValue_RenameKeepsOnlyExistingGrantHolders(): void
    {
        $modules    = ['items', 'sales', 'receivings', 'purchase_orders'];
        $grants     = array_map(static fn (string $module): array => ['permission_id' => $module, 'menu_group' => 'home'], $modules);
        $holder     = $this->createEmployee(grants: $grants);
        $locationId = $this->createLocation('Branch');
        $later      = $this->createEmployee(grants: $grants);
        $renamed    = ['location_name' => 'Renamed_' . bin2hex(random_bytes(4)), 'deleted' => 0];

        $this->assertTrue(model(Stock_location::class)->save_value($renamed, $locationId));

        foreach ($modules as $module) {
            $permission = "{$module}_{$renamed['location_name']}";
            $this->seeInDatabase('grants', ['permission_id' => $permission, 'person_id' => $holder]);
            $this->dontSeeInDatabase('grants', ['permission_id' => $permission, 'person_id' => $later]);
        }
    }
}
