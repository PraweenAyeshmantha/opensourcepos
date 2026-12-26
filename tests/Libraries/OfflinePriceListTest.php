<?php

namespace Tests\Libraries;

use App\Libraries\OfflinePriceList;
use App\Libraries\Sale_lib;
use App\Models\Promotion;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testBuild_SaysWhatTheCashierHasToType(): void
    {
        [$serial, $amount, $kitItem, $oneOff, $deposit, $deleted, $stocked] = array_map(fn (int $stock): int => $this->createTestItem($stock), [HAS_NO_STOCK, HAS_NO_STOCK, HAS_NO_STOCK, HAS_NO_STOCK, HAS_NO_STOCK, HAS_NO_STOCK, HAS_STOCK]);
        $this->db->table('items')->update(['is_serialized' => 1], ['item_id' => $serial]);
        $this->db->table('items')->update(['item_type' => ITEM_AMOUNT_ENTRY], ['item_id' => $amount]);
        $this->db->table('items')->update(['item_type' => ITEM_KIT], ['item_id' => $kitItem]);
        $this->db->table('items')->update(['item_type' => ITEM_TEMP], ['item_id' => $oneOff]);
        $this->db->table('items')->update(['unit_price' => '-50.00'], ['item_id' => $deposit]);
        $this->db->table('items')->update(['deleted' => 1], ['item_id' => $deleted]);

        $list = $this->build(['default_sales_discount' => '5', 'default_sales_discount_type' => (string) PERCENT]);

        $this->assertSame(['serial', 'amount', null], array_map(fn (int $itemId): ?string => $this->item($list, $itemId)['ask'], [$serial, $amount, $stocked]));
        $this->assertSame([false, true], [$this->item($list, $kitItem)['listed'], $this->item($list, $stocked)['listed']]);
        $this->assertSame(['-50.00', '0', PERCENT], array_values(array_intersect_key($this->item($list, $deposit), ['price' => 0, 'discount' => 0, 'discount_type' => 0])));
        $this->assertSame([], array_intersect([$oneOff, $deleted], array_column($list['items'], 'id')));
        $this->assertIsNumeric($this->item($list, $stocked)['stock']);

        foreach ([$serial, $amount, $kitItem, $deposit, $stocked] as $itemId) {
            $item = $this->item($list, $itemId);
            $this->assertTrue($this->signerFor($this->device)->isPriceSigned(['item_id' => $itemId, 'listed_at' => self::NOW] + $item, $item['signature']));
        }
    }

    public static function kits(): iterable
    {
        foreach ([PRICE_OPTION_ALL, PRICE_OPTION_KIT, PRICE_OPTION_KIT_STOCK] as $priceOption) {
            foreach ([PRINT_ALL, PRINT_PRICED, PRINT_KIT] as $printOption) {
                foreach ([['0', PERCENT, '0', PERCENT], ['10', PERCENT, '5', PERCENT], ['5', PERCENT, '10', PERCENT], ['130', FIXED, '0', PERCENT], ['20', FIXED, '700', FIXED], ['0', PERCENT, '15', FIXED]] as $discounts) {
                    foreach ([true, false] as $hasOwnItem) {
                        yield "price {$priceOption}, print {$printOption}, discount " . implode(' ', $discounts) . ($hasOwnItem ? ', own item' : '') => [$priceOption, $printOption, $discounts, $hasOwnItem];
                    }
                }
            }
        }
    }

    /**
     * Rings the kit up the way Sales::postAdd() does and expects the same lines offline.
     */
    #[DataProvider('kits')]
    public function testBuild_KitPartsAreWhatTheRegisterAdds(int $priceOption, int $printOption, array $discounts, bool $hasOwnItem): void
    {
        [$kitDiscount, $kitType, $default, $defaultType] = $discounts;
        $own   = $this->createTestItem(HAS_NO_STOCK);
        $parts = [$this->createTestItem(HAS_STOCK), $this->createTestItem(HAS_NO_STOCK), $this->createTestItem(HAS_STOCK)];
        $this->db->table('items')->update(['item_type' => ITEM_KIT, 'unit_price' => '100.00'], ['item_id' => $own]);
        $this->db->table('items')->update(['unit_price' => '25.00'], ['item_id' => $parts[0]]);
        $this->db->table('items')->update(['unit_price' => '60.50'], ['item_id' => $parts[1]]);
        $this->db->table('items')->update(['unit_price' => '0.00'], ['item_id' => $parts[2]]);
        $this->db->table('item_kits')->insert(['name' => 'Hamper', 'description' => '', 'item_id' => $hasOwnItem ? $own : 0, 'kit_discount' => $kitDiscount, 'kit_discount_type' => $kitType, 'price_option' => $priceOption, 'print_option' => $printOption]);
        $kitId = (int) $this->db->insertID();

        foreach ($parts as $sequence => $itemId) {
            $this->db->table('item_kit_items')->insert(['item_kit_id' => $kitId, 'item_id' => $itemId, 'quantity' => $sequence + 1, 'kit_sequence' => $sequence]);
        }

        session()->set('person_id', 1);
        $saleLib = new Sale_lib();
        $saleLib->empty_cart();
        $type     = $kitType;
        $discount = $kitType === $defaultType && $kitDiscount <= $default ? $default : $kitDiscount;

        if ($hasOwnItem) {
            $ownId = (string) $own;
            $saleLib->add_item($ownId, 1, '1', $discount, $type, PRICE_MODE_KIT, $priceOption, $printOption);
        }
        $warning = null;
        $saleLib->add_item_kit('KIT ' . $kitId, 1, (float) $discount, (string) $type, (bool) $priceOption, (bool) $printOption, $warning);
        $online = array_values($saleLib->get_cart());
        $saleLib->empty_cart();

        $kit = array_column($this->build(['default_sales_discount' => $default, 'default_sales_discount_type' => (string) $defaultType])['items'], null, 'id')['KIT ' . $kitId];

        $this->assertFalse($kit['blocked']);
        $this->assertCount(count($online), $kit['parts']);

        foreach ($kit['parts'] as $index => $part) {
            $line = $online[$index];
            $this->assertSame((int) $line['item_id'], $part['id']);
            $this->assertSame([0, 0, 0], [bccomp((string) $line['quantity'], $part['quantity'], 3), bccomp((string) $line['price'], $part['price'], 2), bccomp((string) $line['discount'], $part['discount'], 2)], json_encode([$line, $part]));
            $this->assertSame([(int) $line['discount_type'], (int) $line['print_option'] === PRINT_NO], [$part['discount_type'], $part['hidden']]);
            $this->assertTrue($this->signerFor($this->device)->isPriceSigned(['item_id' => $part['id'], 'listed_at' => self::NOW] + $part, $part['signature']));
        }
    }

    public function testBuild_BlocksAKitWithAPartThatIsGone(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->db->table('item_kits')->insert(['name' => 'Broken', 'description' => '', 'item_id' => 0]);
        $kitId = (int) $this->db->insertID();
        $this->db->table('item_kit_items')->insert(['item_kit_id' => $kitId, 'item_id' => $itemId, 'quantity' => 1, 'kit_sequence' => 1]);
        $blocked = fn (): bool => array_column($this->build()['items'], null, 'id')['KIT ' . $kitId]['blocked'];

        $this->assertFalse($blocked());
        $this->db->table('items')->update(['deleted' => 1], ['item_id' => $itemId]);
        $this->assertTrue($blocked());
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
