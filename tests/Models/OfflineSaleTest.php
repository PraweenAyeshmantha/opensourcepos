<?php

namespace Tests\Models;

use App\Libraries\OfflineSaleReader;
use App\Libraries\OfflineSigner;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Enums\Rounding_mode;
use App\Models\OfflineDevice;
use App\Models\OfflineSale;
use App\Models\Sale;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ConcurrentDbRaceTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\OfflineSaleFixtureTrait;

/**
 * @internal
 */
final class OfflineSaleTest extends CIUnitTestCase
{
    use ConcurrentDbRaceTrait;
    use DatabaseBootstrapTrait;
    use DatabaseTestTrait;
    use EmployeeFixtureTrait;
    use ItemFixtureTrait;
    use OfflineSaleFixtureTrait;

    private const LOCATION = 1;
    private const SENDER   = 1;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private object $device;
    private int $cashierId;
    private int $scale;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();

        config(OSPOS::class)->update_settings();
        $this->settings(['currency_decimals' => '2', 'tax_decimals' => '2', 'cash_decimals' => '2', 'cash_rounding_code' => (string) Rounding_mode::HALF_UP, 'tax_included' => '0', 'dinner_table_enable' => '0']);
        $this->scale     = bcscale(4);
        $this->device    = $this->createOfflineDevice();
        $this->cashierId = $this->createEmployee();
        session()->set('person_id', self::SENDER);
    }

    protected function tearDown(): void
    {
        bcscale($this->scale);
        parent::tearDown();
    }

    private function settings(array $settings): void
    {
        config(OSPOS::class)->settings = $settings + config(OSPOS::class)->settings;
    }

    private function receive(array $sale, ?object $device = null): array
    {
        return model(OfflineSale::class)->receive($device ?? $this->device, $sale, self::SENDER);
    }

    private function sale(int $saleId): object
    {
        return $this->db->table('sales')->where('sale_id', $saleId)->get()->getRow();
    }

    private function rowsIn(string $table, array $where = []): int
    {
        return $this->db->table($table)->where($where)->countAllResults();
    }

    public function testReceive_SavesSaleAsItWasMade(): void
    {
        $itemId = $this->createTestItem();
        $lines  = [$this->offlineLine($this->device, $itemId, '3', '100.00', ['taxes' => [['name' => 'VAT', 'percent' => '18.000']]])];
        $this->db->table('item_quantities')->replace(['item_id' => $itemId, 'location_id' => self::LOCATION, 'quantity' => 10]);
        $sale = $this->offlineSale($this->device, $this->cashierId, $lines, '500.00', '146.00');

        $answer = $this->receive($sale);

        $this->assertSame(['saved', []], [$answer['status'], $answer['flags']]);
        $saved = $this->sale($answer['sale_id']);
        $time  = date('Y-m-d H:i:s', $sale['made_at']);
        $this->assertSame([$this->cashierId, $time, $sale['id'], COMPLETED], [(int) $saved->employee_id, $saved->sale_time, $saved->sale_uuid, (int) $saved->sale_status]);
        $this->assertSame(7.0, $this->getItemQuantity($itemId, self::LOCATION));
        $this->assertSame(1, $this->rowsIn('inventory', ['trans_items' => $itemId, 'trans_date' => $time, 'trans_comment' => 'POS ' . $saved->sale_id]));
        $this->assertSame(1, $this->rowsIn('sales_taxes', ['sale_id' => $saved->sale_id, 'sale_tax_amount' => 54]));
        $this->assertSame(1, $this->rowsIn('sales_payments', ['sale_id' => $saved->sale_id, 'payment_amount' => 500, 'cash_refund' => 146, 'employee_id' => $this->cashierId]));

        $record = $this->db->table('offline_sales')->where('sale_uuid', $sale['id'])->get()->getRow();
        $this->assertSame([(int) $saved->sale_id, $sale['number'], $this->cashierId, self::SENDER, $time], [(int) $record->sale_id, $record->offline_number, (int) $record->employee_id, (int) $record->sent_by, $record->made_at]);
        $this->assertSame($sale, json_decode($record->payload, true));
    }

    public function testReceive_SendingAgainSavesNothingNew(): void
    {
        $itemId = $this->createTestItem();
        $sale   = $this->offlineSale($this->device, $this->cashierId, [$this->offlineLine($this->device, $itemId)], '100.00');

        $first  = $this->receive($sale);
        $second = $this->receive($sale);

        $this->assertSame($first, $second);
        $this->assertSame(['stock'], $second['flags']);
        $this->assertSame(1, $this->rowsIn('sales', ['sale_uuid' => $sale['id']]));
        $this->assertSame(-1.0, $this->getItemQuantity($itemId, self::LOCATION));
    }

    public function testReceive_TwoTabsAtOnceSaveOneSale(): void
    {
        $itemId = $this->createTestItem();
        $token  = model(OfflineDevice::class)->register('Race', 1)['token'];
        $device = model(OfflineDevice::class)->findByToken($token);

        for ($round = 0; $round < 3; $round++) {
            $sale    = $this->offlineSale($device, $this->cashierId, [$this->offlineLine($device, $itemId)], '100.00');
            $payload = base64_encode(json_encode($sale));

            $this->assertSame([true, true], $this->raceTwoProcesses('offlineSale', [$token, $payload], [$token, $payload]));
            $this->assertSame(1, $this->rowsIn('sales', ['sale_uuid' => $sale['id']]));
            $this->assertSame(-1.0 - $round, $this->getItemQuantity($itemId, self::LOCATION));
        }
    }

    public function testReceive_LinksSaleAlreadyCompletedOnline(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $sale   = $this->offlineSale($this->device, $this->cashierId, [$this->offlineLine($this->device, $itemId)], '100.00');
        $this->db->table('sales')->insert(['sale_time' => date('Y-m-d H:i:s'), 'employee_id' => $this->cashierId, 'comment' => '', 'sale_status' => COMPLETED, 'sale_uuid' => $sale['id']]);
        $online = (int) $this->db->insertID();

        $answer = $this->receive($sale);

        $this->assertSame(['saved', $online, ['duplicate']], [$answer['status'], $answer['sale_id'], $answer['flags']]);
        $this->assertSame(1, $this->rowsIn('sales', ['sale_uuid' => $sale['id']]));
        $this->assertSame(0, $this->rowsIn('sales_items', ['sale_id' => $online]));
    }

    public static function flaggedSales(): iterable
    {
        $line = static fn (array $change): callable => static function (array $sale) use ($change): array {
            $sale['lines'][0] = $change + $sale['lines'][0];

            return $sale;
        };

        yield 'price changed in the browser' => [static fn (array $sale): array => ['tendered' => '1.00'] + $line(['price' => '1.00'])($sale), ['price']];
        yield 'discount changed in the browser' => [static fn (array $sale): array => ['tendered' => '50.00'] + $line(['discount' => '50'])($sale), ['price']];
        yield 'signature missing' => [$line(['signature' => '']), ['price']];
        yield 'paid too little' => [static fn (array $sale): array => ['tendered' => '99.99'] + $sale, ['total']];
        yield 'wrong change' => [static fn (array $sale): array => ['change' => '10.00'] + $sale, ['total']];
        yield 'clock ahead' => [static fn (array $sale): array => ['made_at' => time() + 86400] + $sale, ['clock']];
        yield 'before the pass' => [static fn (array $sale): array => ['made_at' => time() - 86400] + $sale, ['clock']];
        yield 'pass not ours' => [static fn (array $sale): array => ['pass' => '1.1.1.1.99999999999.' . str_repeat('0', 64)] + $sale, ['pass']];
        yield 'number of another computer' => [static fn (array $sale): array => ['number' => 'T999999-0001'] + $sale, ['number']];
    }

    #[DataProvider('flaggedSales')]
    public function testReceive_SavesAndFlagsSaleToCheck(callable $change, array $flags): void
    {
        $lines = [$this->offlineLine($this->device, $this->createTestItem(HAS_NO_STOCK))];
        $sale  = $change($this->offlineSale($this->device, $this->cashierId, $lines, '100.00'));

        $answer = $this->receive($sale);

        $this->assertSame(['saved', $flags], [$answer['status'], $answer['flags']]);
        $paid = $this->db->table('sales_payments')->select('SUM(payment_amount - cash_refund) AS paid', false)->where('sale_id', $answer['sale_id'])->get()->getRow()->paid;
        $this->assertSame(0, bccomp(bcsub($sale['tendered'], $sale['change']), $paid, 2));
        $this->assertLessThanOrEqual(date('Y-m-d H:i:s'), $this->sale($answer['sale_id'])->sale_time);
    }

    public function testReceive_FlagsExpiredPassAndPriceButKeepsCashier(): void
    {
        $day   = 86400;
        $lines = [$this->offlineLine($this->device, $this->createTestItem(HAS_NO_STOCK), changes: ['listed_at' => time() - 3 * $day])];
        $sale  = $this->offlineSale($this->device, $this->cashierId, $lines, '100.00', changes: ['pass' => $this->signerFor($this->device)->issuePass($this->cashierId, 1, time() - 3 * $day)]);

        $answer = $this->receive($sale);

        $this->assertSame(['pass', 'price'], $answer['flags']);
        $this->assertSame($this->cashierId, (int) $this->sale($answer['sale_id'])->employee_id);
    }

    public function testReceive_FlagsNumberUsedTwiceAndRemovedComputer(): void
    {
        $lines = [$this->offlineLine($this->device, $this->createTestItem(HAS_NO_STOCK))];
        $first = $this->offlineSale($this->device, $this->cashierId, $lines, '100.00');
        $again = $this->offlineSale($this->device, $this->cashierId, $lines, '100.00', changes: ['number' => $first['number']]);

        $saleId = $this->receive($first)['sale_id'];
        $this->assertSame($saleId, model(OfflineSale::class)->findSaleId($first['number']));
        $this->assertSame(['number'], $this->receive($again)['flags']);
        $this->assertNull(model(OfflineSale::class)->findSaleId($first['number']));

        model(OfflineDevice::class)->remove((int) $this->device->device_id);
        $removed = $this->db->table('offline_devices')->where('device_id', $this->device->device_id)->get()->getRow();
        $this->assertSame(['device'], $this->receive($this->offlineSale($this->device, $this->cashierId, $lines, '100.00'), $removed)['flags']);
    }

    public function testReceive_CorrectsComputerClock(): void
    {
        $lines  = [$this->offlineLine($this->device, $this->createTestItem(HAS_NO_STOCK))];
        $madeAt = time() - 1800;
        $sale   = $this->offlineSale($this->device, $this->cashierId, $lines, '100.00', changes: ['made_at' => $madeAt + 7200, 'clock_offset' => -7200]);

        $answer = $this->receive($sale);

        $this->assertSame([], $answer['flags']);
        $this->assertSame(date('Y-m-d H:i:s', $madeAt), $this->sale($answer['sale_id'])->sale_time);
    }

    public function testReceive_HoldsSaleOfUnknownItemUntilItCanBeSaved(): void
    {
        $itemId  = 5_000_000 + random_int(1, 999_999);
        $good    = $this->offlineSale($this->device, $this->cashierId, [$this->offlineLine($this->device, $this->createTestItem(HAS_NO_STOCK))], '100.00');
        $sale    = $this->offlineSale($this->device, $this->cashierId, [$this->offlineLine($this->device, $itemId)], '100.00');
        $before  = $this->rowsIn('sales');

        $answer = $this->receive($sale);

        $this->assertSame(['held', null, 'item'], [$answer['status'], $answer['sale_id'], $answer['reason']]);
        $this->assertSame($before, $this->rowsIn('sales'));
        $this->assertSame(1, $this->rowsIn('offline_sales', ['sale_uuid' => $sale['id'], 'held_reason' => 'item']));
        $this->assertSame('saved', $this->receive($good)['status']);

        $template = $this->db->table('items')->where('item_id', $this->createTestItem(HAS_NO_STOCK))->get()->getRowArray();
        $this->db->table('items')->insert(['item_id' => $itemId, 'item_number' => 'LATE-' . $itemId] + $template);
        $this->assertSame('saved', $this->receive($sale)['status']);
        $this->assertSame(0, $this->rowsIn('offline_sales', ['sale_uuid' => $sale['id'], 'held_reason IS NOT NULL' => null]));
        $this->db->table('items')->where('item_id', $itemId)->update(['deleted' => 1]);
    }

    public function testReceive_RollsBackEverythingWhenSavingFails(): void
    {
        $itemId = $this->createTestItem();
        $sale   = $this->offlineSale($this->device, $this->cashierId, [$this->offlineLine($this->device, $itemId)], '100.00', changes: ['pass' => $this->signerFor($this->device)->issuePass($this->cashierId, 999_999, time() - 7200)]);
        $before = $this->rowsIn('sales');

        $answer = $this->receive($sale);

        $this->assertSame(['held', 'failed'], [$answer['status'], $answer['reason']]);
        $this->assertSame([$before, 0.0], [$this->rowsIn('sales'), $this->getItemQuantity($itemId, self::LOCATION)]);
        $this->assertSame(1, $this->rowsIn('offline_sales', ['sale_uuid' => $sale['id']]));
    }

    public static function unreadableSales(): iterable
    {
        yield 'no lines' => [['lines' => []], 'unreadable_lines'];
        yield 'line is text' => [['lines' => ['x']], 'unreadable_lines'];
        yield 'amount as number' => [['tendered' => 100.0], 'unreadable_payment'];
        yield 'negative amount' => [['tendered' => '-100'], 'unreadable_payment'];
        yield 'more change than cash' => [['change' => '101'], 'unreadable_payment'];
        yield 'time as text' => [['made_at' => 'today'], 'unreadable_time'];
        yield 'number as list' => [['number' => ['T1-0001']], 'unreadable_number'];
    }

    #[DataProvider('unreadableSales')]
    public function testReceive_HoldsSaleItCannotRead(array $change, string $reason): void
    {
        $lines = [$this->offlineLine($this->device, $this->createTestItem(HAS_NO_STOCK))];

        $answer = $this->receive($this->offlineSale($this->device, $this->cashierId, $lines, '100.00', changes: $change));

        $this->assertSame(['held', $reason], [$answer['status'], $answer['reason']]);
    }

    public function testReceive_RefusesWhatTheComputerMustKeep(): void
    {
        $lines = [$this->offlineLine($this->device, $this->createTestItem(HAS_NO_STOCK))];
        $sale  = $this->offlineSale($this->device, $this->cashierId, $lines, '100.00');
        $rows  = $this->rowsIn('offline_sales');

        $this->assertSame(['refused', 'id'], array_values(array_intersect_key($this->receive(['id' => 'x'] + $sale), ['status' => 1, 'reason' => 1])));
        $this->assertSame('version', $this->receive(['v' => 2] + $sale)['reason']);
        $this->assertSame('size', $this->receive(['extra' => str_repeat('x', 300_000)] + $sale)['reason']);
        $this->assertSame($rows, $this->rowsIn('offline_sales'));
    }

    public function testReceive_SavesCashRounding(): void
    {
        $this->settings(['cash_decimals' => '0']);
        $lines = [$this->offlineLine($this->device, $this->createTestItem(HAS_NO_STOCK), '1', '99.60')];

        $answer = $this->receive($this->offlineSale($this->device, $this->cashierId, $lines, '100.00'));

        $this->assertSame([], $answer['flags']);
        $this->assertSame(1, $this->rowsIn('sales_payments', ['sale_id' => $answer['sale_id'], 'payment_type' => lang('Sales.cash_adjustment'), 'payment_amount' => 0.40]));
    }

    /**
     * A label from the shop's scale holds the price, so CloudPOS never signed it. Reading the label again proves it.
     */
    public function testReceive_AcceptsAPriceFromABarcode(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->db->table('items')->update(['item_number' => '54321'], ['item_id' => $itemId]);
        $this->settings(['barcode_formats' => json_encode(['20{I:5}{P:5}'])]);
        $signed = $this->offlineLine($this->device, $itemId, '1', '100.00', ['discount' => '10']);
        $line   = static fn (array $changes): array => $changes + ['price' => '250', 'barcode' => '205432100250', 'listed_price' => '100.00', 'listed_discount' => '10'] + $signed;
        $flags  = fn (array $line, string $paid): array => $this->receive($this->offlineSale($this->device, $this->cashierId, [$line], $paid))['flags'];

        $this->assertSame([], $flags($line([]), '225.00'));
        $this->assertSame(['price'], $flags($line(['price' => '25']), '22.50'));
        $this->assertSame(['price'], $flags($line(['discount' => '50']), '125.00'));
        $this->assertSame(['price'], $flags($line(['barcode' => '209999900250']), '225.00'));
        $this->assertSame(['price'], $flags($line(['listed_discount' => '90', 'discount' => '90']), '25.00'));
        $this->assertSame('held', $this->receive($this->offlineSale($this->device, $this->cashierId, [$line(['barcode' => ['x']])], '225.00'))['status']);
    }

    public function testReceive_KeepsSerialNumberAndHiddenPart(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $lines  = [
            $this->offlineLine($this->device, $itemId) + ['serial' => 'SN <1> & 2'],
            $this->offlineLine($this->device, $itemId, '2', '0.00') + ['hidden' => true],
        ];

        $answer = $this->receive($this->offlineSale($this->device, $this->cashierId, $lines, '100.00'));

        $this->assertSame(['saved', []], [$answer['status'], $answer['flags']]);
        $saved = $this->db->table('sales_items')->select('serialnumber, print_option')->where('sale_id', $answer['sale_id'])->orderBy('line')->get()->getResultArray();
        $this->assertSame([['SN <1> & 2', PRINT_YES], ['', PRINT_NO]], array_map(static fn (array $line): array => [$line['serialnumber'], (int) $line['print_option']], $saved));
        $this->assertSame('held', $this->receive($this->offlineSale($this->device, $this->cashierId, [['serial' => str_repeat('x', 31)] + $lines[0]], '100.00'))['status']);
    }

    public function testReceive_GivesMoneyBackForAnItemBelowZero(): void
    {
        [$item, $bottle] = [$this->createTestItem(HAS_NO_STOCK), $this->createTestItem(HAS_NO_STOCK)];
        $lines           = [$this->offlineLine($this->device, $item), $this->offlineLine($this->device, $bottle, '2', '-15.00')];

        $answer = $this->receive($this->offlineSale($this->device, $this->cashierId, $lines, '100.00', '30.00'));

        $this->assertSame(['saved', []], [$answer['status'], $answer['flags']]);
        $this->assertSame(1, $this->rowsIn('sales_items', ['sale_id' => $answer['sale_id'], 'item_id' => $bottle, 'item_unit_price' => -15]));
    }

    /**
     * Only amount-entry items may be sold for what the cashier typed, and typing it is nothing to check.
     */
    public function testReceive_AcceptsATypedPriceOnlyWhereItBelongs(): void
    {
        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $signed = $this->offlineLine($this->device, $itemId, '1', '0.00', ['discount' => '10']);
        $line   = static fn (array $changes = []): array => $changes + ['price' => '500.00', 'typed' => true, 'listed_price' => '0.00', 'listed_discount' => '10'] + $signed;
        $flags  = fn (array $line, string $paid): array => $this->receive($this->offlineSale($this->device, $this->cashierId, [$line], $paid))['flags'];

        $this->assertSame(['price'], $flags($line(), '450.00'));
        $this->db->table('items')->update(['item_type' => ITEM_AMOUNT_ENTRY], ['item_id' => $itemId]);
        $toCheck = model(OfflineSale::class)->countToCheck();
        $this->assertSame([], $flags($line(), '450.00'));
        $this->assertSame($toCheck, model(OfflineSale::class)->countToCheck());
        $this->assertSame(1, $this->rowsIn('offline_sales', ["payload LIKE '%\"typed\":true%'" => null, 'flags' => '', 'device_id' => $this->device->device_id]));
        $this->assertSame(['price'], $flags($line(['discount' => '50']), '250.00'));
        $this->assertSame(['price', 'total'], $flags($line(['price' => '-500.00']), '0'));
    }

    public function testReceive_AddsOneOffItem(): void
    {
        $this->settings(['default_tax_1_name' => 'VAT', 'default_tax_1_rate' => '18', 'default_tax_2_name' => '', 'default_tax_2_rate' => '']);
        $taxes = [['name' => 'VAT', 'percent' => '18.000']];
        $line  = ['item_id' => 0, 'one_off' => true, 'name' => 'Gift "wrapping"', 'quantity' => '1', 'price' => '200.00', 'discount' => '0', 'discount_type' => PERCENT, 'taxes' => $taxes, 'listed_at' => time() - 3600, 'signature' => ''];
        $sell  = fn (array $changes = [], string $paid = '236.00'): array => $this->receive($this->offlineSale($this->device, $this->cashierId, [$changes + $line], $paid));

        // Like online, it takes somebody who may add items.
        $this->db->table('grants')->where(['person_id' => $this->cashierId, 'permission_id' => 'items'])->delete();
        $this->assertSame(['price'], $sell()['flags']);
        $this->db->table('grants')->insert(['person_id' => $this->cashierId, 'permission_id' => 'items', 'menu_group' => 'home']);

        $sale   = $this->offlineSale($this->device, $this->cashierId, [$line], '236.00');
        $answer = $this->receive($sale);
        $items  = $this->rowsIn('items', ['item_type' => ITEM_TEMP]);

        $this->assertSame(['saved', []], [$answer['status'], $answer['flags']]);
        $this->assertSame($answer, $this->receive($sale));
        $this->assertSame($items, $this->rowsIn('items', ['item_type' => ITEM_TEMP]));
        $sold = $this->db->table('sales_items')->where('sale_id', $answer['sale_id'])->get()->getRow();
        $this->assertSame(['Gift "wrapping"', 0], [$sold->sale_item_name, bccomp($sold->item_unit_price, '200', 2)]);
        $this->assertSame(1, $this->rowsIn('items', ['item_id' => $sold->item_id, 'item_type' => ITEM_TEMP, 'stock_type' => HAS_NO_STOCK, 'deleted' => 0]));
        $this->assertSame(1, $this->rowsIn('sales_taxes', ['sale_id' => $answer['sale_id'], 'sale_tax_amount' => 36]));
        $this->assertSame('1', (string) model(OfflineSale::class)->latest(1)[0]->has_one_off);

        $this->assertSame(['price'], $sell(['taxes' => []], '200.00')['flags']);
        $this->assertSame('held', $sell(['name' => ' '])['status']);
        $this->assertSame('held', $sell(['item_id' => 5])['status']);
    }

    public function testRetryAndCheck_FinishWhatNeedsAttention(): void
    {
        $before = model(OfflineSale::class)->countToCheck();
        $line   = $this->offlineLine($this->device, 4_000_001);
        $this->assertSame('held', $this->receive($this->offlineSale($this->device, $this->cashierId, [$line], '100.00'))['status']);
        $id = (int) model(OfflineSale::class)->latest(1)[0]->offline_sale_id;

        $this->assertFalse(model(OfflineSale::class)->markChecked($id, self::SENDER));
        $this->assertSame('held', model(OfflineSale::class)->retry($id, self::SENDER)['status']);

        $itemId = $this->createTestItem(HAS_NO_STOCK);
        $this->db->table('items')->update(['item_id' => 4_000_001], ['item_id' => $itemId]);
        $this->assertSame('saved', model(OfflineSale::class)->retry($id, self::SENDER)['status']);
        $this->assertNull(model(OfflineSale::class)->retry($id, self::SENDER));
        $this->assertSame($before, model(OfflineSale::class)->countToCheck());

        $this->receive($this->offlineSale($this->device, $this->cashierId, [$this->offlineLine($this->device, 4_000_001)], '1.00'));
        $this->assertSame($before + 1, model(OfflineSale::class)->countToCheck());
        $id = (int) model(OfflineSale::class)->latest(1)[0]->offline_sale_id;
        $this->assertTrue(model(OfflineSale::class)->markChecked($id, self::SENDER));
        $this->assertFalse(model(OfflineSale::class)->markChecked($id, self::SENDER));
        $this->assertSame($before, model(OfflineSale::class)->countToCheck());
    }

    public function testReceive_WorksWithTablesOn(): void
    {
        $this->settings(['dinner_table_enable' => '1']);
        $lines = [$this->offlineLine($this->device, $this->createTestItem(HAS_NO_STOCK))];

        $this->assertSame('saved', $this->receive($this->offlineSale($this->device, $this->cashierId, $lines, '100.00'))['status']);
    }

    /**
     * The server's offline total must be the online register's total, whatever the shop's settings are.
     */
    public function testAmounts_MatchOnlineRegister(): void
    {
        mt_srand(20261225);
        $rates = [];

        for ($i = 0; $i < 6; $i++) {
            $itemId         = $this->createTestItem(HAS_NO_STOCK);
            $rates[$itemId] = array_slice([['name' => 'SSCL', 'percent' => '2.500'], ['name' => 'VAT', 'percent' => '18.000']], 0, $i % 3);
            foreach ($rates[$itemId] as $tax) {
                $this->db->table('items_taxes')->insert(['item_id' => $itemId] + $tax);
            }
        }

        session()->remove(['sales_customer', 'sales_payments']);

        for ($cart = 0; $cart < 400; $cart++) {
            $this->settings([
                'tax_included'       => (string) ($cart % 2),
                'currency_decimals'  => (string) [2, 0, 3][$cart % 3],
                'tax_decimals'       => (string) [2, 4][intdiv($cart, 6) % 2],
                'cash_decimals'      => (string) [2, 0][intdiv($cart, 12) % 2],
                'cash_rounding_code' => (string) [Rounding_mode::HALF_UP, Rounding_mode::HALF_FIVE, Rounding_mode::ROUND_DOWN][intdiv($cart, 24) % 3],
            ]);
            bcscale(max(2, totals_decimals() + tax_decimals()));
            $lines = [];

            for ($n = 1, $count = mt_rand(1, 6); $n <= $count; $n++) {
                $itemId = array_rand($rates);
                $fixed  = mt_rand(0, 1);
                $price  = number_format(mt_rand(1, 500000) / 100, 2, '.', '');
                $lines[$n] = [
                    'item_id'       => $itemId,
                    'line'          => $n,
                    'quantity'      => mt_rand(0, 1) ? (string) mt_rand(1, 20) : number_format(mt_rand(1, 9999) / 1000, 3, '.', ''),
                    'price'         => $price,
                    'discount'      => $fixed ? number_format((float) $price * mt_rand(0, 50) / 100, 2, '.', '') : (string) mt_rand(0, 100),
                    'discount_type' => $fixed ? FIXED : PERCENT,
                    'stock_type'    => HAS_NO_STOCK,
                    'bill_discount' => '0',
                    'taxes'         => $rates[$itemId],
                ];
            }

            $saleLib = new Sale_lib();
            session()->set(['sales_cart' => $lines, 'sales_mode' => 'sale']);
            $saleLib->reset_cash_rounding();
            $taxes  = (new Tax_lib())->get_taxes($lines);
            $online = $saleLib->get_totals($taxes[0]);

            $offline = (new OfflineSaleReader())->amounts($lines);

            $this->assertSame(0, bccomp($online['total'], $offline['total'], 6), "cart {$cart}");
            $this->assertSame(0, bccomp((string) $online['cash_total'], (string) $offline['cash_total'], 6), "cart {$cart}");
            $this->assertEquals($taxes, $offline['taxes'], "cart {$cart}");
        }
        session()->remove(['sales_cart', 'sales_mode', 'cash_rounding', 'cash_mode']);
    }

    public function testSigner_AcceptsOnlyItsOwnPassAndPrices(): void
    {
        $signer = $this->signerFor($this->device);
        $other  = $this->signerFor($this->createOfflineDevice('Counter 2'));
        $now    = 1_800_000_000;
        $pass   = $signer->issuePass(7, 3, $now, $now + 600);
        $line   = $this->offlineLine($this->device, 5);

        $this->assertSame(['employee_id' => 7, 'location_id' => 3, 'issued_at' => $now, 'expires_at' => $now + 600], $signer->readPass($pass));
        $this->assertSame($now + 86400, $signer->readPass($signer->issuePass(7, 3, $now, $now + 999_999))['expires_at']);
        $this->assertNull($other->readPass($pass));
        $this->assertNull($signer->readPass(str_replace('.7.', '.1.', $pass)));
        $this->assertTrue($signer->isPriceSigned($line, $line['signature']));
        $this->assertFalse($other->isPriceSigned($line, $line['signature']));
        $this->assertFalse($signer->isPriceSigned(['taxes' => [['name' => 'VAT', 'percent' => '0']]] + $line, $line['signature']));
        $this->assertSame(OfflineSigner::MAX_HOURS, 24);
    }

    public function testIsValidReceipt_AcceptsOfflineNumber(): void
    {
        $sale   = $this->offlineSale($this->device, $this->cashierId, [$this->offlineLine($this->device, $this->createTestItem(HAS_NO_STOCK))], '100.00');
        $saleId = $this->receive($sale)['sale_id'];
        $number = strtolower($sale['number']);

        $this->assertTrue(model(Sale::class)->isValidReceipt($number));
        $this->assertSame('POS ' . $saleId, $number);

        $unknown = 'T999999-1';
        $this->assertFalse(model(Sale::class)->isValidReceipt($unknown));
    }

    public function testNewUuid_IsAcceptedAsId(): void
    {
        $uuid = Sale::newUuid();
        $this->assertTrue(Sale::isUuid($uuid));
        $this->assertSame('4', $uuid[14]);
        $this->assertNotSame($uuid, Sale::newUuid());
        $this->assertFalse(Sale::isUuid($uuid . "\n"));
    }
}
