<?php

namespace Tests\Controllers;

use App\Models\Promotion;
use CodeIgniter\Database\Config;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\OSPOS;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\ItemFixtureTrait;

class PromotionsControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use EmployeeFixtureTrait;
    use FeatureTestTrait;
    use ItemFixtureTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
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
        config(OSPOS::class)->update_settings();
        Database::connect()->table('promotion_items')->truncate();
        Database::connect()->table('promotion_categories')->truncate();
        Database::connect()->table('promotions')->truncate();
        $employeeId = $this->createEmployee(grants: [
            ['permission_id' => 'items', 'menu_group' => 'home'],
            ['permission_id' => 'items_stock', 'menu_group' => 'home'],
        ]);
        $this->withSession(['person_id' => $employeeId, 'menu_group' => 'home']);
    }

    public function testGetIndex_AcceptsItemsEmployeeAndEscapesNames(): void
    {
        $itemId = $this->createTestItem();
        Database::connect()->table('items')->where('item_id', $itemId)->update(['name' => '<script>alert(1)</script>']);
        $response = $this->get('/promotions');
        $response->assertStatus(200);
        $body = (string) $response->getBody();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
    }

    public function testPostCreate_AcceptsMultipleItems(): void
    {
        $first = $this->createTestItem();
        $second = $this->createTestItem();
        $postData = ['name' => 'Batch', 'percent' => '10', 'target_type' => 'items', 'targets' => [(string) $first, (string) $second]];
        $preview = $this->post('/promotions/create', $postData);
        $preview->assertStatus(200);
        $this->assertStringContainsString('Review promotion', (string) $preview->getBody());
        $this->assertSame(0, Database::connect()->table('promotions')->countAllResults());
        $this->post('/promotions/create', $postData + ['confirmed' => '1']);
        $promotion = model(Promotion::class);
        $this->assertSame('10.0000', $promotion->findPercent($first, 'Test Category', '2026-12-06'));
        $this->assertSame('10.0000', $promotion->findPercent($second, 'Test Category', '2026-12-06'));
    }

    public function testPostCreate_RejectsInvalidPercentage(): void
    {
        $itemId = $this->createTestItem();
        $this->post('/promotions/create', ['name' => 'Batch', 'percent' => '101', 'target_type' => 'items', 'targets' => [(string) $itemId]]);
        $this->assertSame(0, Database::connect()->table('promotions')->countAllResults());
    }

    public function testPostCreate_AcceptsPointsWithoutDiscount(): void
    {
        $itemId = $this->createTestItem();
        $post   = ['name' => 'Points', 'percent' => '', 'bonus_points' => '20', 'target_type' => 'items', 'targets' => [(string) $itemId]];
        $preview = (string) $this->post('/promotions/create', $post)->getBody();
        $this->assertStringContainsString('+20 points', $preview);
        $this->assertStringContainsString('name="bonus_points" value="20"', $preview);

        foreach (['0', '-1', '1.234', 'many', '100000'] as $points) {
            $this->post('/promotions/create', ['bonus_points' => $points, 'confirmed' => '1'] + $post);
        }
        $this->assertSame(0, Database::connect()->table('promotions')->countAllResults());

        $this->post('/promotions/create', $post + ['confirmed' => '1']);
        $this->assertEquals([$itemId => 20.0], model(Promotion::class)->bonusPoints([$itemId], date('Y-m-d')));
        $this->assertStringContainsString('+20 points', (string) $this->get('/promotions')->getBody());
    }

    public function testPostCreate_RejectsUnrecognisedItem(): void
    {
        $this->post('/promotions/create', ['name' => 'Batch', 'percent' => '10', 'target_type' => 'items', 'targets' => ['999999999']]);
        $this->assertSame(0, Database::connect()->table('promotions')->countAllResults());
    }

    public function testPostDeactivate_RejectsFurtherMatching(): void
    {
        $itemId = $this->createTestItem();
        $this->post('/promotions/create', ['name' => 'Batch', 'percent' => '10', 'target_type' => 'items', 'targets' => [(string) $itemId], 'confirmed' => '1']);
        $promotion = model(Promotion::class);
        $id = (int) $promotion->first()['id'];
        $this->post('/promotions/deactivate/' . $id);
        $this->assertNull($promotion->findPercent($itemId, 'Test Category', '2026-12-06'));
    }

    public function testGetDetails_AcceptsExistingPromotionAndShowsItsItems(): void
    {
        $itemId = $this->createTestItem();
        Database::connect()->table('items')->where('item_id', $itemId)->update(['name' => 'Selected synthetic item']);
        $promotion = model(Promotion::class);
        $this->assertTrue($promotion->createWithTargets('Offer', '10', null, null, 'items', [(string) $itemId], 1));
        $id = (int) $promotion->getInsertID();

        $response = $this->get('/promotions/details/' . $id);

        $response->assertStatus(200);
        $this->assertStringContainsString('Selected synthetic item', (string) $response->getBody());
    }

    public function testGetEdit_AcceptsExistingPromotionAndPrefillsForm(): void
    {
        $itemId = $this->createTestItem();
        $promotion = model(Promotion::class);
        $promotion->createWithTargets('Weekend <offer>', '12.5', '2026-12-01', null, 'items', [(string) $itemId], 1);
        $id = (int) $promotion->getInsertID();

        $response = $this->get('/promotions/edit/' . $id);

        $response->assertStatus(200);
        $body = (string) $response->getBody();
        $this->assertStringContainsString('promotions/update/' . $id, $body);
        $this->assertStringContainsString('value="Weekend &lt;offer&gt;"', $body);
        $this->assertStringContainsString('value="12.5"', $body);
        $this->assertStringContainsString('value="2026-12-01"', $body);
        $this->assertStringContainsString('<option value="items" selected>', $body);
        $this->assertStringContainsString('value="' . $itemId . '" checked', $body);
    }

    public function testGetEdit_RejectsUnknownPromotion(): void
    {
        $this->expectException(PageNotFoundException::class);
        $this->get('/promotions/edit/999999');
    }

    public function testPostUpdate_AcceptsChangesAfterConfirmation(): void
    {
        $first = $this->createTestItem();
        $second = $this->createTestItem();
        $promotion = model(Promotion::class);
        $promotion->createWithTargets('Batch', '10', null, null, 'items', [(string) $first], 1);
        $id = (int) $promotion->getInsertID();
        $postData = ['name' => 'Renamed', 'percent' => '25', 'target_type' => 'items', 'targets' => [(string) $second]];

        $preview = $this->post('/promotions/update/' . $id, $postData);
        $preview->assertStatus(200);
        $this->assertStringContainsString('promotions/update/' . $id, (string) $preview->getBody());
        $this->assertSame('Batch', $promotion->find($id)['name']);

        $this->post('/promotions/update/' . $id, $postData + ['confirmed' => '1']);

        $this->assertSame('Renamed', $promotion->find($id)['name']);
        $this->assertSame(1, Database::connect()->table('promotions')->countAllResults());
        $this->assertNull($promotion->findPercent($first, 'Test Category', '2026-12-06'));
        $this->assertSame('25.0000', $promotion->findPercent($second, 'Test Category', '2026-12-06'));
    }

    public function testPostUpdate_RejectsInvalidPercentage(): void
    {
        $itemId = $this->createTestItem();
        $promotion = model(Promotion::class);
        $promotion->createWithTargets('Batch', '10', null, null, 'items', [(string) $itemId], 1);
        $id = (int) $promotion->getInsertID();

        $this->post('/promotions/update/' . $id, ['name' => 'Batch', 'percent' => '0', 'target_type' => 'items', 'targets' => [(string) $itemId], 'confirmed' => '1']);

        $this->assertSame('10.0000', $promotion->findPercent($itemId, 'Test Category', '2026-12-06'));
    }

    public function testPostUpdate_RejectsUnknownPromotion(): void
    {
        $itemId = $this->createTestItem();
        $this->expectException(PageNotFoundException::class);
        $this->post('/promotions/update/999999', ['name' => 'Batch', 'percent' => '10', 'target_type' => 'items', 'targets' => [(string) $itemId], 'confirmed' => '1']);
    }

    public function testGetDetails_RejectsUnknownPromotion(): void
    {
        $this->expectException(PageNotFoundException::class);
        $this->get('/promotions/details/999999');
    }
}
