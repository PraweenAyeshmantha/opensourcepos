<?php

namespace Tests\Libraries;

use App\Libraries\OfflinePriceList;
use App\Models\Promotion;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\OfflineSaleFixtureTrait;

/**
 * @internal
 */
final class OfflinePriceListTest extends CIUnitTestCase
{
    use DatabaseBootstrapTrait;
    use DatabaseTestTrait;
    use ItemFixtureTrait;
    use OfflineSaleFixtureTrait;

    private const NOW = 1_800_000_000;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private object $device;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
        config(OSPOS::class)->update_settings();
        $this->device = $this->createOfflineDevice();
    }

    private function build(array $settings = [], string $version = '', int $listedAt = 0, int $now = self::NOW): array
    {
        return (new OfflinePriceList($settings + config(OSPOS::class)->settings))->build($this->signerFor($this->device), 1, $now, $version, $listedAt);
    }

    private function item(array $list, int $itemId): array
    {
        return array_column($list['items'], null, 'id')[$itemId];
    }

    public function testBuild_SignsWhatTheServerAcceptsBack(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->db->table('items')->update(['unit_price' => '120.50', 'item_number' => 'ABC-1'], ['item_id' => $itemId]);
        $this->db->table('items_taxes')->insert(['item_id' => $itemId, 'name' => 'VAT', 'percent' => '18.000']);

        // Through JSON, as the browser receives and returns it.
        $item = $this->item(json_decode(json_encode($this->build()), true), $itemId);

        $this->assertSame('120.50', $item['price']);
        $this->assertSame('ABC-1', $item['number']);
        $this->assertNull($item['stock']);
        $this->assertSame([['name' => 'VAT', 'percent' => '18.000']], $item['taxes']);
        $line = ['item_id' => $item['id'], 'listed_at' => self::NOW] + $item;
        $this->assertTrue($this->signerFor($this->device)->isPriceSigned($line, $item['signature']));
        $this->assertFalse($this->signerFor($this->device)->isPriceSigned(['price' => '1.00'] + $line, $item['signature']));
    }

    public function testBuild_UsesTheDiscountTheRegisterWouldUse(): void
    {
        [$own, $category, $none] = [$this->createTestItem(HAS_NO_STOCK), $this->createTestItem(HAS_NO_STOCK), $this->createTestItem(HAS_NO_STOCK)];
        $this->db->table('items')->whereIn('item_id', [$own, $category])->update(['category' => 'Offline promo']);
        $promotions = model(Promotion::class);
        $promotions->createWithTargets('Category', '30.00', null, null, 'categories', ['Offline promo'], 1);
        $promotions->createWithTargets('Item', '10.00', null, null, 'items', [$own], 1);
        $promotions->createWithTargets('Over', '90.00', null, '2001-01-01', 'items', [$none], 1);

        $list = $this->build(['default_sales_discount' => '5', 'default_sales_discount_type' => (string) PERCENT]);

        foreach ([$own => '10', $category => '30', $none => '5'] as $itemId => $percent) {
            $found = $promotions->findPercent($itemId, $itemId === $none ? '' : 'Offline promo', date('Y-m-d'));
            $this->assertSame(0, bccomp($percent, $found ?? '5', 4));
            $this->assertSame(0, bccomp($percent, $this->item($list, $itemId)['discount'], 4), "item {$itemId}");
            $this->assertSame(PERCENT, $this->item($list, $itemId)['discount_type']);
        }

        $fixed = $this->item($this->build(['default_sales_discount' => '5000', 'default_sales_discount_type' => (string) FIXED]), $none);
        $this->assertSame([$fixed['price'], FIXED], [$fixed['discount'], $fixed['discount_type']]);
    }

    public function testBuild_ListsItemsThatCannotBeSoldWithoutASignature(): void
    {
        [$serial, $deleted, $stocked] = [$this->createTestItem(HAS_NO_STOCK), $this->createTestItem(HAS_NO_STOCK), $this->createTestItem(HAS_STOCK)];
        $this->db->table('items')->update(['is_serialized' => 1], ['item_id' => $serial]);
        $this->db->table('items')->update(['deleted' => 1], ['item_id' => $deleted]);

        $list = $this->build();

        $this->assertTrue($this->item($list, $serial)['blocked']);
        $this->assertArrayNotHasKey('signature', $this->item($list, $serial));
        $this->assertNotContains($deleted, array_column($list['items'], 'id'));
        $this->assertFalse($this->item($list, $stocked)['blocked']);
        $this->assertIsNumeric($this->item($list, $stocked)['stock']);
    }

    public function testBuild_SendsTheListAgainOnlyWhenNeeded(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $list   = $this->build();

        $same = $this->build([], $list['version'], self::NOW, self::NOW + 300);
        $this->assertNull($same['items']);
        $this->assertNull($same['settings']);
        $this->assertSame(self::NOW, $same['listed_at']);

        $this->assertSame(self::NOW + 3600, $this->build([], $list['version'], self::NOW, self::NOW + 3600)['listed_at']);
        $this->assertNotNull($this->build([], $list['version'], self::NOW + 999_999)['items']);

        $this->db->table('items')->update(['unit_price' => '7.00'], ['item_id' => $itemId]);
        $this->assertSame('7.00', $this->item($this->build([], $list['version'], self::NOW, self::NOW + 300), $itemId)['price']);
    }

    public function testBuild_SendsNothingSecret(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->db->table('items')->update(['cost_price' => '31.4159'], ['item_id' => $itemId]);
        $list = $this->build(['smtp_pass' => 'secret-mail-password']);

        $this->assertStringNotContainsString('31.41', json_encode($list['items']));
        $this->assertStringNotContainsString('secret-mail-password', json_encode($list));
        $this->assertNotContains('', array_map(trim(...), $list['settings']['texts']));
        $this->assertSame('Offline', $list['settings']['texts']['offline']);
    }

    public function testBlockedReason_DestinationTax(): void
    {
        $this->assertSame('tax', (new OfflinePriceList(['use_destination_based_tax' => '1'] + config(OSPOS::class)->settings))->blockedReason());
        $this->assertNull((new OfflinePriceList(['use_destination_based_tax' => '0'] + config(OSPOS::class)->settings))->blockedReason());
    }
}
