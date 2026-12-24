<?php

namespace Tests\Models;

use App\Database\Migrations\CreateLoyaltyTransactions;
use App\Models\LoyaltyTransaction;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Tests\Support\RewardCustomerFixtureTrait;

/**
 * @internal
 */
final class LoyaltyTransactionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use RewardCustomerFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        Database::seeder('tests')->call('TestDatabaseBootstrapSeeder');
    }

    public function testRecord_AddsPointsToCustomerCreatedWithoutBalance(): void
    {
        $customerId = $this->createRewardCustomer();

        $moved = model(LoyaltyTransaction::class)->record($customerId, LoyaltyTransaction::EARN, 15.5, 7, 1);

        $this->assertSame(15.5, $moved);
        $this->assertSame(15.5, $this->rewardBalance($customerId));

        $history = model(LoyaltyTransaction::class)->getHistory($customerId);
        $this->assertCount(1, $history);
        $this->assertSame('15.50', $history[0]['balance_after']);
        $this->assertSame('7', (string) $history[0]['sale_id']);
    }

    public function testGetSaleSummary_KeepsBalanceOfTheSale(): void
    {
        $customerId = $this->createRewardCustomer(800);
        $loyalty    = model(LoyaltyTransaction::class);
        $loyalty->record($customerId, LoyaltyTransaction::REDEEM, -500, 900101, 1);
        $loyalty->record($customerId, LoyaltyTransaction::EARN, 5.5, 900101, 1);
        $loyalty->record($customerId, LoyaltyTransaction::EARN, 20, 900102, 1);
        $loyalty->reverseSale(900101, 1);

        $this->assertSame(['earned' => 5.5, 'used' => 500.0, 'balance' => 305.5], $loyalty->getSaleSummary(900101, $customerId));
        $this->assertNull($loyalty->getSaleSummary(900101, $this->createRewardCustomer(1)));
        $this->assertNull($loyalty->getSaleSummary(900103, $customerId));
    }

    public function testGetSaleSummary_IgnoresPointsGivenBeforeReversal(): void
    {
        $customerId = $this->createRewardCustomer(100);
        $loyalty    = model(LoyaltyTransaction::class);
        $loyalty->record($customerId, LoyaltyTransaction::EARN, 5, 900201, 1);
        $loyalty->reverseSale(900201, 1);
        $loyalty->record($customerId, LoyaltyTransaction::EARN, 5, 900201, 1);

        $this->assertSame(['earned' => 5.0, 'used' => 0.0, 'balance' => 105.0], $loyalty->getSaleSummary(900201, $customerId));
        $this->assertSame(5.0, $loyalty->getSalePoints(900201));
        $this->assertNull($loyalty->getSalePoints(900202));
    }

    public function testRecord_RejectsSpendingMoreThanBalance(): void
    {
        $customerId = $this->createRewardCustomer(20);

        $this->assertNull(model(LoyaltyTransaction::class)->record($customerId, LoyaltyTransaction::REDEEM, -20.01, 1, 1));
        $this->assertSame(20.0, $this->rewardBalance($customerId));
        $this->assertSame([], model(LoyaltyTransaction::class)->getHistory($customerId));
    }

    public function testRecord_TakesOnlyWhatIsLeftWhenLimited(): void
    {
        $customerId = $this->createRewardCustomer(20);

        $this->assertSame(-20.0, model(LoyaltyTransaction::class)->record($customerId, LoyaltyTransaction::REVERSE, -50, 1, 1, true));
        $this->assertSame(0.0, $this->rewardBalance($customerId));
    }

    public function testRecord_RejectsUnknownCustomer(): void
    {
        $this->assertNull(model(LoyaltyTransaction::class)->record(NEW_ENTRY, LoyaltyTransaction::REDEEM, -5, 1, 1));
    }

    public function testReverseSale_IsSafeToRepeat(): void
    {
        $customerId = $this->createRewardCustomer(100);
        $loyalty    = model(LoyaltyTransaction::class);
        $loyalty->record($customerId, LoyaltyTransaction::REDEEM, -40, 900001, 1);
        $loyalty->record($customerId, LoyaltyTransaction::EARN, 6, 900001, 1);

        $loyalty->reverseSale(900001, 1);
        $loyalty->reverseSale(900001, 1);

        $this->assertSame(100.0, $this->rewardBalance($customerId));
        $this->assertCount(3, $loyalty->getHistory($customerId));
    }

    public function testMigration_KeepsBalancesAndRepairsEmptyOnes(): void
    {
        $migration = new CreateLoyaltyTransactions();
        $migration->down();
        $withPoints = $this->createRewardCustomer(25);
        $empty      = $this->createRewardCustomer();

        $migration->up();
        // The rebuilt table lacks what a later migration added.
        Database::forge()->addColumn('loyalty_transactions', ['note' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true]]);

        $this->assertSame(25.0, $this->rewardBalance($withPoints));
        $this->assertSame(0.0, $this->rewardBalance($empty));

        $history = model(LoyaltyTransaction::class)->getHistory($withPoints);
        $this->assertCount(1, $history);
        $this->assertSame(LoyaltyTransaction::OPENING, $history[0]['type']);
        $this->assertSame([], model(LoyaltyTransaction::class)->getHistory($empty));
    }
}
