<?php

namespace Tests\Controllers;

use App\Models\Sale;
use CodeIgniter\Config\Services;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\ItemFixtureTrait;

/**
 * The connection drops after the cashier pressed Complete: whatever they do next, the sale is saved once.
 *
 * @internal
 */
final class SaleRecoveryTest extends CIUnitTestCase
{
    use DatabaseBootstrapTrait;
    use DatabaseTestTrait;
    use EmployeeFixtureTrait;
    use FeatureTestTrait;
    use ItemFixtureTrait;

    private const SALES = [
        ['permission_id' => 'sales', 'menu_group' => 'home'],
        ['permission_id' => 'sales_stock', 'menu_group' => 'home'],
    ];

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private int $cashierId;
    private int $itemId;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
        config(OSPOS::class)->update_settings();
        $this->cashierId = $this->createEmployee(grants: self::SALES);
        $this->itemId    = $this->createTestItem();
    }

    /**
     * @return array<string, mixed> the session of a register with one paid item
     */
    private function paidCart(?string $uuid = null, string $price = '100.00', array $changes = []): array
    {
        return $changes + [
            'person_id'      => $this->cashierId,
            'menu_group'     => 'home',
            'sale_id'        => NEW_ENTRY,
            'sale_uuid'      => $uuid ?? Sale::newUuid(),
            'sales_cart'     => [1 => [
                'item_id' => $this->itemId, 'item_location' => 1, 'stock_name' => 'stock', 'line' => 1, 'name' => 'Test Item', 'item_number' => 'T',
                'attribute_values' => null, 'attribute_dtvalues' => null, 'description' => '', 'serialnumber' => '', 'allow_alt_description' => false,
                'is_serialized' => false, 'quantity' => '1', 'discount' => '0', 'discount_type' => 0, 'in_stock' => '10', 'price' => $price,
                'cost_price' => '1.00', 'total' => $price, 'discounted_total' => $price, 'print_option' => PRINT_YES, 'stock_type' => HAS_STOCK,
                'item_type' => ITEM, 'hsn_code' => null, 'tax_category_id' => null,
            ]],
            'sales_payments' => [lang('Sales.cash') => ['payment_type' => lang('Sales.cash'), 'payment_amount' => $price, 'cash_refund' => 0, 'cash_adjustment' => 0, 'reference_code' => null]],
        ];
    }

    private function complete(array $session, array $post = []): TestResponse
    {
        $response = $this->withSession($session)->post('/sales/complete', $post);
        $response->assertStatus(200);

        return $response;
    }

    private function salesWith(string $uuid): array
    {
        return array_map(intval(...), array_column($this->db->table('sales')->select('sale_id')->where('sale_uuid', $uuid)->get()->getResultArray(), 'sale_id'));
    }

    public function testComplete_SavesTheSaleWithItsId(): void
    {
        $cart = $this->paidCart();

        $this->complete($cart);

        $this->assertCount(1, $this->salesWith($cart['sale_uuid']));
        $this->assertNull(Services::session()->get('sale_uuid'));
    }

    public function testComplete_AgainWithTheCartStillOpenShowsTheSavedReceipt(): void
    {
        // The server stopped after saving, before it could empty the cart.
        $cart = $this->paidCart();
        $this->complete($cart);
        [$saleId] = $this->salesWith($cart['sale_uuid']);

        $response = $this->complete($cart, ['sale_uuid' => $cart['sale_uuid']]);

        $response->assertSee('POS ' . $saleId);
        $this->assertSame([$saleId], $this->salesWith($cart['sale_uuid']));
        $this->assertSame(-1.0, $this->getItemQuantity($this->itemId, 1));
        $this->assertEmpty(Services::session()->get('sales_cart'));
    }

    public function testComplete_FromAnOldPageKeepsTheNextSaleOpen(): void
    {
        $first = $this->paidCart();
        $this->complete($first);
        [$saleId] = $this->salesWith($first['sale_uuid']);
        $next = $this->paidCart(price: '33.00');

        $response = $this->complete($next, ['sale_uuid' => $first['sale_uuid']]);

        $response->assertSee('POS ' . $saleId);
        $this->assertSame([], $this->salesWith($next['sale_uuid']));
        $session = Services::session();
        $this->assertSame([$next['sale_uuid'], $next['sales_cart'], $next['sales_payments']], [$session->get('sale_uuid'), $session->get('sales_cart'), $session->get('sales_payments')]);
    }

    public static function registers(): iterable
    {
        yield 'traditional' => [POS_UI_TRADITIONAL];
        yield 'touch' => [POS_UI_MODERN];
        yield 'scanner' => [POS_UI_SCANNER];
    }

    #[DataProvider('registers')]
    public function testRegister_EmptiesACartThatWasSaved(string $register): void
    {
        config(OSPOS::class)->settings['pos_ui'] = $register;
        $cart = $this->paidCart();
        $this->complete($cart);
        [$saleId] = $this->salesWith($cart['sale_uuid']);

        $response = $this->withSession($cart)->get('/sales');

        $response->assertStatus(200);
        $response->assertSee(lang('Sales.already_saved', ['POS ' . $saleId]));
        $this->assertEmpty(Services::session()->get('sales_cart'));
        $this->assertNotSame($cart['sale_uuid'], Services::session()->get('sale_uuid'));
    }

    #[DataProvider('registers')]
    public function testRegister_SendsTheIdOfTheOpenSale(string $register): void
    {
        config(OSPOS::class)->settings['pos_ui'] = $register;
        $cart = $this->paidCart();

        $html = $this->withSession($cart)->get('/sales')->getBody();

        $this->assertStringContainsString('name="sale_uuid" value="' . $cart['sale_uuid'] . '"', $html);
        $this->assertStringContainsString('js/sale_check.js', $html);
    }

    public function testSaleStatus_TellsWhetherTheSaleWasSaved(): void
    {
        $cart = $this->paidCart();
        $this->complete($cart);
        [$saleId] = $this->salesWith($cart['sale_uuid']);
        $status = fn (string $uuid, int $personId): array => json_decode($this->withSession(['person_id' => $personId, 'menu_group' => 'home'])->get('/sales/saleStatus/' . $uuid)->getJSON(), true);

        $saved = $status($cart['sale_uuid'], $this->cashierId);
        $this->assertSame([true, lang('Sales.already_saved', ['POS ' . $saleId])], [$saved['saved'], $saved['message']]);
        $this->assertStringEndsWith('sales/savedReceipt/' . $cart['sale_uuid'], $saved['receipt']);
        $this->assertSame(['saved' => false], $status(Sale::newUuid(), $this->cashierId));
        $this->assertNull($status($cart['sale_uuid'], $this->createEmployee(grants: self::SALES))['receipt']);
    }

    public function testSavedReceipt_OpensForItsCashierOnly(): void
    {
        $cart = $this->paidCart();
        $this->complete($cart);
        [$saleId] = $this->salesWith($cart['sale_uuid']);
        $next = $this->paidCart(price: '33.00');
        $url  = '/sales/savedReceipt/' . $cart['sale_uuid'];

        $this->withSession($next)->get($url)->assertSee('id="receipt_wrapper"');
        $this->assertSame($next['sales_cart'], Services::session()->get('sales_cart'));

        $other = $this->withSession(['person_id' => $this->createEmployee(grants: self::SALES)] + $next)->get($url);
        $other->assertDontSee('id="receipt_wrapper"');
        $other->assertSee(lang('Sales.already_saved', ['POS ' . $saleId]));

        $this->expectException(PageNotFoundException::class);
        $this->withSession($next)->get('/sales/savedReceipt/' . Sale::newUuid());
    }

    public function testComplete_QuoteKeepsNoId(): void
    {
        $cart = $this->paidCart(changes: ['sales_mode' => 'sale_quote']);

        $this->complete($cart);

        $this->assertSame([], $this->salesWith($cart['sale_uuid']));
    }

    public function testDatabase_RefusesASecondSaleWithTheSameId(): void
    {
        $cart = $this->paidCart();
        $this->complete($cart);
        $status = (string) COMPLETED;
        $items  = $cart['sales_cart'];
        $taxes  = [[], []];

        $result = model(Sale::class)->save_value(NEW_ENTRY, $status, $items, NEW_ENTRY, $this->cashierId, '', null, null, null, SALE_TYPE_POS, $cart['sales_payments'], null, $taxes, null, $cart['sale_uuid']);
        $this->db->resetTransStatus();

        $this->assertSame(-1, $result);
        $this->assertCount(1, $this->salesWith($cart['sale_uuid']));
        $this->assertSame(-1.0, $this->getItemQuantity($this->itemId, 1));
    }
}
