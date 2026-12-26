<?php

namespace Tests\Libraries;

use App\Libraries\OfflineSaleReader;
use App\Libraries\Token_lib;
use App\Models\Enums\Rounding_mode;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;

/**
 * Keeps the browser's offline totals equal to the server's. tests/JavaScript/offlineCarts.json holds carts with the
 * totals calculated here, and tests/JavaScript/offlineMoney.test.cjs calculates the same carts in JavaScript. After a
 * wanted change in Sale_lib, Tax_lib or Token_lib, run this test with OFFLINE_CARTS_FILE set to write the file again.
 *
 * @internal
 */
final class OfflineCartsTest extends CIUnitTestCase
{
    use DatabaseBootstrapTrait;
    use DatabaseTestTrait;

    private const FILE  = ROOTPATH . 'tests/JavaScript/offlineCarts.json';
    private const CARTS = 420;
    private const TAXES = [
        [],
        [['name' => 'VAT', 'percent' => '18.000']],
        [['name' => 'SSCL', 'percent' => '2.500'], ['name' => 'VAT', 'percent' => '18.000']],
        // Two names that the receipt adds together.
        [['name' => 'Levy A', 'percent' => '7.125'], ['name' => 'Levy-A', 'percent' => '7.125']],
        [['name' => 'Zero', 'percent' => '0.000']],
    ];
    private const BARCODES = [
        [[], ['4791234567890', '12']],
        [['02{I:5}{W:5}'], ['021234501234', '0212345000005', '020000100000', '4791234567890', '9902123450123499']],
        [['20{I:5}{P:5}'], ['201234501250', '2012345000990', '200000100000', '555']],
        [['20{I:5}{P:5}', '02{I:5}{W:5}'], ['201234501250', '021234501234', '2021234004505', '4791234567890']],
        [['02{I:5}{W:5}', '20{I:5}{P:5}'], ['201234501250', '021234501234', '2021234004505', '4791234567890']],
        [['21{W:4}{I:6}'], ['210750AB_123', '210750ABC12']],
    ];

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
    }

    protected function tearDown(): void
    {
        config(OSPOS::class)->settings = $this->settings;
        bcscale($this->scale);
        parent::tearDown();
    }

    public function testCarts_AreTheOnesTheBrowserIsTestedWith(): void
    {
        $current = json_encode(['carts' => $this->carts(), 'barcodes' => $this->barcodes()], JSON_THROW_ON_ERROR);
        $target  = getenv('OFFLINE_CARTS_FILE');

        if ($target !== false && $target !== '') {
            file_put_contents($target, str_replace('},{"settings"', "},\n{\"settings\"", $current) . "\n");
        }

        $this->assertEquals(json_decode($current, true), json_decode((string) file_get_contents($target ?: self::FILE), true));
    }

    private function carts(): array
    {
        mt_srand(20261226);
        $carts = [];

        for ($cart = 0; $cart < self::CARTS; $cart++) {
            $chosen = [
                'tax_included'       => (string) ($cart % 2),
                'currency_decimals'  => (string) [2, 2, 0, 3][intdiv($cart, 2) % 4],
                'tax_decimals'       => (string) [2, 4, 0][intdiv($cart, 8) % 3],
                'cash_decimals'      => (string) [2, 0, 1][mt_rand(0, 2)],
                'cash_rounding_code' => (string) (1 + $cart % 7),
            ];
            config(OSPOS::class)->settings = $chosen + config(OSPOS::class)->settings;
            bcscale(max(2, totals_decimals() + tax_decimals()));
            $lines = [];

            for ($n = 1, $count = mt_rand(1, 5); $n <= $count; $n++) {
                $fixed   = mt_rand(0, 2) === 0;
                $price   = number_format(mt_rand(1, 300000) / 100, 2, '.', '');
                $lines[] = [
                    'item_id'       => $n,
                    'line'          => $n,
                    'quantity'      => mt_rand(0, 1) ? (string) mt_rand(1, 20) : number_format(mt_rand(1, 9999) / 1000, 3, '.', ''),
                    'price'         => $price,
                    'discount'      => $fixed ? number_format((float) $price * mt_rand(0, 100) / 100, 2, '.', '') : ['0', '5', '12.5000', '33.3300', '100'][mt_rand(0, 4)],
                    'discount_type' => $fixed ? FIXED : PERCENT,
                    'taxes'         => self::TAXES[mt_rand(0, count(self::TAXES) - 1)],
                ];

                // Money given back, such as a bottle deposit. Every total stays above zero, like the screen demands.
                if ($cart % 5 === 0 && $n === $count) {
                    $lines[] = ['item_id' => 9, 'line' => 9, 'quantity' => '1', 'price' => '0.00', 'discount' => '0', 'discount_type' => PERCENT, 'taxes' => self::TAXES[2]];
                    $total   = (new OfflineSaleReader())->amounts($lines)['total'];
                    $back    = bcdiv(bcadd((string) $total, '0', 2), '3', 2);

                    if (bccomp($back, '0', 2) > 0) {
                        $lines[array_key_last($lines)]['price'] = '-' . $back;
                    }
                }
            }
            $amounts = (new OfflineSaleReader())->amounts($lines);
            $carts[] = [
                'settings' => [
                    'scale'             => max(2, totals_decimals() + tax_decimals()),
                    'currency_decimals' => totals_decimals(),
                    'cash_decimals'     => cash_decimals(),
                    'tax_decimals'      => tax_decimals(),
                    'tax_included'      => $chosen['tax_included'] === '1',
                    'cash_rounding'     => (int) $chosen['cash_rounding_code'],
                    'cash_rounded'      => cash_decimals() < totals_decimals() || (int) $chosen['cash_rounding_code'] === Rounding_mode::HALF_FIVE,
                ],
                'lines'      => array_map(static fn (array $line): array => array_diff_key($line, ['line' => 0, 'item_id' => 0]), $lines),
                'total'      => (string) $amounts['total'],
                'cash_total' => (string) $amounts['cash_total'],
                'payable'    => number_format((float) $amounts['cash_total'], totals_decimals(), '.', ''),
                'taxes'      => array_map(static fn (array $tax): string => (string) $tax['sale_tax_amount'], array_values($amounts['taxes'][0])),
            ];
        }

        return $carts;
    }

    private function barcodes(): array
    {
        $tokenLib = new Token_lib();
        $cases    = [];

        foreach (self::BARCODES as [$formats, $barcodes]) {
            config(OSPOS::class)->settings['barcode_formats'] = json_encode($formats);
            $compiled                                         = array_map(static fn (string $format): array => $tokenLib->compile($format, \App\Models\Tokens\Token::get_barcode_tokens()), $formats);

            foreach ($barcodes as $barcode) {
                $quantity = $price = null;
                $item     = $barcode;
                $tokenLib->parse_barcode($quantity, $price, $item);
                $cases[] = ['formats' => $compiled, 'barcode' => $barcode, 'item' => $item, 'quantity' => (string) $quantity, 'price' => $price === null ? null : (string) $price];
            }
        }

        return $cases;
    }
}
