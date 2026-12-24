<?php

namespace Tests\Models;

use App\Database\Migrations\AddCustomerMobile;
use App\Models\Customer;
use App\Models\LoyaltyTransaction;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\OSPOS;
use Tests\Support\ConcurrentDbRaceTrait;
use Tests\Support\RewardCustomerFixtureTrait;

/**
 * Regression tests: adjustRewardPoints() must apply
 * its balance check and its write in a single atomic UPDATE, so that two
 * concurrent reward-point spends against the same customer can never both
 * read the same stale balance and double-spend it.
 */
class CustomerRewardPointsTest extends CIUnitTestCase
{
    use RewardCustomerFixtureTrait;
    use DatabaseTestTrait;
    use ConcurrentDbRaceTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    public static function setUpBeforeClass(): void
    {
        $seeder = Database::seeder('tests');
        $seeder->call('TestDatabaseBootstrapSeeder');
    }

    protected function setUp(): void
    {
        parent::setUp();
    }

    protected function createCustomerWithPoints(int $points): int
    {
        $db = \Config\Database::connect();

        $db->table('people')->insert([
            'first_name'   => 'Reward',
            'last_name'    => 'Customer',
            'phone_number' => '555-0100',
            'email'        => 'reward-customer-' . uniqid() . '@test.com',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $personId = (int) $db->insertID();

        $db->table('customers')->insert([
            'person_id'   => $personId,
            'employee_id' => 1,
            'points'      => $points,
        ]);

        return $personId;
    }

    protected function getCustomerPoints(int $personId): int
    {
        $row = \Config\Database::connect()->table('customers')
            ->where('person_id', $personId)
            ->get()
            ->getRow();

        return (int) $row->points;
    }

    public function testAdjustRewardPointsIncrementSucceeds(): void
    {
        $personId      = $this->createCustomerWithPoints(10);
        $customerModel = model(Customer::class);

        $result = $customerModel->adjustRewardPoints($personId, 5);

        $this->assertTrue($result);
        $this->assertSame(15, $this->getCustomerPoints($personId));
    }

    public function testAdjustRewardPointsDecrementSucceedsWithSufficientPoints(): void
    {
        $personId      = $this->createCustomerWithPoints(100);
        $customerModel = model(Customer::class);

        $result = $customerModel->adjustRewardPoints($personId, -40);

        $this->assertTrue($result);
        $this->assertSame(60, $this->getCustomerPoints($personId));
    }

    public function testAdjustRewardPointsDecrementFailsWithInsufficientPoints(): void
    {
        $personId      = $this->createCustomerWithPoints(20);
        $customerModel = model(Customer::class);

        $result = $customerModel->adjustRewardPoints($personId, -40);

        $this->assertFalse($result);
        $this->assertSame(20, $this->getCustomerPoints($personId));
    }

    public function testAdjustRewardPointsDecrementExactBalanceSucceeds(): void
    {
        $personId      = $this->createCustomerWithPoints(40);
        $customerModel = model(Customer::class);

        $result = $customerModel->adjustRewardPoints($personId, -40);

        $this->assertTrue($result);
        $this->assertSame(0, $this->getCustomerPoints($personId));
    }

    public function testAdjustRewardPointsConcurrentDecrementsOneWins(): void
    {
        $personId = $this->createCustomerWithPoints(100);

        [$result1, $result2] = $this->raceTwoProcesses(
            'rewardPoints',
            [$personId, -60],
            [$personId, -60]
        );

        $this->assertSame(1, (int) $result1 + (int) $result2);
        $this->assertSame(40, $this->getCustomerPoints($personId));
    }

    public function testDelete_AcceptsPrivacyEnforcement(): void
    {
        $customerId = $this->createRewardCustomer(25);
        $config     = config(OSPOS::class);
        $previous   = $config->settings['enforce_privacy'] ?? '';
        $config->settings['enforce_privacy'] = '1';

        try {
            $this->assertTrue((bool) model(Customer::class)->delete($customerId));
        } finally {
            $config->settings['enforce_privacy'] = $previous;
        }

        $this->assertSame(0.0, $this->rewardBalance($customerId));
        $this->assertSame('0.00', model(LoyaltyTransaction::class)->getHistory($customerId)[0]['balance_after']);
    }

    public function testDelete_ReleasesMobileNumber(): void
    {
        $customer = model(Customer::class);
        $first    = $customer->enroll('+94711111111', '', 1);
        $customer->delete($first);

        $second = $customer->enroll('+94711111111', 'Nimal', 1);

        $this->assertNotSame($first, $second);
        $this->assertSame($second, $customer->findByMobile('+94711111111'));
    }

    public function testSaveCustomer_KeepsMobileNumberWithItsFirstOwner(): void
    {
        $customer = model(Customer::class);
        $owner    = $customer->enroll('+94722222222', 'Kamala', 1);
        $person   = ['first_name' => 'Same', 'last_name' => 'Phone', 'phone_number' => '0722222222', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
        $data     = ['employee_id' => 1];

        $this->assertTrue((bool) $customer->save_customer($person, $data));
        $this->assertNull($data['mobile']);
        $this->assertSame($owner, $customer->findByMobile('+94722222222'));
        $this->assertSame((string) $owner, (string) $customer->get_search_suggestions('072 222')[0]['value']);
    }

    public function testMigration_ReadsMobileNumbersFromPhoneNumbers(): void
    {
        $migration = new AddCustomerMobile();
        $migration->down();
        $db = Database::connect();
        $db->table('people')->update(['phone_number' => ''], ['person_id >' => 0]);
        $first  = $this->createRewardCustomer();
        $second = $this->createRewardCustomer();

        $migration->up();

        $this->assertSame($first, model(Customer::class)->findByMobile('+94771234567'));
        $this->assertNull(model(Customer::class)->get_info($second)->mobile);
    }
}
