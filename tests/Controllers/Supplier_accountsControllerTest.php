<?php

namespace Tests\Controllers;

use App\Models\Appconfig;
use App\Models\Receiving;
use App\Models\SupplierAccount;
use App\Models\SupplierCheque;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use Config\Services;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\PageRenderTrait;
use Tests\Support\PurchaseOrderFixtureTrait;

/**
 * @internal
 */
final class Supplier_accountsControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use FeatureTestTrait;
    use EmployeeFixtureTrait;
    use PageRenderTrait;
    use PurchaseOrderFixtureTrait;

    private const SUPPLIERS = ['permission_id' => 'suppliers', 'menu_group' => 'home'];
    private const PAYABLES  = ['permission_id' => 'supplier_payables', 'menu_group' => '--'];
    private const CHEQUE    = ['cheque_number' => '000123', 'bank' => 'BOC', 'amount' => '25', 'due_date' => '2027-01-31', 'comment' => ''];

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private int $supplierId;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();

        // The shared renderer keeps view data of earlier requests; a real request starts without it.
        Services::resetSingle('renderer');
        config(OSPOS::class)->update_settings();
        $this->db->table('supplier_cheques')->update(['status' => SupplierCheque::CANCELLED], ['status' => SupplierCheque::PENDING]);
        $this->supplierId = $this->createSupplier('Acme &amp; Co');
        $this->login(self::SUPPLIERS, self::PAYABLES);
    }

    private function login(array ...$grants): void
    {
        $this->withSession(['person_id' => $this->createEmployee(grants: $grants), 'menu_group' => 'home']);
    }

    private function owe(float $quantity = 10): int
    {
        $locationId = $this->createLocation('Store');
        $itemId     = $this->createStockedItem($locationId, 0, 5, $this->supplierId);

        return model(Receiving::class)->save_value([$this->cartLine($itemId, $locationId, $quantity)], $this->supplierId, 1, '', '', 'Due');
    }

    private function balance(): string
    {
        return model(SupplierAccount::class)->getBalance($this->supplierId);
    }

    private function lastCheque(): array
    {
        return $this->db->table('supplier_cheques')->where('supplier_id', $this->supplierId)->orderBy('cheque_id', 'desc')->get()->getRowArray();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function protectedPages(): array
    {
        return [
            'list'          => ['get', '/supplier_accounts'],
            'cheques'       => ['get', '/supplier_accounts/cheques'],
            'payment'       => ['post', '/supplier_accounts/payment/1'],
            'cheque status' => ['post', '/supplier_accounts/chequeStatus/1'],
        ];
    }

    #[DataProvider('protectedPages')]
    public function testEveryPage_RequiresPayablesGrant(string $method, string $uri): void
    {
        $this->login(self::SUPPLIERS);

        $response = $this->{$method}($uri);

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/suppliers/supplier_payables', $response->getRedirectUrl());
    }

    public function testGetView_AcceptsDebtChequesAndEscapedNames(): void
    {
        $receivingId = $this->owe();
        $this->post("/supplier_accounts/cheque/{$this->supplierId}", ['cheque_number' => '<b>7</b>', 'amount' => '10'] + self::CHEQUE);

        $page = $this->renderPage("/supplier_accounts/view/{$this->supplierId}");

        $this->assertStringContainsString('Acme &amp; Co</h1>', $page);
        $this->assertStringContainsString("receivings/receipt/{$receivingId}", $page);
        $this->assertStringContainsString('&lt;b&gt;7&lt;/b&gt;', $page);
        $this->assertStringNotContainsString('<b>7</b>', $page);
        $this->assertMatchesRegularExpression('/id="account_balance"[^>]*>[^<]*15\.00/', $page);
        $this->assertMatchesRegularExpression('/id="pending_cheques"[^>]*>[^<]*10\.00/', $page);
    }

    public function testGetView_RejectsUnknownSupplier(): void
    {
        $this->expectException(PageNotFoundException::class);
        $this->get('/supplier_accounts/view/999999');
    }

    public function testPostPayment_AcceptsAmountAndCancelling(): void
    {
        $this->owe();
        $this->post("/supplier_accounts/payment/{$this->supplierId}", ['amount' => '20', 'payment_type' => 'Cash'])->assertRedirect();
        $this->assertSame('5.00', $this->balance());

        $payment = $this->db->table('supplier_account_entries')->where(['supplier_id' => $this->supplierId, 'entry_type' => 'payment'])->get()->getRow();
        $this->post("/supplier_accounts/voidPayment/{$this->supplierId}/{$payment->entry_id}")->assertRedirect();
        $this->assertSame('25.00', $this->balance());
    }

    /**
     * @return array<string, array{array}>
     */
    public static function invalidPayments(): array
    {
        return [
            'nothing'        => [['amount' => '', 'payment_type' => 'Cash']],
            'zero'           => [['amount' => '0', 'payment_type' => 'Cash']],
            'negative'       => [['amount' => '-5', 'payment_type' => 'Cash']],
            'text'           => [['amount' => 'abc', 'payment_type' => 'Cash']],
            'too large'      => [['amount' => '99999999999999', 'payment_type' => 'Cash']],
            'array'          => [['amount' => ['5'], 'payment_type' => 'Cash']],
            'due'            => [['amount' => '5', 'payment_type' => 'Due']],
            'cheque as cash' => [['amount' => '5', 'payment_type' => 'Check']],
        ];
    }

    #[DataProvider('invalidPayments')]
    public function testPostPayment_RejectsInvalidInput(array $input): void
    {
        $this->post("/supplier_accounts/payment/{$this->supplierId}", $input)->assertSessionHas('error');
        $this->assertSame('0.00', $this->balance());
    }

    public function testPostAdjustment_RequiresNote(): void
    {
        $this->post("/supplier_accounts/adjustment/{$this->supplierId}", ['amount' => '100', 'comment' => ' '])->assertSessionHas('error', lang('Supplier_accounts.adjustment_note_required'));
        $this->assertSame('0.00', $this->balance());

        $this->post("/supplier_accounts/adjustment/{$this->supplierId}", ['amount' => '100', 'comment' => 'Opening balance']);
        $this->assertSame('100.00', $this->balance());
    }

    /**
     * @return array<string, array{array}>
     */
    public static function invalidCheques(): array
    {
        return [
            'no number'     => [['cheque_number' => ' ']],
            'no amount'     => [['amount' => '0']],
            'no date'       => [['due_date' => '']],
            'no such date'  => [['due_date' => '2027-02-30']],
            'other format'  => [['due_date' => '31/01/2027']],
        ];
    }

    #[DataProvider('invalidCheques')]
    public function testPostCheque_RejectsInvalidInput(array $input): void
    {
        $this->post("/supplier_accounts/cheque/{$this->supplierId}", $input + self::CHEQUE)->assertSessionHas('error');
        $this->assertSame('0.00', $this->balance());
    }

    public function testPostCheque_RejectsTheSameChequeTwice(): void
    {
        $this->post("/supplier_accounts/cheque/{$this->supplierId}", self::CHEQUE)->assertSessionHas('success');
        $this->post("/supplier_accounts/cheque/{$this->supplierId}", self::CHEQUE)->assertSessionHas('error', lang('Supplier_accounts.cheque_in_use', ['000123']));
        $this->assertSame('-25.00', $this->balance());
    }

    public function testPostChequeStatus_AcceptsBounceAndRejectsUnknownStatus(): void
    {
        $this->owe();
        $this->post("/supplier_accounts/cheque/{$this->supplierId}", ['cheque_number' => uniqid()] + self::CHEQUE);
        $chequeId = $this->lastCheque()['cheque_id'];

        $this->post("/supplier_accounts/chequeStatus/{$chequeId}", ['status' => 'paid'])->assertSessionHas('error');
        $this->assertSame('0.00', $this->balance());

        $response = $this->post("/supplier_accounts/chequeStatus/{$chequeId}", ['status' => 'bounced', 'from' => 'cheques']);
        $this->assertStringEndsWith('supplier_accounts/cheques', $response->getRedirectUrl());
        $this->assertSame('bounced', $this->lastCheque()['status']);
        $this->assertSame('25.00', $this->balance());
    }

    public function testGetIndex_AcceptsBadgesForChequesDueSoon(): void
    {
        $this->login(self::SUPPLIERS, self::PAYABLES, ['permission_id' => 'home', 'menu_group' => 'home']);
        $this->assertStringNotContainsString('id="cheque-badge"', $this->renderPage('/home'));

        $this->post("/supplier_accounts/cheque/{$this->supplierId}", ['cheque_number' => uniqid(), 'due_date' => date('Y-m-d', strtotime('-1 day'))] + self::CHEQUE);

        $this->assertMatchesRegularExpression('/id="cheque-badge"[^>]*>1</', $this->renderPage('/home'));
        $cheques = $this->renderPage('/supplier_accounts/cheques');
        $this->assertStringContainsString(lang('Supplier_accounts.overdue'), $cheques);
        $this->assertStringContainsString('Acme &amp; Co', $this->renderPage('/supplier_accounts'));

        $this->login(self::SUPPLIERS, ['permission_id' => 'home', 'menu_group' => 'home']);
        $this->assertStringNotContainsString('id="cheque-badge"', $this->renderPage('/home'));
    }

    public function testPostReminder_RejectsDaysOutOfRange(): void
    {
        $this->post('/supplier_accounts/reminder', ['cheque_reminder_days' => '61'])->assertSessionHas('error');
        $this->assertSame('3', model(Appconfig::class)->get_value('cheque_reminder_days'));

        $this->post('/supplier_accounts/reminder', ['cheque_reminder_days' => '7'])->assertSessionHas('success');
        $this->assertSame('7', model(Appconfig::class)->get_value('cheque_reminder_days'));
        model(Appconfig::class)->batch_save(['cheque_reminder_days' => '3']);
    }

    public function testPostReminder_AcceptsTheEmailSwitchOnCloudposOnly(): void
    {
        $this->assertStringNotContainsString('name="cheque_reminder_email"', $this->renderPage('/supplier_accounts/cheques'));
        $this->post('/supplier_accounts/reminder', ['cheque_reminder_days' => '3']);
        $this->assertSame('1', model(Appconfig::class)->get_value('cheque_reminder_email'));

        $_ENV['CLOUDPOS_VERIFICATION_MAIL'] = 'true';

        try {
            $this->assertMatchesRegularExpression('/name="cheque_reminder_email" value="1" checked/', $this->renderPage('/supplier_accounts/cheques'));

            $this->post('/supplier_accounts/reminder', ['cheque_reminder_days' => '3'])->assertSessionHas('success');
            $this->assertSame('0', model(Appconfig::class)->get_value('cheque_reminder_email'));

            $this->post('/supplier_accounts/reminder', ['cheque_reminder_days' => '3', 'cheque_reminder_email' => '1'])->assertSessionHas('success');
            $this->assertSame('1', model(Appconfig::class)->get_value('cheque_reminder_email'));
        } finally {
            unset($_ENV['CLOUDPOS_VERIFICATION_MAIL']);
        }
    }

    public function testSuppliers_AcceptsEmployeesWithTheModuleGrantOnly(): void
    {
        $this->login(self::SUPPLIERS);

        $this->assertStringNotContainsString('supplier_accounts_link', $this->renderPage('/suppliers'));
    }

    public function testGetSearch_AcceptsBalanceColumnForPayablesStaffOnly(): void
    {
        $this->owe();
        $rows = json_decode($this->get('/suppliers/search', ['search' => 'Acme', 'limit' => 100, 'offset' => 0])->getJSON(), true)['rows'];
        $row  = array_column($rows, null, 'people.person_id')[$this->supplierId];
        $this->assertStringContainsString('25.00', $row['account_balance']);
        $this->assertMatchesRegularExpression('/"field":"account_balance"[^}]*"escape":false/', $this->renderPage('/suppliers'));

        $this->login(self::SUPPLIERS);
        $rows = json_decode($this->get('/suppliers/search', ['search' => 'Acme', 'limit' => 100, 'offset' => 0])->getJSON(), true)['rows'];
        $this->assertSame('', $rows[0]['account_balance']);
        $this->assertStringNotContainsString('account_balance', $this->renderPage('/suppliers'));
    }

    public function testReceivingsComplete_RequiresSupplierForDue(): void
    {
        $locationId = $this->createLocation('Store');
        $itemId     = $this->createStockedItem($locationId, 0, 5, $this->supplierId);
        $this->login(...$this->moduleGrants('receivings', $locationId));
        $this->renderPage('/receivings/add', ['item' => (string) $itemId], 'post');
        $before = $this->db->table('receivings')->countAllResults();

        $page = $this->withSession($_SESSION)->renderPage('/receivings/complete', ['payment_type' => 'Due'], 'post');

        $this->assertStringContainsString(lang('Receivings.due_needs_supplier'), $page);
        $this->assertSame($before, $this->db->table('receivings')->countAllResults());

        $this->withSession($_SESSION)->renderPage('/receivings/selectSupplier', ['supplier' => (string) $this->supplierId], 'post');
        $this->withSession($_SESSION)->renderPage('/receivings/complete', ['payment_type' => 'Due'], 'post');
        $this->assertSame('2.50', $this->balance());
    }

    public function testReceivingsSave_AcceptsRemovingTheSupplier(): void
    {
        $receivingId = $this->owe();
        $this->login(...[...$this->moduleGrants('receivings', $this->createLocation('Office')), ['permission_id' => 'reports_receivings', 'menu_group' => '--']]);

        $result = json_decode($this->post("/receivings/save/{$receivingId}", ['date' => to_datetime(time()), 'supplier_id' => '', 'comment' => '', 'reference' => ''])->getJSON(), true);

        $this->assertTrue($result['success']);
        $this->assertSame('0.00', $this->balance());
    }
}
