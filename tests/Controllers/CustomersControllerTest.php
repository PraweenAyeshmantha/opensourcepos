<?php

namespace Tests\Controllers;

use App\Models\LoyaltyTransaction;
use CodeIgniter\Database\Config;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\PageRenderTrait;
use Tests\Support\RewardCustomerFixtureTrait;

/**
 * @internal
 */
final class CustomersControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use EmployeeFixtureTrait;
    use FeatureTestTrait;
    use PageRenderTrait;
    use RewardCustomerFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private static bool $doneBootstrap = false;

    protected function setUp(): void
    {
        if (! self::$doneBootstrap) {
            Config::seeder($this->DBGroup)->call('App\Database\Seeds\TestDatabaseBootstrapSeeder');
            Config::connect($this->DBGroup)->close();
            self::$doneBootstrap = true;
        }

        parent::setUp();
        config(OSPOS::class)->update_settings();
        $this->withSession(['person_id' => 1, 'menu_group' => 'office']);
    }

    public function testGetIndex_RendersModernList(): void
    {
        $body = $this->renderPage('/customers');

        $this->assertStringContainsString('css/people_lists.css?v=5', $body);
        $this->assertStringContainsString('class="pl-page"', $body);
        $this->assertStringContainsString(lang('Customers.list_subtitle'), $body);
        $this->assertMatchesRegularExpression('/class="btn pl-btn pl-btn-primary modal-dlg"[^>]*data-href="customers\/view"/', $body);
        $this->assertMatchesRegularExpression('/class="btn pl-btn modal-dlg"[^>]*data-href="customers\/csvImport"/', $body);
        $this->assertStringContainsString('id="delete" class="btn pl-btn pl-btn-danger"', $body);
        $this->assertStringContainsString('id="email" class="btn pl-btn"', $body);
        $this->assertStringContainsString(json_encode(lang('Customers.name')), $body);
        $this->assertStringContainsString("uniqueId: 'people.person_id'", $body);
    }

    public function testGetView_RendersModernDialogAndKeepsFields(): void
    {
        $response = $this->get('/customers/view');
        $response->assertStatus(200);
        $body = $response->response()->getBody();

        $this->assertStringContainsString("$('#customer_form').closest('.modal')", $body);
        $this->assertStringContainsString(lang('Customers.section_account'), $body);
        $this->assertMatchesRegularExpression('/<input type="checkbox" name="consent" value="1"[^>]*id="consent"[^>]*class="pl-switch"/', $body);
        $this->assertMatchesRegularExpression('/<input type="checkbox" name="taxable" value="1"[^>]*id="taxable"[^>]*class="pl-switch"/', $body);
        $this->assertStringContainsString('<span>' . lang('Customers.discount_percent') . '</span>', $body);
        $this->assertStringContainsString('<span>' . lang('Customers.discount_fixed') . '</span>', $body);

        foreach (['first_name', 'last_name', 'email', 'phone_number', 'discount_type', 'discount', 'company_name', 'account_number', 'tax_id'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $body, $field);
        }
    }

    public function testGetView_ShowsPointsHistoryWhenRewardsAreOn(): void
    {
        $customerId = $this->createRewardCustomer(null, 2);
        model(LoyaltyTransaction::class)->record($customerId, LoyaltyTransaction::EARN, 15.5, 321, 1);

        config(OSPOS::class)->settings['customer_reward_enable'] = 1;
        $body = $this->get("/customers/view/{$customerId}")->response()->getBody();

        $this->assertStringContainsString('id="customer_points_history"', $body);
        $this->assertStringContainsString('POS 321', $body);
        $this->assertStringContainsString('+15.5<', $body);

        config(OSPOS::class)->settings['customer_reward_enable'] = 0;
        $body = $this->get("/customers/view/{$customerId}")->response()->getBody();

        $this->assertStringNotContainsString('id="customer_points_history"', $body);
    }

    public function testAdjustPoints_RecordsReasonAndEmployee(): void
    {
        $customerId = $this->createRewardCustomer(20, 2);

        $result = $this->adjustPoints($customerId, ['direction' => 'add', 'points' => '5.5', 'reason' => 'Missed <b>sale</b>']);

        $this->assertTrue($result['success']);
        $this->assertSame(25.5, (float) $result['balance']);
        $this->assertStringContainsString('Missed &lt;b&gt;sale', $result['history']);

        $this->assertTrue($this->adjustPoints($customerId, ['direction' => 'take', 'points' => '25.5', 'reason' => 'Mistake'])['success']);
        $this->seeInDatabase('customers', ['person_id' => $customerId, 'points' => 0]);
        $this->seeInDatabase('loyalty_transactions', ['customer_id' => $customerId, 'type' => 'adjust', 'points' => -25.5, 'employee_id' => 1, 'note' => 'Mistake', 'sale_id' => null]);
    }

    /**
     * @dataProvider provideAdjustPoints_RejectsWrongInput
     */
    public function testAdjustPoints_RejectsWrongInput(array $change, string $message): void
    {
        $customerId = $this->createRewardCustomer(20, 2);

        $result = $this->adjustPoints($customerId, $change + ['direction' => 'add', 'points' => '5', 'reason' => 'Test']);

        $this->assertFalse($result['success']);
        $this->assertSame(lang("Customers.{$message}"), $result['message']);
        $this->seeInDatabase('customers', ['person_id' => $customerId, 'points' => 20]);
        $this->dontSeeInDatabase('loyalty_transactions', ['customer_id' => $customerId]);
    }

    public static function provideAdjustPoints_RejectsWrongInput(): iterable
    {
        yield 'more than the balance' => [['direction' => 'take', 'points' => '20.01'], 'points_adjust_too_many'];

        yield 'nothing' => [['points' => '0'], 'points_adjust_invalid'];

        yield 'empty' => [['points' => ''], 'points_adjust_invalid'];

        yield 'negative' => [['points' => '-5'], 'points_adjust_invalid'];

        yield 'text' => [['points' => '5abc'], 'points_adjust_invalid'];

        yield 'too large' => [['points' => '1000001'], 'points_adjust_invalid'];

        yield 'unknown direction' => [['direction' => 'set'], 'points_adjust_invalid'];

        yield 'no reason' => [['reason' => '  '], 'points_adjust_reason_required'];

        yield 'long reason' => [['reason' => str_repeat('a', 256)], 'points_adjust_reason_required'];
    }

    public function testAdjustPoints_RejectsEmployeeWithoutGrant(): void
    {
        $customerId = $this->createRewardCustomer(20, 2);
        $employeeId = $this->createEmployee('Till', 'Only', 'till' . uniqid() . '@test.com', 'till_' . uniqid(), '555-1234', [['permission_id' => 'customers', 'menu_group' => 'home']]);
        $this->withSession(['person_id' => $employeeId, 'menu_group' => 'home']);

        $this->assertFalse($this->adjustPoints($customerId, ['direction' => 'add', 'points' => '5', 'reason' => 'Test'])['success']);
        $this->seeInDatabase('customers', ['person_id' => $customerId, 'points' => 20]);

        // The page itself must stay open to an employee who only has the Customers module.
        $response = $this->get("/customers/view/{$customerId}");
        $response->assertStatus(200);
        $this->assertStringNotContainsString('id="points_adjust"', $response->response()->getBody());
    }

    public function testAdjustPoints_RejectsWhileRewardsAreOff(): void
    {
        $customerId = $this->createRewardCustomer(20, 2);

        $this->assertFalse($this->adjustPoints($customerId, ['direction' => 'add', 'points' => '5', 'reason' => 'Test'], 0)['success']);
        $this->seeInDatabase('customers', ['person_id' => $customerId, 'points' => 20]);
    }

    public function testGetView_OffersPointsCorrectionBeforeAnyHistory(): void
    {
        $customerId = $this->createRewardCustomer(null, 2);
        config(OSPOS::class)->settings['customer_reward_enable'] = 1;

        $this->assertStringContainsString('id="points_adjust"', $this->get("/customers/view/{$customerId}")->response()->getBody());
        $this->assertStringNotContainsString('id="points_adjust"', $this->get('/customers/view')->response()->getBody());
    }

    private function adjustPoints(int $customerId, array $change, int $rewards = 1): array
    {
        config(OSPOS::class)->settings['customer_reward_enable'] = $rewards;

        return json_decode($this->post("/customers/adjustPoints/{$customerId}", $change)->getJSON(), true);
    }
}
