<?php

namespace Tests\Libraries;

use App\Libraries\Barcode_lib;
use App\Libraries\OfflinePriceList;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\ItemFixtureTrait;
use Tests\Support\OfflineSaleFixtureTrait;

/**
 * Keeps the offline receipt equal to the normal one. tests/JavaScript/offlineReceipts.json holds sales with the receipt
 * that Views/sales/receipt_default.php or receipt_short.php made of them, and tests/JavaScript/offlineReceipt.test.cjs
 * writes the same receipts in JavaScript. After a wanted change in a view, change js/offline/receipt.js as well and run
 * this test with OFFLINE_RECEIPTS_FILE set to write the file again.
 *
 * @internal
 */
final class OfflineReceiptsTest extends CIUnitTestCase
{
    use DatabaseBootstrapTrait;
    use DatabaseTestTrait;
    use ItemFixtureTrait;
    use OfflineSaleFixtureTrait;

    private const FILE    = ROOTPATH . 'tests/JavaScript/offlineReceipts.json';
    private const CASES   = 60;
    private const SHOWN   = ['company_name', 'taxes', 'tax_ind', 'total_discount', 'description', 'serialnumber'];
    private const LOCALES = ['en-US', 'en-IN', 'ta-LK', 'si-LK', 'de-DE', 'de-CH', 'fr-FR', 'es-ES', 'nl-NL', 'ar-EG', 'ne-NP', 'pl-PL'];
    private const NUMBERS = ['0', '0.005', '0.015', '-0.40', '7', '999.995', '1234.5', '-1234.5', '12345.678', '1234567.125', '-98765432.1'];

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private array $settings;
    private int $scale;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
        config(OSPOS::class)->update_settings();
        $this->settings = config(OSPOS::class)->settings;
        $this->scale    = bcscale();
        session()->set('person_id', 1);
        service('language')->setLocale('en');
    }

    protected function tearDown(): void
    {
        config(OSPOS::class)->settings = $this->settings;
        bcscale($this->scale);
        parent::tearDown();
    }

    public function testReceipts_AreTheOnesTheBrowserIsTestedWith(): void
    {
        $current = json_encode(['receipts' => $this->receipts(), 'numbers' => $this->numbers()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $target  = getenv('OFFLINE_RECEIPTS_FILE');

        if ($target !== false && $target !== '') {
            file_put_contents($target, str_replace(['},{"settings"', '},{"style"'], ["},\n{\"settings\"", "},\n{\"style\""], $current) . "\n");
        }

        $this->assertEquals(json_decode($current, true), json_decode((string) file_get_contents($target ?: self::FILE), true));
    }

    private function receipts(): array
    {
        mt_srand(20261226);
        [$itemIds, $kitId] = $this->shop();
        $device            = $this->createOfflineDevice();
        $receipts          = [];

        for ($case = 0; count($receipts) < (int) (getenv('OFFLINE_RECEIPTS_CASES') ?: self::CASES); $case++) {
            $chosen = [
                'receipt_template'            => $case % 2 ? 'receipt_short' : 'receipt_default',
                'company'                     => "Tom & \"Jerry's\"\nSecond <line>",
                'address'                     => "12 Main Street\r\nColombo 03",
                'phone'                       => '011 2 345 678',
                'return_policy'               => "No refunds\nwithout this receipt & <box>",
                'receipt_font_size'           => (string) mt_rand(9, 16),
                'line_sequence'               => (string) mt_rand(0, 2),
                'hide_cash_change'            => (string) (int) (mt_rand(0, 5) === 0),
                'tax_included'                => (string) mt_rand(0, 1),
                'currency_decimals'           => (string) [2, 2, 0, 3][mt_rand(0, 3)],
                'tax_decimals'                => (string) [2, 4, 0][mt_rand(0, 2)],
                'cash_decimals'               => (string) [2, 0, 1][mt_rand(0, 2)],
                'quantity_decimals'           => (string) [0, 0, 3][mt_rand(0, 2)],
                'cash_rounding_code'          => (string) mt_rand(1, 7),
                'number_locale'               => self::LOCALES[$case % count(self::LOCALES)],
                'currency_symbol'             => ['Rs', '€', 'LKR '][mt_rand(0, 2)],
                'thousands_separator'         => (string) (int) (mt_rand(0, 3) > 0),
                'default_sales_discount'      => ['0', '0', '5', '12.5'][mt_rand(0, 3)],
                'default_sales_discount_type' => (string) mt_rand(0, 1),
            ];

            foreach (self::SHOWN as $option) {
                $chosen['receipt_show_' . $option] = (string) mt_rand(0, 1);
            }
            config(OSPOS::class)->settings = $chosen + $this->settings;
            bcscale(max(2, totals_decimals() + tax_decimals()));
            $list    = (new OfflinePriceList(config(OSPOS::class)->settings))->build($this->signerFor($device), 1, 1_800_000_000);
            $receipt = $this->receipt(array_column($list['items'], null, 'id'), $itemIds, $kitId, $list['settings']);

            if ($receipt !== null) {
                $receipts[] = $receipt;
            }
        }

        return $receipts;
    }

    /**
     * Rings the same items up in the register, and as the offline screen would keep them.
     */
    private function receipt(array $items, array $itemIds, int $kitId, array $settings): ?array
    {
        $saleLib = new Sale_lib();
        $saleLib->clear_all();
        $saleLib->reset_cash_rounding();
        $lines  = [];
        $chosen = (array) array_rand(array_flip($itemIds), mt_rand(1, 4));

        // The register gives a loose item the discount of the same item in a kit, and hides it when the kit does. Offline
        // they then stay apart, so only parts that are sold the same way are compared.
        if (mt_rand(0, 2) === 0) {
            $parts = array_filter($items['KIT ' . $kitId]['parts'], static fn (array $part): bool => $part['hidden'] || bccomp($part['discount'], $items[$part['id']]['discount']) !== 0 || $part['discount_type'] !== $items[$part['id']]['discount_type']);
            $chosen = [...array_diff($chosen, array_column($parts, 'id')), 'KIT ' . $kitId];
        }

        foreach ($chosen as $id) {
            $item = $items[$id];

            if (isset($item['parts'])) {
                $warning = null;
                $config  = config(OSPOS::class)->settings;
                $default = (int) $config['default_sales_discount_type'] === PERCENT ? (float) $config['default_sales_discount'] : 0.0;
                $saleLib->add_item_kit($id, 1, $default, (string) PERCENT, (bool) PRICE_OPTION_ALL, (bool) PRINT_PRICED, $warning);
                $sold = $item['parts'];
            } else {
                $quantity = mt_rand(0, 1) || $item['ask'] === 'serial' ? '1' : (string) (mt_rand(1, 60) / 4);
                $serial   = $item['ask'] === 'serial' ? ['', 'SN-<1>', '35670001'][mt_rand(0, 2)] : null;
                $discount = $item['discount'];
                $itemId   = (string) $id;
                $saleLib->add_item($itemId, 1, $quantity, $discount, $item['discount_type'], serialnumber: $serial);
                $sold = [['quantity' => $quantity, 'serial' => $serial, 'single' => $item['ask'] === 'serial'] + $item];
            }

            foreach ($sold as $line) {
                $lines[] = array_filter(array_intersect_key(['item_id' => $line['id']] + $line, array_flip(['item_id', 'separate', 'single', 'name', 'attributes', 'description', 'serial', 'price', 'quantity', 'discount', 'discount_type', 'taxes', 'hidden', 'stocked'])), static fn (mixed $value): bool => $value !== null);
            }
        }

        $cart    = $saleLib->get_cart();
        $taxes   = (new Tax_lib())->get_taxes($cart)[0];
        $totals  = $saleLib->get_totals($taxes);
        $payable = number_format((float) $totals['cash_total'], totals_decimals(), '.', '');

        if (bccomp($payable, '0') <= 0) {
            return null;
        }
        $tendered = bcadd((string) (ceil((float) $payable / 100) * 100), '0', totals_decimals());
        $change   = bcsub($tendered, $payable, totals_decimals());
        $total    = bccomp((string) $totals['cash_total'], (string) $totals['total']) === 0 ? $payable : $totals['total'];

        // Half a cent is rounded one way for the cash that is paid, and another way on the normal receipt.
        if (to_currency($change) !== to_currency(bcsub($tendered, $totals['cash_total'])) || to_currency($total) !== to_currency($totals['total'])) {
            return null;
        }

        $sale = ['number' => 'T' . mt_rand(1, 12) . '-' . str_pad((string) mt_rand(1, 40000), 4, '0', STR_PAD_LEFT), 'time' => '26/12/2026 14:05:09', 'cashier' => "O'Neil S"];
        $html = view('sales/' . config(OSPOS::class)->settings['receipt_template'], [
            'config'           => config(OSPOS::class)->settings,
            'transaction_time' => $sale['time'],
            'sale_id'          => $sale['number'],
            'employee'         => $sale['cashier'],
            'invoice_number'   => null,
            'cart'             => $saleLib->sortAndFilterCart($cart),
            'discount'         => $saleLib->get_discount(),
            'bill_discount'    => $saleLib->getBillDiscount(),
            'subtotal'         => $totals['subtotal'],
            'taxes'            => $taxes,
            'total'            => $totals['total'],
            'payments'         => [lang('Sales.cash') => ['payment_type' => lang('Sales.cash'), 'payment_amount' => $tendered]],
            'amount_change'    => bcsub($tendered, $totals['cash_total']),
            'barcode'          => (new Barcode_lib())->generate_receipt_barcode($sale['number']),
            'loyalty_points'   => null,
        ], ['saveData' => false]);
        $saleLib->clear_all();
        unset($settings['texts'], $settings['pinned'], $settings['barcodes']);

        return ['settings' => $settings, 'sale' => $sale + ['lines' => $lines, 'tendered' => $tendered, 'change' => $change], 'html' => $this->tidy($html)];
    }

    /**
     * Without the white space between tags, and without what a browser skips in front of a picture.
     */
    private function tidy(string $html): string
    {
        $html = preg_replace(['/<\?xml[^>]*>|<!DOCTYPE[^>]*>|<!--.*?-->/s', '/\s+/', '/> | </', '/<br \/>/'], ['', ' ', '$0', '<br>'], $html);

        return trim(str_replace(['> ', ' <'], ['>', '<'], $html));
    }

    /**
     * @return array{list<int>, int}
     */
    private function shop(): array
    {
        $items = [
            ['name' => 'ceylon tea & "co"', 'unit_price' => '850.00', 'description' => 'Loose <leaf>', 'taxes' => [['VAT', '18.000']]],
            ['name' => 'Rice', 'unit_price' => '219.90', 'description' => '', 'taxes' => [['SSCL', '2.500'], ['VAT', '18.000']]],
            ['name' => 'phone', 'unit_price' => '54900.00', 'description' => 'Two years', 'is_serialized' => 1, 'taxes' => [['Zero', '0.000']]],
            ['name' => 'Service', 'unit_price' => '1250.50', 'description' => 'At home', 'stock_type' => HAS_NO_STOCK, 'taxes' => []],
            ['name' => 'Free sample', 'unit_price' => '0.00', 'description' => '', 'taxes' => [['VAT', '18.000']]],
            ['name' => 'Bottle deposit', 'unit_price' => '-50.00', 'description' => '', 'stock_type' => HAS_NO_STOCK, 'taxes' => []],
            ['name' => 'élan', 'unit_price' => '1234567.89', 'description' => 'A', 'taxes' => []],
        ];
        $ids = [];

        foreach ($items as $item) {
            $id = $this->createTestItem();
            $this->db->table('items')->update(array_diff_key($item, ['taxes' => 0]), ['item_id' => $id]);

            foreach ($item['taxes'] as [$name, $percent]) {
                $this->db->table('items_taxes')->insert(['item_id' => $id, 'name' => $name, 'percent' => $percent]);
            }
            $ids[] = $id;
        }

        $this->db->table('attribute_definitions')->insert(['definition_name' => 'Colour', 'definition_type' => TEXT, 'definition_flags' => 0, 'deleted' => 0]);
        $definition = $this->db->insertID();
        $this->db->table('attribute_values')->insert(['attribute_value' => 'Black & red']);
        $this->db->table('attribute_links')->insert(['attribute_id' => $this->db->insertID(), 'definition_id' => $definition, 'item_id' => $ids[2]]);

        $this->db->table('item_kits')->insert(['name' => 'Hamper', 'description' => '', 'item_id' => 0, 'kit_discount' => '0', 'kit_discount_type' => PERCENT, 'price_option' => PRICE_OPTION_ALL, 'print_option' => PRINT_PRICED]);
        $kitId = (int) $this->db->insertID();

        foreach ([$ids[0], $ids[4], $ids[3]] as $sequence => $id) {
            $this->db->table('item_kit_items')->insert(['item_kit_id' => $kitId, 'item_id' => $id, 'quantity' => $sequence + 1, 'kit_sequence' => $sequence]);
        }

        return [$ids, $kitId];
    }

    private function numbers(): array
    {
        $cases = [];

        foreach (self::LOCALES as $locale) {
            foreach (['0', '1'] as $grouped) {
                foreach (['0', '2', '3'] as $decimals) {
                    config(OSPOS::class)->settings = ['number_locale' => $locale, 'thousands_separator' => $grouped, 'currency_decimals' => $decimals, 'quantity_decimals' => $decimals, 'currency_symbol' => 'Rs', 'tax_included' => '1', 'tax_decimals' => '4'] + $this->settings;
                    $formats = (new OfflinePriceList(config(OSPOS::class)->settings))->build($this->signerFor($this->createOfflineDevice()), 1, 1_800_000_000)['settings']['receipt']['formats'];

                    foreach (['currency' => to_currency(...), 'tax' => to_currency_tax(...), 'quantity' => to_quantity_decimals(...)] as $kind => $write) {
                        $cases[] = ['style' => $formats[$kind], 'about' => "{$locale} {$grouped} {$decimals} {$kind}", 'texts' => array_map(static fn (string $number): array => [$number, $write($number)], self::NUMBERS)];
                    }
                }
            }
        }

        return $cases;
    }
}
