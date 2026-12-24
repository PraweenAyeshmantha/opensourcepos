<?php

namespace Tests\Controllers;

use App\Models\LoyaltyTransaction;
use CodeIgniter\Database\Config;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\OSPOS;
use Tests\Support\PageRenderTrait;
use Tests\Support\RewardCustomerFixtureTrait;

/**
 * @internal
 */
final class CustomersControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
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

        $this->assertStringContainsString('css/people_lists.css?v=4', $body);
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
}
