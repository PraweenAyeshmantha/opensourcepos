<?php

namespace Tests\Models;

use App\Models\Receiving;
use App\Models\SupplierAccount;
use App\Models\SupplierCheque;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\PurchaseOrderFixtureTrait;

/**
 * @internal
 */
final class SupplierAccountTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use PurchaseOrderFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private SupplierAccount $account;
    private SupplierCheque $cheque;
    private int $locationId;
    private int $supplierId;
    private int $itemId;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();

        config(OSPOS::class)->update_settings();
        $this->account    = model(SupplierAccount::class);
        $this->cheque     = model(SupplierCheque::class);
        $this->locationId = $this->createLocation('Store');
        $this->supplierId = $this->createSupplier('Acme');
        $this->itemId     = $this->createStockedItem($this->locationId, 0, 5, $this->supplierId);
    }

    /**
     * One line at 2.50 each.
     */
    private function receiveOnAccount(float $quantity, array $line = [], ?int $supplierId = null, string $paymentType = 'Due'): int
    {
        $receivingId = model(Receiving::class)->save_value([$line + $this->cartLine($this->itemId, $this->locationId, $quantity)], $supplierId ?? $this->supplierId, 1, '', '', $paymentType);
        $this->assertGreaterThan(0, $receivingId);

        return $receivingId;
    }

    private function issueCheque(string $amount, string $dueDate = '2027-01-31', string $number = ''): int
    {
        $number = $number === '' ? uniqid() : $number;
        $this->assertTrue($this->cheque->issue($this->supplierId, ['cheque_number' => $number, 'bank' => 'BOC', 'amount' => $amount, 'due_date' => $dueDate, 'comment' => ''], 1));

        return (int) $this->db->table('supplier_cheques')->where('cheque_number', $number)->get()->getRow()->cheque_id;
    }

    private function openBills(): array
    {
        return $this->account->getOpenBills($this->account->getStatement($this->supplierId));
    }

    /**
     * @return array<string, array{array, string}>
     */
    public static function receivingTotals(): array
    {
        return [
            'plain'            => [[], '25.00'],
            'pack of 12'       => [['receiving_quantity' => 12], '300.00'],
            'percent discount' => [['discount' => 10, 'discount_type' => PERCENT], '22.50'],
            'fixed discount'   => [['discount' => 3, 'discount_type' => FIXED], '22.00'],
        ];
    }

    #[DataProvider('receivingTotals')]
    public function testSaveValue_AcceptsDueReceivingAsDebt(array $line, string $total): void
    {
        $this->receiveOnAccount(10, $line);

        $this->assertSame($total, $this->account->getBalance($this->supplierId));
    }

    public function testSaveValue_RejectsPaidReceivingAsDebt(): void
    {
        $this->receiveOnAccount(10, paymentType: 'Cash');

        $this->assertSame([], $this->account->getStatement($this->supplierId));
    }

    public function testIsDue_AcceptsTheLabelOfEveryLanguageOnly(): void
    {
        $this->assertTrue(SupplierAccount::isDue('Due'));
        $this->assertTrue(SupplierAccount::isDue((include APPPATH . 'Language/fr/Sales.php')['due']));
        $this->assertTrue(SupplierAccount::isDue(htmlspecialchars((include APPPATH . 'Language/fr/Sales.php')['due'], ENT_QUOTES)));
        $this->assertFalse(SupplierAccount::isDue('Cash'));
        $this->assertFalse(SupplierAccount::isDue(''));
        $this->assertFalse(SupplierAccount::isDue(null));
    }

    public function testSaveValue_AcceptsReturnAsCredit(): void
    {
        $first = $this->receiveOnAccount(10);
        $this->receiveOnAccount(-4);

        $this->assertSame('15.00', $this->account->getBalance($this->supplierId));
        $this->assertSame([[$first, '25.00', '10.00', '15.00']], array_map(static fn (array $bill): array => [$bill['receiving_id'], $bill['amount'], $bill['paid'], $bill['open']], $this->openBills()));
    }

    public function testDeleteValue_AcceptsRemovingTheDebtAndKeepingItsHistory(): void
    {
        $receivingId = $this->receiveOnAccount(10);
        $this->assertTrue(model(Receiving::class)->delete_value($receivingId, 1));

        $this->assertSame('0.00', $this->account->getBalance($this->supplierId));
        $this->assertSame(['receiving', 'receiving_void'], array_column($this->account->getStatement($this->supplierId), 'entry_type'));
        $this->assertSame([], $this->openBills());
    }

    public function testDeleteValue_AcceptsRemovingAReturnWithoutLeavingABill(): void
    {
        $receivingId = $this->receiveOnAccount(-4);
        $this->assertTrue(model(Receiving::class)->delete_value($receivingId, 1));

        $this->assertSame('0.00', $this->account->getBalance($this->supplierId));
        $this->assertSame([], $this->openBills());
    }

    public function testSyncReceiving_AcceptsMovingTheDebtToAnotherSupplierOnce(): void
    {
        $other       = $this->createSupplier('Other');
        $receivingId = $this->receiveOnAccount(10);
        model(Receiving::class)->update($receivingId, ['supplier_id' => $other]);

        $this->account->syncReceiving($receivingId, 1);
        $this->account->syncReceiving($receivingId, 1);

        $this->assertSame('0.00', $this->account->getBalance($this->supplierId));
        $this->assertSame('25.00', $this->account->getBalance($other));
        $this->assertCount(1, $this->account->getStatement($other));
    }

    public function testSyncReceiving_RejectsReceivingsFromBeforeSupplierAccounts(): void
    {
        $receivingId = $this->receiveOnAccount(10, paymentType: 'Cash');
        config(OSPOS::class)->settings['supplier_accounts_after_receiving'] = (string) $receivingId;
        model(Receiving::class)->update($receivingId, ['payment_type' => 'Due']);

        $this->account->syncReceiving($receivingId, 1);
        $this->assertSame([], $this->account->getStatement($this->supplierId));

        $this->receiveOnAccount(2);
        $this->assertSame('5.00', $this->account->getBalance($this->supplierId));
    }

    public function testGetOpenBills_AcceptsPaymentsSettlingTheOldestFirst(): void
    {
        $first  = $this->receiveOnAccount(10);
        $second = $this->receiveOnAccount(20);
        $this->account->addPayment($this->supplierId, '30', 'Cash', '', '', 1);

        $this->assertSame('45.00', $this->account->getBalance($this->supplierId));
        $this->assertSame([[$second, '5.00', '45.00']], array_map(static fn (array $bill): array => [$bill['receiving_id'], $bill['paid'], $bill['open']], $this->openBills()));

        $payment = $this->account->getStatement($this->supplierId)[2];
        $this->assertTrue($this->account->voidPayment($this->supplierId, (int) $payment['entry_id'], 1));
        $this->assertSame([$first, $second], array_column($this->openBills(), 'receiving_id'));
    }

    public function testVoidPayment_RejectsSecondCancellationAndOtherEntries(): void
    {
        $this->receiveOnAccount(10);
        $payment = $this->account->addPayment($this->supplierId, '5', 'Cash', '', '', 1);

        $this->assertFalse($this->account->voidPayment($this->createSupplier('Other'), $payment, 1));
        $this->assertFalse($this->account->voidPayment($this->supplierId, (int) $this->account->getStatement($this->supplierId)[0]['entry_id'], 1));
        $this->assertTrue($this->account->voidPayment($this->supplierId, $payment, 1));
        $this->assertFalse($this->account->voidPayment($this->supplierId, $payment, 1));
        $this->assertSame('25.00', $this->account->getBalance($this->supplierId));
    }

    public function testIssue_AcceptsReducingTheDebtAtOnceAndClearingLater(): void
    {
        $this->receiveOnAccount(10);
        $cheque = $this->issueCheque('25');

        $this->assertSame('0.00', $this->account->getBalance($this->supplierId));
        $this->assertSame([], $this->openBills());
        $this->assertTrue($this->cheque->changeStatus($cheque, SupplierCheque::CLEARED, 1));
        $this->assertSame('0.00', $this->account->getBalance($this->supplierId));
        $this->assertCount(2, $this->account->getStatement($this->supplierId));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function returnedStatuses(): array
    {
        return ['bounced' => [SupplierCheque::BOUNCED], 'cancelled' => [SupplierCheque::CANCELLED]];
    }

    #[DataProvider('returnedStatuses')]
    public function testChangeStatus_AcceptsGivingTheDebtBackOnlyOnce(string $status): void
    {
        $this->receiveOnAccount(10);
        $cheque = $this->issueCheque('25');

        $this->assertTrue($this->cheque->changeStatus($cheque, $status, 1));
        $this->assertFalse($this->cheque->changeStatus($cheque, $status, 1));
        $this->assertFalse($this->cheque->changeStatus($cheque, SupplierCheque::PENDING, 1));
        $this->assertSame('25.00', $this->account->getBalance($this->supplierId));
        $this->assertCount(1, $this->openBills());
    }

    public function testChangeStatus_AcceptsClearedChequeBouncingAfterAll(): void
    {
        $cheque = $this->issueCheque('25');
        $this->assertTrue($this->cheque->changeStatus($cheque, SupplierCheque::CLEARED, 1));
        $this->assertFalse($this->cheque->changeStatus($cheque, SupplierCheque::CANCELLED, 1));
        $this->assertTrue($this->cheque->changeStatus($cheque, SupplierCheque::BOUNCED, 1));
        $this->assertSame('0.00', $this->account->getBalance($this->supplierId));
        $this->assertFalse($this->cheque->changeStatus($cheque, 'paid', 1));
        $this->assertFalse($this->cheque->changeStatus(999999, SupplierCheque::CLEARED, 1));
    }

    public function testCountNeedingAttention_AcceptsPendingChequesWithinTheReminderDays(): void
    {
        $this->db->table('supplier_cheques')->update(['status' => SupplierCheque::CLEARED], ['status' => SupplierCheque::PENDING]);
        config(OSPOS::class)->settings['cheque_reminder_days'] = '3';
        $day = static fn (int $days): string => date('Y-m-d', strtotime("{$days} days"));
        $this->issueCheque('1', $day(-10));
        $this->issueCheque('1', $day(3));
        $this->issueCheque('1', $day(4));
        $this->cheque->changeStatus($this->issueCheque('1', $day(0)), SupplierCheque::CLEARED, 1);

        $this->assertSame(2, $this->cheque->countNeedingAttention());
        config(OSPOS::class)->settings['cheque_reminder_days'] = '0';
        $this->assertSame(1, $this->cheque->countNeedingAttention());
    }

    public function testIsInUse_RejectsNumbersOfReturnedCheques(): void
    {
        $cheque = $this->issueCheque('5', number: 'A-1001');
        $this->assertTrue($this->cheque->isInUse('A-1001', 'BOC'));
        $this->assertFalse($this->cheque->isInUse('A-1001', 'HNB'));

        $this->cheque->changeStatus($cheque, SupplierCheque::BOUNCED, 1);
        $this->assertFalse($this->cheque->isInUse('A-1001', 'BOC'));
    }

    public function testGetOpenAccounts_AcceptsDebtsAndUnclearedChequesOnly(): void
    {
        $settled = $this->createSupplier('Settled');
        $this->receiveOnAccount(1, supplierId: $settled);
        $this->account->addPayment($settled, '2.50', 'Cash', '', '', 1);
        $this->receiveOnAccount(10);
        $this->issueCheque('25', '2027-02-10');
        $this->issueCheque('5', '2027-01-10');

        $accounts = array_column($this->account->getOpenAccounts(), null, 'person_id');

        $this->assertArrayNotHasKey($settled, $accounts);
        $row = $accounts[$this->supplierId];
        $this->assertSame(['-5.00', '30.00', '2027-01-10'], [$row['balance'], $row['pending'], $row['next_due']]);
        $this->assertSame([], $this->account->getOpenAccounts('no such supplier'));
        $this->assertContains((string) $this->supplierId, array_map(strval(...), array_column($this->account->getOpenAccounts('Acme'), 'person_id')));
    }
}
