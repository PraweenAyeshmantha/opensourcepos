<?php

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use App\Models\Appconfig;
use App\Models\Employee;
use App\Models\OfflineDevice;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;
use Config\OSPOS;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\TaxFixtureTrait;

class ConfigTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use EmployeeFixtureTrait;
    use FeatureTestTrait;
    use TaxFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();
    }

    private function signedIn(): static
    {
        return $this->withSession(['person_id' => 1, 'menu_group' => 'office']);
    }

    protected function resetSession(): void
    {
        $this->withSession(['person_id' => 1, 'menu_group' => 'office']);
    }

    public function testSaveApprovals_AcceptsValidRules(): void
    {
        $this->resetSession();

        try {
            $response = $this->post('/config/saveApprovals', $this->approvalPayload());

            $this->assertTrue(json_decode($response->getJSON(), true)['success']);
            $settings = config(OSPOS::class)->settings;
            $this->assertSame('1', (string) $settings['approvals_enabled']);
            $this->assertSame('12.5', (string) $settings['approval_discount_percent']);
            $this->assertSame('no_receipt', (string) $settings['approval_returns']);
        } finally {
            $this->post('/config/saveApprovals', []);
        }
    }

    public function testSaveApprovals_KeepsRulesWhenSwitchedOff(): void
    {
        $this->resetSession();
        $this->post('/config/saveApprovals', $this->approvalPayload());
        $this->resetSession();

        $response = $this->post('/config/saveApprovals', []);

        $this->assertTrue(json_decode($response->getJSON(), true)['success']);
        $settings = config(OSPOS::class)->settings;
        $this->assertSame('0', (string) $settings['approvals_enabled']);
        $this->assertSame('12.5', (string) $settings['approval_discount_percent']);
    }

    public function testSaveApprovals_AcceptsRulesWhileSwitchedOff(): void
    {
        $this->resetSession();
        $payload = $this->approvalPayload(['approval_discount_percent' => '20']);
        unset($payload['approvals_enabled']);

        $response = $this->post('/config/saveApprovals', $payload);

        $this->assertTrue(json_decode($response->getJSON(), true)['success']);
        $settings = config(OSPOS::class)->settings;
        $this->assertSame('0', (string) $settings['approvals_enabled']);
        $this->assertSame('20', (string) $settings['approval_discount_percent']);
    }

    public function testSaveApprovals_RejectsPercentOverHundred(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveApprovals', $this->approvalPayload(['approval_discount_percent' => '101']));

        $this->assertFalse(json_decode($response->getJSON(), true)['success']);
        $this->assertNotSame('1', (string) (config(OSPOS::class)->settings['approvals_enabled'] ?? '0'));
    }

    public function testSaveApprovals_RejectsUnknownReturnRule(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveApprovals', $this->approvalPayload(['approval_returns' => 'sometimes']));

        $this->assertFalse(json_decode($response->getJSON(), true)['success']);
    }

    public function testSaveCustomerDisplay_AcceptsSwitchAndWelcomeLine(): void
    {
        $this->resetSession();

        try {
            $response = $this->post('/config/saveCustomerDisplay', ['customer_display_enabled' => '1', 'customer_display_auto_open' => '1', 'customer_display_fullscreen' => '1', 'customer_display_member' => '1', 'customer_display_message' => '  Ayubowan!  ']);

            $result = json_decode($response->getJSON(), true);
            $this->assertTrue($result['success']);
            $this->assertSame([], $result['images']);
            $settings = config(OSPOS::class)->settings;
            $this->assertSame('1', (string) $settings['customer_display_enabled']);
            $this->assertSame('1', (string) $settings['customer_display_auto_open']);
            $this->assertSame('1', (string) $settings['customer_display_fullscreen']);
            $this->assertSame('1', (string) $settings['customer_display_member']);
            $this->assertSame('Ayubowan!', (string) $settings['customer_display_message']);
        } finally {
            $this->resetSession();
            $this->post('/config/saveCustomerDisplay', []);
        }

        $this->assertSame('0', (string) config(OSPOS::class)->settings['customer_display_enabled']);
        $this->assertSame('0', (string) config(OSPOS::class)->settings['customer_display_auto_open']);
        $this->assertSame('0', (string) config(OSPOS::class)->settings['customer_display_fullscreen']);
        $this->assertSame('0', (string) config(OSPOS::class)->settings['customer_display_member']);
    }

    public function testOffline_RegistersAndRemovesAComputerOnlyWhileOn(): void
    {
        $this->signedIn()->post('/config/saveOffline', [])->assertStatus(200);
        $refused = $this->signedIn()->post('/config/addOfflineDevice', ['name' => 'Counter 1']);
        $this->assertFalse(json_decode($refused->getJSON(), true)['success']);

        $this->signedIn()->post('/config/saveOffline', ['offline_enabled' => '1'])->assertStatus(200);
        $this->assertFalse(json_decode($this->signedIn()->post('/config/addOfflineDevice', ['name' => ' '])->getJSON(), true)['success']);
        $device = json_decode($this->signedIn()->post('/config/addOfflineDevice', ['name' => 'Counter 1'])->getJSON(), true)['device'];
        $this->assertSame('T' . $device['id'], $device['code']);
        $this->assertSame($device['id'], (int) model(OfflineDevice::class)->findByToken($device['token'])->device_id);

        $page = $this->renderSettings();
        $this->assertStringContainsString('data-device="' . $device['id'] . '"', $page);
        $this->assertStringNotContainsString($device['token'], $page);

        $this->signedIn()->post('/config/removeOfflineDevice', ['device_id' => $device['id']])->assertStatus(200);
        $this->assertNotContains($device['id'], array_map(static fn (object $row): int => (int) $row->device_id, model(OfflineDevice::class)->active()));

        // Turning it off keeps what is needed to send the sales that are still waiting.
        $this->signedIn()->post('/config/saveOffline', [])->assertStatus(200);
        $settings = config(OSPOS::class)->settings;
        $this->assertSame(['0', '1'], [$settings['offline_enabled'], $settings['offline_used']]);
    }

    public function testSaveCustomerDisplay_RejectsLongWelcomeLine(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveCustomerDisplay', ['customer_display_enabled' => '1', 'customer_display_message' => str_repeat('a', 121)]);

        $this->assertFalse(json_decode($response->getJSON(), true)['success']);
        $this->assertNotSame('1', (string) (config(OSPOS::class)->settings['customer_display_enabled'] ?? '0'));
    }

    public function testSaveCustomerDisplay_AcceptsRemovingPicture(): void
    {
        $directory = FCPATH . 'uploads/customer_display';
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        $kept    = '0123456789abcdef.png';
        $removed = 'fedcba9876543210.jpg';
        file_put_contents("$directory/$kept", 'kept');
        file_put_contents("$directory/$removed", 'removed');
        model(Appconfig::class)->batch_save(['customer_display_images' => "$kept,$removed"]);
        $this->resetSession();

        try {
            $response = $this->post('/config/saveCustomerDisplay', ['customer_display_remove' => [$removed, '../../index.php']]);

            $result = json_decode($response->getJSON(), true);
            $this->assertTrue($result['success']);
            $this->assertSame([$kept], array_column($result['images'], 'name'));
            $this->assertSame($kept, (string) config(OSPOS::class)->settings['customer_display_images']);
            $this->assertFileDoesNotExist("$directory/$removed");
            $this->assertFileExists("$directory/$kept");
            $this->assertFileExists(FCPATH . 'index.php');
        } finally {
            foreach ([$kept, $removed] as $name) {
                if (is_file("$directory/$name")) {
                    unlink("$directory/$name");
                }
            }
            model(Appconfig::class)->batch_save(['customer_display_images' => '']);
        }
    }

    private function approvalPayload(array $overrides = []): array
    {
        return array_merge([
            'approvals_enabled'         => '1',
            'approval_discount'         => '1',
            'approval_discount_percent' => '12.5',
            'approval_discount_amount'  => '0',
            'approval_returns'          => 'no_receipt',
            'approval_return_amount'    => '0',
        ], $overrides);
    }

    // ========== Valid Mailpath Tests ==========

    public function testValidMailpath_AcceptsStandardPath(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveEmail', [
            'protocol' => 'sendmail',
            'mailpath' => '/usr/sbin/sendmail'
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testValidMailpath_AcceptsPathWithDots(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveEmail', [
            'protocol' => 'sendmail',
            'mailpath' => '/usr/local/bin/sendmail.local'
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testValidMailpath_AcceptsEmptyStringForNonSendmailProtocol(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveEmail', [
            'protocol' => 'mail',
            'mailpath' => ''
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testSendmailProtocol_RequiresMailpath(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveEmail', [
            'protocol' => 'sendmail',
            'mailpath' => ''
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('invalid', strtolower($result['message']));
    }

    public function testNonSendmailProtocol_RejectsMaliciousMailpath(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveEmail', [
            'protocol' => 'smtp',
            'mailpath' => '/usr/sbin/sendmail; cat /etc/passwd'
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('invalid', strtolower($result['message']));
    }

    // ========== Command Injection Prevention Tests ==========

    public function testMailpath_RejectsCommandInjection_Semicolon(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveEmail', [
            'protocol' => 'sendmail',
            'mailpath' => '/usr/sbin/sendmail; cat /etc/passwd'
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('invalid', strtolower($result['message']));
    }

    public function testMailpath_AcceptsPathWithTrailingArgs(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveEmail', [
            'protocol' => 'sendmail',
            'mailpath' => '/usr/sbin/sendmail -t -i'
        ]);

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    // ========== postSaveLocale: payment_reference_code_min / max ==========

    private function baseLocalePayload(array $overrides = []): array
    {
        return array_merge([
            'language'         => 'en:english',
            'currency_symbol'  => '$',
            'currency_code'    => 'USD',
            'timezone'         => 'UTC',
            'dateformat'       => 'Y-m-d',
            'timeformat'       => 'H:i',
            'number_locale'    => 'en_US',
            'currency_decimals' => '2',
            'tax_decimals'     => '2',
            'quantity_decimals' => '2',
            'cash_decimals'    => '2',
            'country_codes'    => 'US',
            'payment_options_order' => '',
            'cash_rounding_code'    => '',
            'financial_year'        => '1',
            'payment_reference_code_min' => '3',
            'payment_reference_code_max' => '20',
        ], $overrides);
    }

    public function testSaveLocale_AcceptsValidReferenceCodeMinMax(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveLocale', $this->baseLocalePayload([
            'payment_reference_code_min' => '3',
            'payment_reference_code_max' => '20',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testSaveLocale_AcceptsMinEqualToMax(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveLocale', $this->baseLocalePayload([
            'payment_reference_code_min' => '10',
            'payment_reference_code_max' => '10',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testSaveLocale_RejectsNonNumericReferenceCodeLimits(): void
    {
        $this->resetSession();

        // Non-numeric values fail integer validation, so the controller returns success===false.
        $response = $this->post('/config/saveLocale', $this->baseLocalePayload([
            'payment_reference_code_min' => 'abc',
            'payment_reference_code_max' => 'xyz',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testSaveLocale_RejectsZeroReferenceCodeMin(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveLocale', $this->baseLocalePayload([
            'payment_reference_code_min' => '0',
            'payment_reference_code_max' => '20',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testSaveLocale_RejectsNegativeReferenceCodeMin(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveLocale', $this->baseLocalePayload([
            'payment_reference_code_min' => '-1',
            'payment_reference_code_max' => '20',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testSaveLocale_RejectsMaxLessThanMin(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveLocale', $this->baseLocalePayload([
            'payment_reference_code_min' => '10',
            'payment_reference_code_max' => '5',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    // ========== postSaveLocale: language_code allow-list (GHSA) ==========

    public function testSaveLocale_RejectsPathTraversalLanguageCode(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveLocale', $this->baseLocalePayload([
            'language' => '../../public/uploads:evil',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('language', strtolower($result['message']));
    }

    public function testSaveLocale_RejectsLanguageCodeWithBackslash(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveLocale', $this->baseLocalePayload([
            'language' => '..\\..\\public\\uploads:evil',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testSaveLocale_RejectsUnknownLanguage(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveLocale', $this->baseLocalePayload([
            'language' => 'xx:nonexistent',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testSaveLocale_RejectsCaseMismatchedLanguage(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveLocale', $this->baseLocalePayload([
            'language' => 'en:English',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    // ========== postSaveGeneral: theme validation ==========

    private function baseGeneralPayload(array $overrides = []): array
    {
        return array_merge([
            'theme'                          => 'flatly',
            'login_form'                     => 'floating_labels',
            'default_sales_discount_type'    => '',
            'default_sales_discount'         => '0.00',
            'default_receivings_discount_type' => '',
            'default_receivings_discount'    => '0.00',
            'enforce_privacy'                => '',
            'receiving_calculate_average_price' => '',
            'lines_per_page'                 => '20',
            'notify_horizontal_position'     => 'bottom',
            'notify_vertical_position'       => 'right',
            'image_max_width'                => '1000',
            'image_max_height'               => '1000',
            'image_max_size'                 => '5120',
            'image_allowed_types'            => ['jpg', 'jpeg', 'gif', 'png'],
            'gcaptcha_enable'                => '',
            'gcaptcha_secret_key'            => '',
            'gcaptcha_site_key'              => '',
            'suggestions_first_column'       => 'name',
            'suggestions_second_column'      => '',
            'suggestions_third_column'       => '',
            'giftcard_number'                => '',
            'derive_sale_quantity'           => '',
            'multi_pack_enabled'             => '',
            'include_hsn'                    => '',
            'category_dropdown'              => '',
            'show_office_group'              => '',
        ], $overrides);
    }

    /**
     * Posts every schedule row as the settings form does: unticked, with each yearly theme on its usual season.
     */
    private function seasonalSchedulePayload(array $overrides = []): array
    {
        $rows = [];
        foreach (SEASONAL_THEMES as $theme) {
            if (in_array($theme, SEASONAL_MOVING_THEMES, true)) {
                $rows[$theme] = ['start' => '', 'end' => ''];
                continue;
            }

            [$start, $end] = SEASONAL_YEARLY_DATES[$theme];
            $rows[$theme] = [
                'start_day'   => (string) (int) substr($start, 3),
                'start_month' => (string) (int) substr($start, 0, 2),
                'end_day'     => (string) (int) substr($end, 3),
                'end_month'   => (string) (int) substr($end, 0, 2),
            ];
        }

        return array_replace($rows, $overrides);
    }

    public function testSaveGeneral_AcceptsValidTheme(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'theme' => 'darkly',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testSaveGeneral_AcceptsEmptyTheme(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'theme' => '',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    public function testSaveGeneral_RejectsUnknownTheme(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'theme' => 'nonexistent',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('theme', strtolower($result['message']));
    }

    public function testSaveGeneral_RejectsXssPayloadInTheme(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'theme' => 'x" onerror="alert(document.domain)" x="',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('theme', strtolower($result['message']));
    }

    public function testSaveGeneral_RejectsNonThemeDirectory(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'theme' => 'fonts',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('theme', strtolower($result['message']));
    }

    public function testPostSaveGeneral_AcceptsChristmasSeasonalTheme(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'seasonal_theme'  => 'christmas',
            'seasonal_period' => 'always',
        ]));

        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_theme', 'value' => 'christmas']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_period', 'value' => 'always']);
    }

    public function testPostSaveGeneral_AcceptsModernPosUi(): void
    {
        $this->resetSession();

        try {
            $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload(['pos_ui' => POS_UI_MODERN]));

            $this->assertTrue(json_decode($response->getJSON(), true)['success']);
            $this->seeInDatabase('app_config', ['key' => 'pos_ui', 'value' => POS_UI_MODERN]);
        } finally {
            model(Appconfig::class)->save(['pos_ui' => POS_UI_TRADITIONAL]);
        }
    }

    public function testPostSaveGeneral_AcceptsScannerPosUi(): void
    {
        $this->resetSession();

        try {
            $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload(['pos_ui' => POS_UI_SCANNER]));

            $this->assertTrue(json_decode($response->getJSON(), true)['success']);
            $this->seeInDatabase('app_config', ['key' => 'pos_ui', 'value' => POS_UI_SCANNER]);
        } finally {
            model(Appconfig::class)->save(['pos_ui' => POS_UI_TRADITIONAL]);
        }
    }

    public function testPostSaveGeneral_AcceptsMissingPosUiAsTraditional(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload());

        $this->assertTrue(json_decode($response->getJSON(), true)['success']);
        $this->seeInDatabase('app_config', ['key' => 'pos_ui', 'value' => POS_UI_TRADITIONAL]);
    }

    public function testPostSaveGeneral_RejectsUnknownPosUi(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload(['pos_ui' => '"><script>alert(1)</script>']));

        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->dontSeeInDatabase('app_config', ['key' => 'pos_ui', 'value' => '"><script>alert(1)</script>']);
    }

    public function testGeneralConfigView_AcceptsPosUiSelection(): void
    {
        $view = fn (array $config): string => view('configs/general_config', [
            'config'                       => $config,
            'themes'                       => ['flatly' => 'flatly'],
            'image_allowed_types'          => ['jpg' => 'jpg'],
            'selected_image_allowed_types' => ['jpg'],
            'show_office_group'            => false,
            'controller_name'              => 'config',
        ]);
        $withoutSetting = config(OSPOS::class)->settings;
        unset($withoutSetting['pos_ui']);

        $this->assertStringContainsString('<option value="modern" selected="selected">', $view(['pos_ui' => POS_UI_MODERN] + $withoutSetting));
        $this->assertStringContainsString('<option value="scanner" selected="selected">', $view(['pos_ui' => POS_UI_SCANNER] + $withoutSetting));
        $this->assertStringContainsString('<option value="traditional" selected="selected">', $view($withoutSetting));
    }

    public function testGeneralConfigView_AcceptsSeasonalSchedule(): void
    {
        $settings = ['seasonal_period' => 'dates'];
        foreach (SEASONAL_THEMES as $theme) {
            $settings["seasonal_{$theme}_enabled"] = $theme === 'vesak';
            $settings["seasonal_{$theme}_start"] = SEASONAL_YEARLY_DATES[$theme][0] ?? '';
            $settings["seasonal_{$theme}_end"] = SEASONAL_YEARLY_DATES[$theme][1] ?? '';
        }

        $body = view('configs/general_config', [
            'config'                       => array_merge(config(OSPOS::class)->settings, $settings),
            'themes'                       => ['flatly' => 'flatly'],
            'image_allowed_types'          => ['jpg' => 'jpg'],
            'selected_image_allowed_types' => ['jpg'],
            'show_office_group'            => false,
            'controller_name'              => 'config',
        ]);

        $this->assertStringContainsString('id="seasonal_schedule" class="form-group form-group-sm"', $body);
        $this->assertStringContainsString('name="seasonal_schedule[newyear][start_month]"', $body);
        $this->assertStringContainsString('name="seasonal_schedule[perahera][end]"', $body);
        $this->assertStringContainsString(esc(lang('Config.seasonal_dates_missing', ['themes' => lang('Config.seasonal_theme_vesak')])), $body);
    }

    public function testPostSaveGeneral_AcceptsAnySeasonalThemeWhenAlways(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'seasonal_theme'  => 'perahera',
            'seasonal_period' => 'always',
        ]));

        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_theme', 'value' => 'perahera']);
    }

    public function testPostSaveGeneral_AcceptsOffSeasonalPeriod(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload(['seasonal_period' => 'off']));

        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_period', 'value' => 'off']);
    }

    public function testPostSaveGeneral_AcceptsSeasonalSchedule(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'seasonal_period'   => 'dates',
            'seasonal_schedule' => $this->seasonalSchedulePayload([
                'christmas' => ['enabled' => '1', 'start_day' => '1', 'start_month' => '12', 'end_day' => '30', 'end_month' => '12'],
                'vesak'     => ['enabled' => '1', 'start' => '2027-05-19', 'end' => '2027-05-23'],
            ]),
        ]));

        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_christmas_enabled', 'value' => '1']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_christmas_start', 'value' => '12-01']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_christmas_end', 'value' => '12-30']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_vesak_start', 'value' => '2027-05-19']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_vesak_end', 'value' => '2027-05-23']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_newyear_start', 'value' => '12-31']);
    }

    public function testPostSaveGeneral_AcceptsMovingThemeWithoutDates(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'seasonal_schedule' => $this->seasonalSchedulePayload(['poson' => ['enabled' => '1', 'start' => '', 'end' => '']]),
        ]));

        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_poson_enabled', 'value' => '1']);
    }

    public function testPostSaveGeneral_RequiresBothMovingDates(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'seasonal_schedule' => $this->seasonalSchedulePayload(['vesak' => ['enabled' => '1', 'start' => '2027-05-19', 'end' => '']]),
        ]));

        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertSame(lang('Config.seasonal_dates_required', ['theme' => lang('Config.seasonal_theme_vesak')]), $result['message']);
    }

    public function testPostSaveGeneral_RejectsMovingEndBeforeStart(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'seasonal_schedule' => $this->seasonalSchedulePayload(['perahera' => ['enabled' => '1', 'start' => '2027-08-12', 'end' => '2027-07-28']]),
        ]));

        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertSame(lang('Config.seasonal_dates_order', ['theme' => lang('Config.seasonal_theme_perahera')]), $result['message']);
    }

    public function testPostSaveGeneral_RejectsMovingRangeLongerThanAYear(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'seasonal_schedule' => $this->seasonalSchedulePayload(['vesak' => ['enabled' => '1', 'start' => '2027-05-19', 'end' => '2099-05-20']]),
        ]));

        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertSame(lang('Config.seasonal_dates_order', ['theme' => lang('Config.seasonal_theme_vesak')]), $result['message']);
    }

    public function testPostSaveGeneral_RejectsMalformedSeasonalDate(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'seasonal_schedule' => $this->seasonalSchedulePayload(['poson' => ['enabled' => '', 'start' => '2027-02-30', 'end' => '<script>']]),
        ]));

        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testPostSaveGeneral_RejectsInvalidYearlyDate(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'seasonal_schedule' => $this->seasonalSchedulePayload([
                'avurudu' => ['enabled' => '1', 'start_day' => '30', 'start_month' => '2', 'end_day' => '17', 'end_month' => '4'],
            ]),
        ]));

        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertSame(lang('Config.seasonal_dates_required', ['theme' => lang('Config.seasonal_theme_avurudu')]), $result['message']);
    }

    public function testPostSaveGeneral_RejectsOverlappingSeasonalThemes(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'seasonal_schedule' => $this->seasonalSchedulePayload([
                'christmas' => ['enabled' => '1', 'start_day' => '1', 'start_month' => '12', 'end_day' => '6', 'end_month' => '1'],
                'newyear'   => ['enabled' => '1', 'start_day' => '31', 'start_month' => '12', 'end_day' => '7', 'end_month' => '1'],
            ]),
        ]));

        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
        $this->assertSame(lang('Config.seasonal_dates_overlap', [
            'first'  => lang('Config.seasonal_theme_christmas'),
            'second' => lang('Config.seasonal_theme_newyear'),
        ]), $result['message']);
    }

    public function testPostSaveGeneral_AcceptsMissingSeasonalSettingsAsOff(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload());

        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_theme', 'value' => 'off']);
        $this->seeInDatabase('app_config', ['key' => 'seasonal_period', 'value' => 'dates']);
    }

    public function testPostSaveGeneral_RejectsUnknownSeasonalTheme(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'seasonal_theme' => '"><script>alert(1)</script>',
        ]));

        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testPostSaveGeneral_RejectsUnknownSeasonalPeriod(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload([
            'seasonal_theme'  => 'christmas',
            'seasonal_period' => 'forever',
        ]));

        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    // ========== postSaveTax: negative default tax rate ==========

    public function testPostSaveGeneral_AcceptsPurchaseOrderBuffer(): void
    {
        $this->resetSession();

        foreach (['2.5' => '2.500', '' => '2.500', '0' => '0.000'] as $input => $expected) {
            $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload(['purchase_order_buffer' => (string) $input]));

            $this->assertTrue(json_decode($response->getJSON(), true)['success']);
            $this->seeInDatabase('app_config', ['key' => 'purchase_order_buffer', 'value' => $expected]);
        }
    }

    public function testPostSaveGeneral_RejectsNegativeOrTextPurchaseOrderBuffer(): void
    {
        foreach (['-1', 'some'] as $input) {
            $this->resetSession();
            $response = $this->post('/config/saveGeneral', $this->baseGeneralPayload(['purchase_order_buffer' => $input]));

            $this->assertFalse(json_decode($response->getJSON(), true)['success']);
        }
    }

    public function testSaveTax_RejectsNegativeDefaultTaxRate(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveTax', $this->baseTaxPayload([
            'default_tax_1_rate' => '-200.00',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testSaveTax_RejectsNegativeDefaultTaxRate2(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveTax', $this->baseTaxPayload([
            'default_tax_2_rate' => '-50.00',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertFalse($result['success']);
    }

    public function testSaveTax_AcceptsZeroDefaultTaxRate(): void
    {
        $this->resetSession();

        $response = $this->post('/config/saveTax', $this->baseTaxPayload([
            'default_tax_1_rate' => '0.00',
            'default_tax_2_rate' => '0.00',
        ]));

        $response->assertStatus(200);
        $result = json_decode($response->getJSON(), true);
        $this->assertTrue($result['success']);
    }

    // ========== getIndex: settings home and sidebar ==========

    private function renderSettings(array $settings = []): string
    {
        $appconfig = model(Appconfig::class);
        $previous  = [];

        foreach (array_keys($settings) as $key) {
            $previous[$key] = $appconfig->get_value($key);
        }

        $appconfig->batch_save($settings);
        config(OSPOS::class)->update_settings();
        $server = $_SERVER;
        $_SERVER += ['SERVER_SOFTWARE' => 'PHPUnit', 'SERVER_PORT' => '80', 'HTTP_USER_AGENT' => 'PHPUnit'];
        $workingDirectory = getcwd();
        chdir(FCPATH);
        $createdThemeDirectories = [];
        foreach (['resources', 'resources/bootswatch'] as $directory) {
            if (!is_dir($directory)) {
                mkdir($directory);
                $createdThemeDirectories[] = $directory;
            }
        }

        try {
            $this->resetSession();
            $response = $this->get('/config');
            $response->assertStatus(200);

            return $response->getBody();
        } finally {
            foreach (array_reverse($createdThemeDirectories) as $directory) {
                rmdir($directory);
            }
            chdir($workingDirectory);
            $_SERVER = $server;
            $appconfig->batch_save($previous);
            config(OSPOS::class)->update_settings();
        }
    }

    public function testGetIndex_AcceptsSettingsShellWithEverySection(): void
    {
        $body = $this->renderSettings();

        $sections = [
            'store_profile' => 'info_tab', 'stock_locations' => 'stock_tab', 'tables' => 'table_tab',
            'register'      => 'general_tab', 'tax' => 'tax_tab', 'payments' => 'locale_tab', 'rewards' => 'reward_tab', 'approvals' => 'approval_tab', 'customer_display' => 'customer_display_tab', 'offline' => 'offline_tab',
            'receipt'       => 'receipt_tab', 'invoices' => 'invoice_tab', 'barcodes' => 'barcode_tab',
            'appearance'    => 'general_tab', 'regional' => 'locale_tab', 'shortcuts' => 'shortcuts_tab',
            'email'         => 'email_tabs message_tabs', 'integrations' => 'integrations_tabs', 'ai_assistant' => 'ai_tabs',
            'security' => 'security_tabs', 'system_info'   => 'system_tabs license_tabs',
        ];

        $this->assertStringContainsString('id="cfg"', $body);
        preg_match_all('/data-cfg-tile="([a-z_]+)"/', $body, $tiles);
        $this->assertSame(array_keys($sections), $tiles[1]);

        foreach ($sections as $key => $panes) {
            $this->assertStringContainsString('data-cfg-key="' . $key . '" data-cfg-pane="' . $panes . '"', $body);
            foreach (explode(' ', $panes) as $pane) {
                $this->assertStringContainsString('id="' . $pane . '"', $body);
            }
            $this->assertStringContainsString(esc(lang('Config.settings_section_' . $key)), $body);
        }
        $this->assertStringContainsString('data-cfg-key="register" data-cfg-pane="general_tab" data-cfg-fields=""', $body);
        $this->assertStringContainsString('data-cfg-key="appearance" data-cfg-pane="general_tab" data-cfg-fields="theme seasonal_period seasonal_always seasonal_schedule login_form notify_horizontal_position gcaptcha_enable gcaptcha_site_key gcaptcha_secret_key"', $body);
        $this->assertStringContainsString('data-cfg-key="regional" data-cfg-pane="locale_tab" data-cfg-fields="country_codes language timezone datetimeformat date_or_time_format financial_year"', $body);
        $this->assertStringNotContainsString('id="myTabs"', $body);
        $this->assertStringContainsString('id="cfg-receipt-preview"', $body);
    }

    public function testGetIndex_RequiresStylesInsideTheShellThatSurvivesTheSystemPaneRemoval(): void
    {
        $body = $this->renderSettings();

        $shell = strpos($body, '<div class="cfg" id="cfg"');
        $this->assertNotFalse($shell);
        $this->assertMatchesRegularExpression('/<div class="cfg" id="cfg"[^>]*>\s*<style>/', $body);
        $this->assertStringNotContainsString('<style>', substr($body, strpos($body, 'id="system_tab"'), $shell - strpos($body, 'id="system_tab"')));
    }

    public function testGetIndex_RequiresRawTabsHiddenFromTheHeadUntilTheShellIsReady(): void
    {
        $body = $this->renderSettings();

        $guard = strpos($body, 'html:not(.config-ready) .tab-content > .tab-pane:not(#system_tab) { display: none !important; }');
        $this->assertNotFalse($guard);
        $this->assertStringContainsString('html:not(.config-ready) ul.nav-tabs[data-tabs] { display: none !important; }', $body);
        $this->assertLessThan(strpos($body, '<body>'), $guard);
        $this->assertLessThan(strpos($body, 'data-tabs="tabs"'), $guard);
        $this->assertStringContainsString("document.documentElement.classList.add('config-ready');", $body);
        $this->assertStringNotContainsString('config-loading', $body);
    }

    public function testGetIndex_RequiresSectionLinksToCarryTheConfigUrlBecauseOfTheBaseHref(): void
    {
        $body = $this->renderSettings(['return_policy' => '---']);
        $body = html_entity_decode($body);
        $shell = substr($body, strpos($body, '<div class="cfg" id="cfg"'));
        $configUrl = site_url('config');

        $this->assertStringContainsString('<base href=', $body);
        $this->assertStringContainsString('class="cfg-tile" href="' . $configUrl . '#section-receipt"', $shell);
        $this->assertStringContainsString('href="' . $configUrl . '#section-receipt" data-cfg-key="receipt"', $shell);
        $this->assertStringContainsString('href="' . $configUrl . '#section-store_profile">', $shell);
        $this->assertStringContainsString('class="cfg-back" href="' . $configUrl . '"', $shell);
        $this->assertDoesNotMatchRegularExpression('/href="#/', substr($shell, 0, strpos($shell, '<script')));
    }

    public function testGetIndex_AcceptsDistinctTileInitialsForEverySection(): void
    {
        $body = $this->renderSettings();

        preg_match_all('/data-cfg-tile="([a-z_]+)">\s*<span class="cfg-tile-art"[^>]*>([^<]+)<\/span>/', $body, $matches);
        $initials = array_combine($matches[1], $matches[2]);

        $this->assertCount(21, $initials);
        $this->assertSame(array_values(array_unique($initials)), array_values($initials));
        $this->assertSame([
            'store_profile' => 'SP', 'stock_locations' => 'SL', 'tables' => 'TB',
            'register'      => 'RG', 'tax' => 'TX', 'payments' => 'PC', 'rewards' => 'RW', 'approvals' => 'MA', 'customer_display' => 'CD', 'offline' => 'OR',
            'receipt'       => 'RC', 'invoices' => 'IQ', 'barcodes' => 'BL',
            'appearance'    => 'AP', 'regional' => 'RE', 'shortcuts' => 'KS', 'email' => 'ES', 'integrations' => 'IN', 'ai_assistant' => 'AI',
            'security' => 'SC', 'system_info'   => 'SI',
        ], $initials);
    }

    public function testGetIndex_AcceptsApplicationShellWithTopBarRailAndFooter(): void
    {
        $body     = html_entity_decode($this->renderSettings());
        $template = substr($body, strpos($body, '<template id="app-shell-rail">'));
        $template = substr($template, 0, strpos($template, '</template>'));

        $this->assertStringContainsString('<nav class="app-rail" id="app-rail"', $template);
        $this->assertStringContainsString('href="' . base_url('css/app_rail.css?v=4') . '"', $body);
        $this->assertStringContainsString('<img class="app-rail-icon" src="' . base_url('images/menubar/config.svg') . '"', $template);
        $this->assertStringContainsString('href="' . base_url('css/app_shell.css?v=4') . '"', $body);
        $this->assertMatchesRegularExpression('/<a href="' . preg_quote(base_url('config'), '/') . '" class="app-rail-link is-active"[^>]*aria-current="page">/', $template);
        $this->assertStringContainsString('class="app-rail-text">' . lang('Module.config') . '</span>', $template);
        $this->assertStringContainsString('data-rail-toggle aria-controls="app-rail" aria-expanded="false"', $template);
        $this->assertSame(1, substr_count($body, 'id="app-rail"'));
        $this->assertStringContainsString("documentElement.classList.add('cfg-page', 'app-fill')", $body);
        $this->assertStringContainsString('<div class="topbar">', $body);
        $this->assertStringContainsString('<div id="footer">', $body);
        $this->assertStringNotContainsString('#footer { display: none', $body);
    }

    public function testGetIndex_AcceptsHomeFillingTheStage(): void
    {
        $this->assertStringContainsString('.cfg-home { padding: 28px 32px 40px; box-sizing: border-box; }', $this->renderSettings());
    }

    public function testGetIndex_AcceptsSaveBarWithDiscardAndSave(): void
    {
        $body = $this->renderSettings();

        $this->assertMatchesRegularExpression('/data-cfg-savebar>.*data-cfg-discard disabled>' . preg_quote(lang('Config.settings_discard'), '/') . '<\/button>\s*<button type="button" class="cfg-save" data-cfg-save>/s', $body);
    }

    public function testGetIndex_AcceptsEmptyDefaultTaxRateWithoutBarePercent(): void
    {
        $body = html_entity_decode($this->renderSettings(['default_tax_1_rate' => '', 'tax_included' => '0']));

        $this->assertMatchesRegularExpression('/data-cfg-tile="tax">(?:(?!data-cfg-tile).)*?<small>' . preg_quote(lang('Config.settings_tax_excluded'), '/') . '<\/small>/s', $body);
    }

    public function testGetIndex_RequiresAttentionForPlaceholderReturnPolicy(): void
    {
        $body = html_entity_decode($this->renderSettings(['return_policy' => '---']));

        $this->assertMatchesRegularExpression('/<li data-cfg-attention-icon="warning">.*?<span>' . preg_quote(lang('Config.settings_attention_return_policy', ['---']), '/') . '<\/span>\s*<a href="' . preg_quote(site_url('config'), '/') . '#section-store_profile">' . preg_quote(lang('Config.settings_fix'), '/') . '<\/a>/s', $body);
    }

    public function testGetIndex_RequiresAttentionForMissingStoreEmailAndWebsite(): void
    {
        $body = html_entity_decode($this->renderSettings(['email' => '', 'website' => '']));

        $this->assertMatchesRegularExpression('/<li data-cfg-attention-icon="info">.*?<span>' . preg_quote(lang('Config.settings_attention_store_email_website'), '/') . '<\/span>\s*<a [^>]*>' . preg_quote(lang('Config.settings_add'), '/') . '<\/a>/s', $body);
        $body = html_entity_decode($this->renderSettings(['email' => 'shop@example.com', 'website' => '']));
        $this->assertStringContainsString('<span>' . lang('Config.settings_attention_store_website') . '</span>', $body);
    }

    public function testGetIndex_AcceptsCompleteStoreProfileWithoutAttention(): void
    {
        $body = $this->renderSettings([
            'return_policy' => 'Exchanges within 7 days with the receipt.',
            'email'         => 'shop@example.com',
            'website'       => 'https://shop.example.com',
            'protocol'      => 'mail',
        ]);

        $this->assertStringNotContainsString('data-cfg-attention', $body);
        $this->assertStringNotContainsString(esc(lang('Config.settings_attention_return_policy')), $body);
        $this->assertStringNotContainsString(esc(lang('Config.settings_attention_store_email')), $body);
        $this->assertStringNotContainsString(esc(lang('Config.settings_attention_store_website')), $body);
    }

    public function testGetIndex_RequiresAttentionForSmtpWithoutHost(): void
    {
        $body = html_entity_decode($this->renderSettings(['protocol' => 'smtp', 'smtp_host' => '', 'msg_uid' => '']));

        $this->assertMatchesRegularExpression('/<li data-cfg-attention-icon="mail">.*?<span>' . preg_quote(lang('Config.settings_attention_email_delivery'), '/') . '<\/span>\s*<a href="' . preg_quote(site_url('config'), '/') . '#section-email">' . preg_quote(lang('Config.settings_set_up'), '/') . '<\/a>/s', $body);
        $this->assertMatchesRegularExpression('/<a class="cfg-tile is-attention"[^>]*data-cfg-tile="email">(?:(?!data-cfg-tile).)*?<small>' . preg_quote(lang('Config.settings_not_set_up'), '/') . '<\/small>/s', $body);
    }

    public function testGetIndex_AcceptsEmailTileWithoutAttentionWhenSmsIsSetUp(): void
    {
        $body = html_entity_decode($this->renderSettings(['protocol' => 'smtp', 'smtp_host' => '', 'msg_gateway' => 'notifylk', 'msg_uid' => 'sms-user', 'msg_pwd' => 'set', 'msg_src' => 'MyShop']));

        $this->assertMatchesRegularExpression('/<a class="cfg-tile" [^>]*data-cfg-tile="email">(?:(?!data-cfg-tile).)*?<small>SMS<\/small>/s', $body);
    }

    public function testGetIndex_AcceptsSectionSummariesFromSettings(): void
    {
        $body = $this->renderSettings([
            'receipt_template'       => 'receipt_short',
            'receipt_font_size'      => '12',
            'print_after_sale'       => '1',
            'dinner_table_enable'    => '0',
            'invoice_enable'         => '1',
            'work_order_enable'      => '0',
            'default_sales_discount' => '5',
            'currency_decimals'      => '2',
        ]);
        $decoded = html_entity_decode($body);

        $this->assertStringContainsString('<small>' . lang('Config.receipt_short') . ' · ' . lang('Config.settings_print_after_sale') . ' · ' . lang('Config.settings_font_size', [12]) . '</small>', $decoded);
        $this->assertStringContainsString('<small>' . lang('Config.settings_invoices_state', ['on']) . ' · ' . lang('Config.settings_quotes_state', ['on']) . ' · ' . lang('Config.settings_work_orders_state', ['off']) . '</small>', $decoded);
        $this->assertMatchesRegularExpression('/data-cfg-tile="register">(?:(?!data-cfg-tile).)*?<small>[^<]* · ' . preg_quote(lang('Config.settings_default_discount', ['5%']), '/') . '<\/small>/s', $decoded);
        $this->assertMatchesRegularExpression('/data-cfg-tile="payments">(?:(?!data-cfg-tile).)*?<small>[^<]*' . preg_quote(lang('Config.settings_decimals', [2]), '/') . ' · [^<]*' . preg_quote(lang('Sales.cash'), '/') . '/s', $decoded);
        $this->assertMatchesRegularExpression('/data-cfg-tile="tables">(?:(?!data-cfg-tile).)*?<small>' . preg_quote(esc(lang('Config.settings_off')), '/') . '<\/small>/s', $body);
    }

    public function testGetIndex_AcceptsReceiptPreviewWithTaxAddedToTotal(): void
    {
        $body = $this->renderSettings(['default_tax_1_rate' => '10', 'tax_included' => '0']);

        $this->assertStringContainsString(esc(to_currency('1319')), $body);
        $this->assertStringContainsString(esc(to_currency('131.9')), $body);
        $this->assertStringContainsString(esc(to_currency('1450.9')), $body);
    }

    public function testGetIndex_AcceptsReceiptPreviewWithTaxIncludedInTotal(): void
    {
        $body = $this->renderSettings(['default_tax_1_rate' => '10', 'tax_included' => '1']);

        $this->assertStringContainsString(esc(to_currency((string) (1319 * 10 / 110))), $body);
        $this->assertMatchesRegularExpression('/class="row-total grand"><span>[^<]*<\/span><span>' . preg_quote(esc(to_currency('1319')), '/') . '<\/span>/', $body);
    }

    // ========== AI assistant ==========

    public function testPostSaveAiChat_AcceptsSystemDefault(): void
    {
        $this->withAiSettings(function (): void {
            $result = $this->postAi('/config/saveAiChat', ['ai_chat_mode' => 'system', 'ai_chat_fallback' => '0']);

            $this->assertTrue($result['success']);
            $this->assertSame('system', config(OSPOS::class)->settings['ai_chat_mode']);
        });
    }

    public function testPostSaveAiChat_AcceptsOwnKeyCheckedWithTheProvider(): void
    {
        $this->withAiSettings(function (): void {
            $this->mockProvider(200, '{"data":[{"id":"claude-haiku-5-5"}]}', 'https://api.anthropic.com/v1/models?limit=1000', 'sk-ant-new-key-0123456789abcd');

            $result = $this->postAi('/config/saveAiChat', [
                'ai_chat_mode' => 'own_key', 'ai_chat_provider' => 'anthropic', 'ai_chat_api_key' => ' sk-ant-new-key-0123456789abcd ',
                'ai_chat_model' => 'claude-haiku-5-5', 'ai_chat_fallback' => '1',
            ]);

            $this->assertTrue($result['success']);
            $settings = config(OSPOS::class)->settings;
            $this->assertSame('own_key', $settings['ai_chat_mode']);
            $this->assertSame('anthropic', $settings['ai_chat_provider']);
            $this->assertSame('claude-haiku-5-5', $settings['ai_chat_model']);
            $this->assertSame('1', $settings['ai_chat_fallback']);
            $this->assertSame('abcd', $settings['ai_chat_key_hint']);
            $this->assertStringNotContainsString('sk-ant-new-key', $settings['ai_chat_api_key']);
            $this->assertSame('sk-ant-new-key-0123456789abcd', Services::encrypter()->decrypt($settings['ai_chat_api_key']));
        });
    }

    public function testPostSaveAiChat_AcceptsCustomModelId(): void
    {
        $this->withAiSettings(function (): void {
            $this->mockProvider(200, '{"data":[{"id":"gpt-5"}]}');

            $result = $this->postAi('/config/saveAiChat', [
                'ai_chat_mode' => 'own_key', 'ai_chat_provider' => 'openai', 'ai_chat_api_key' => 'sk-proj-0123456789abcdefghij',
                'ai_chat_model' => '-custom-', 'ai_chat_model_custom' => 'gpt-5.1-preview',
            ]);

            $this->assertTrue($result['success']);
            $this->assertSame('gpt-5.1-preview', config(OSPOS::class)->settings['ai_chat_model']);
        });
    }

    public function testPostSaveAiChat_RejectsKeyTheProviderRejects(): void
    {
        $this->withAiSettings(function (): void {
            $this->mockProvider(401, '{}');
            $mode = model(Appconfig::class)->get_value('ai_chat_mode');

            $result = $this->postAi('/config/saveAiChat', [
                'ai_chat_mode' => 'own_key', 'ai_chat_provider' => 'anthropic', 'ai_chat_api_key' => 'sk-ant-wrong-key-0123456789',
                'ai_chat_model' => 'claude-haiku-5-5',
            ]);

            $this->assertFalse($result['success']);
            $this->assertSame(lang('Config.ai_chat_key_rejected', ['Anthropic']), $result['message']);
            $this->assertSame($mode, model(Appconfig::class)->get_value('ai_chat_mode'));
        });
    }

    public function testPostSaveAiChat_RejectsInvalidInput(): void
    {
        $this->withAiSettings(function (): void {
            $client = $this->createMock(CURLRequest::class);
            $client->expects($this->never())->method('request');
            Services::injectMock('curlrequest', $client);
            $valid = ['ai_chat_mode' => 'own_key', 'ai_chat_provider' => 'openai', 'ai_chat_api_key' => 'sk-proj-0123456789abcdefghij', 'ai_chat_model' => 'gpt-5'];

            $this->assertSame(lang('Config.ai_chat_mode_invalid'), $this->postAi('/config/saveAiChat', ['ai_chat_mode' => 'other'] + $valid)['message']);
            $this->assertSame(lang('Config.ai_chat_provider_invalid'), $this->postAi('/config/saveAiChat', ['ai_chat_provider' => 'azure'] + $valid)['message']);
            $this->assertSame(lang('Config.ai_chat_model_invalid'), $this->postAi('/config/saveAiChat', ['ai_chat_model' => '../x'] + $valid)['message']);
            $this->assertSame(lang('Config.ai_chat_key_format'), $this->postAi('/config/saveAiChat', ['ai_chat_api_key' => 'short key'] + $valid)['message']);
            $this->assertSame(lang('Config.ai_chat_key_required'), $this->postAi('/config/saveAiChat', ['ai_chat_api_key' => ''] + $valid)['message']);
        });
    }

    public function testPostTestAiChat_AcceptsSavedKeyForTheSameProvider(): void
    {
        $this->withAiSettings(function (): void {
            $this->saveOwnKey();
            $this->mockProvider(200, '{"data":[{"id":"claude-sonnet-5-5"},{"id":"claude-haiku-5-5"}]}', 'https://api.anthropic.com/v1/models?limit=1000', 'sk-ant-saved-key-0123456789');

            $result = $this->postAi('/config/testAiChat', ['ai_chat_provider' => 'anthropic', 'ai_chat_api_key' => '']);

            $this->assertTrue($result['success']);
            $this->assertSame(['claude-haiku-5-5', 'claude-sonnet-5-5'], $result['models']);
            $this->assertSame('claude-haiku-5-5', $result['selected']);
            $this->assertSame(lang('Config.ai_chat_connected', [2]), $result['message']);
        });
    }

    public function testPostTestAiChat_RequiresKeyForAnotherProvider(): void
    {
        $this->withAiSettings(function (): void {
            $this->saveOwnKey();

            $result = $this->postAi('/config/testAiChat', ['ai_chat_provider' => 'openai', 'ai_chat_api_key' => '']);

            $this->assertFalse($result['success']);
            $this->assertSame(lang('Config.ai_chat_key_required'), $result['message']);
        });
    }

    public function testPostRemoveAiChatKey_AcceptsReturnToSystemDefault(): void
    {
        $this->withAiSettings(function (): void {
            $this->saveOwnKey();

            $this->assertTrue($this->postAi('/config/removeAiChatKey', [])['success']);
            $settings = config(OSPOS::class)->settings;
            $this->assertSame('system', $settings['ai_chat_mode']);
            $this->assertSame('', $settings['ai_chat_api_key']);
            $this->assertSame('', $settings['ai_chat_key_hint']);
        });
    }

    public function testGetIndex_AcceptsAiAssistantWarningWhenTheOwnKeyWasRejected(): void
    {
        $this->withAiSettings(function (): void {
            $this->saveOwnKey();
            $stored = config(OSPOS::class)->settings['ai_chat_api_key'];

            $body = html_entity_decode($this->renderSettings(['ai_chat_key_error' => '2026-12-14 09:42']));

            $this->assertStringContainsString(lang('Config.settings_attention_ai_key', ['Anthropic']), $body);
            $this->assertMatchesRegularExpression('/class="cfg-tile is-attention" href="[^"]*#section-ai_assistant"/', $body);
            $this->assertStringContainsString('id="ai_config_form"', $body);
            $this->assertStringContainsString(lang('Config.ai_chat_api_key_saved', ['6789']), $body);
            $this->assertStringNotContainsString($stored, $body);
            $this->assertStringNotContainsString('sk-ant-saved-key', $body);
        });
    }

    public function testPostSaveAiChat_AcceptsBusinessQuestionsFromAdministrators(): void
    {
        $this->withAiSettings(function (): void {
            $this->saveOwnKey();
            $this->mockProvider(200, '{"data":[]}');

            $this->assertTrue($this->postAi('/config/saveAiChat', $this->ownKeyPost(['ai_chat_insights' => '1']))['success']);
            $this->assertSame('1', config(OSPOS::class)->settings['ai_chat_insights']);
        });
    }

    public function testPostSaveAiChat_RequiresExplicitChoiceForBusinessQuestions(): void
    {
        $this->withAiSettings(function (): void {
            $this->saveOwnKey();
            $this->mockProvider(200, '{"data":[]}');

            $this->assertTrue($this->postAi('/config/saveAiChat', $this->ownKeyPost())['success']);
            $this->assertSame('0', config(OSPOS::class)->settings['ai_chat_insights']);
        });
    }

    public function testPostSaveAiChat_RejectsBusinessQuestionsFromOthers(): void
    {
        $this->withAiSettings(function (): void {
            $this->saveOwnKey();
            model(Appconfig::class)->batch_save(['ai_chat_insights' => '0']);

            $result = $this->postAsSettingsEmployee($this->ownKeyPost(['ai_chat_insights' => '1']));

            $this->assertFalse($result['success']);
            $this->assertSame(lang('Config.ai_chat_insights_admin'), $result['message']);
            $this->assertSame('0', config(OSPOS::class)->settings['ai_chat_insights']);
        });
    }

    public function testPostSaveAiChat_AcceptsOthersKeepingTheAdministratorsChoice(): void
    {
        $this->withAiSettings(function (): void {
            $this->saveOwnKey();
            model(Appconfig::class)->batch_save(['ai_chat_insights' => '1']);
            $this->mockProvider(200, '{"data":[]}');

            $this->assertTrue($this->postAsSettingsEmployee($this->ownKeyPost())['success']);
            $this->assertSame('1', config(OSPOS::class)->settings['ai_chat_insights']);
        });
    }

    public function testPostSaveAiChat_RejectsKeepingBusinessQuestionsForAnotherProvider(): void
    {
        $this->withAiSettings(function (): void {
            $this->saveOwnKey();
            model(Appconfig::class)->batch_save(['ai_chat_insights' => '1']);
            $this->mockProvider(200, '{"data":[]}');

            $this->assertTrue($this->postAsSettingsEmployee($this->ownKeyPost(['ai_chat_provider' => 'openai', 'ai_chat_api_key' => 'sk-other-key-0123456789', 'ai_chat_model' => 'gpt-5-mini']))['success']);
            $this->assertSame('0', config(OSPOS::class)->settings['ai_chat_insights']);
        });
    }

    public function testPostSaveAiChat_AcceptsBusinessQuestionsForTheSystemDefault(): void
    {
        $this->withAiSettings(function (): void {
            $this->assertTrue($this->postAi('/config/saveAiChat', ['ai_chat_mode' => 'system', 'ai_chat_insights' => '1'])['success']);
            $this->assertSame('1', config(OSPOS::class)->settings['ai_chat_insights']);

            $this->assertTrue($this->postAsSettingsEmployee(['ai_chat_mode' => 'system'])['success']);
            $this->assertSame('1', config(OSPOS::class)->settings['ai_chat_insights']);
        });
    }

    public function testPostSaveAiChat_RejectsOthersMovingBusinessQuestionsToTheSystemDefault(): void
    {
        $this->withAiSettings(function (): void {
            $this->saveOwnKey();
            model(Appconfig::class)->batch_save(['ai_chat_insights' => '1']);

            $this->assertFalse($this->postAsSettingsEmployee(['ai_chat_mode' => 'system', 'ai_chat_insights' => '1'])['success']);
            $this->assertTrue($this->postAsSettingsEmployee(['ai_chat_mode' => 'system'])['success']);
            $this->assertSame('0', config(OSPOS::class)->settings['ai_chat_insights']);
        });
    }

    public function testPostRemoveAiChatKey_RejectsBusinessQuestionsAfterwards(): void
    {
        $this->withAiSettings(function (): void {
            $this->saveOwnKey();
            model(Appconfig::class)->batch_save(['ai_chat_insights' => '1']);

            $this->assertTrue($this->postAi('/config/removeAiChatKey', [])['success']);
            $this->assertSame('0', config(OSPOS::class)->settings['ai_chat_insights']);
        });
    }

    public function testGetIndex_AcceptsBusinessQuestionsNoticeWithTheProviderName(): void
    {
        $this->withAiSettings(function (): void {
            $this->saveOwnKey();

            $body = html_entity_decode($this->renderSettings(['ai_chat_insights' => '0']));

            $this->assertStringContainsString(lang('Config.ai_chat_insights_notice', ['Anthropic']), $body);
            $this->assertMatchesRegularExpression('/name="ai_chat_insights" value="0" checked/', $body);
        });
    }

    private function ownKeyPost(array $overrides = []): array
    {
        return $overrides + ['ai_chat_mode' => 'own_key', 'ai_chat_provider' => 'anthropic', 'ai_chat_api_key' => '', 'ai_chat_model' => 'claude-haiku-5-5', 'ai_chat_fallback' => '0'];
    }

    private function postAsSettingsEmployee(array $data): array
    {
        $personId = $this->createEmployee(grants: [['permission_id' => 'config', 'menu_group' => 'office']]);
        $this->withSession(['person_id' => $personId, 'menu_group' => 'office']);

        return json_decode((string) $this->post('/config/saveAiChat', $data)->getJSON(), true);
    }

    private function withAiSettings(callable $test): void
    {
        $keys      = ['ai_chat_mode', 'ai_chat_provider', 'ai_chat_api_key', 'ai_chat_key_hint', 'ai_chat_model', 'ai_chat_fallback', 'ai_chat_insights', 'ai_chat_key_error'];
        $appconfig = model(Appconfig::class);
        $previous  = array_combine($keys, array_map(static fn (string $key): string => $appconfig->get_value($key), $keys));
        $key       = config('Encryption')->key;
        config('Encryption')->key = bin2hex(random_bytes(32));
        Services::resetSingle('encrypter');

        try {
            $test();
        } finally {
            $appconfig->batch_save($previous);
            config('Encryption')->key = $key;
            Services::resetSingle('encrypter');
            Services::resetSingle('curlrequest');
        }
    }

    private function saveOwnKey(): void
    {
        model(Appconfig::class)->batch_save([
            'ai_chat_mode'     => 'own_key',
            'ai_chat_provider' => 'anthropic',
            'ai_chat_api_key'  => Services::encrypter()->encrypt('sk-ant-saved-key-0123456789'),
            'ai_chat_key_hint' => '6789',
            'ai_chat_model'    => 'claude-haiku-5-5',
        ]);
    }

    private function mockProvider(int $status, string $body, ?string $url = null, ?string $apiKey = null): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn($body);
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->once())->method('request')->with(
            'GET',
            $url ?? $this->anything(),
            $this->callback(static fn (array $options): bool => $apiKey === null || in_array($apiKey, $options['headers'], true)),
        )->willReturn($response);
        Services::injectMock('curlrequest', $client);
    }

    private function postAi(string $uri, array $data): array
    {
        $this->resetSession();

        return json_decode((string) $this->post($uri, $data)->getJSON(), true);
    }

    public function testPostSaveSecurity_RejectsConfigPermissionWithoutAdminRights(): void
    {
        $person = ['first_name' => 'Config', 'last_name' => 'Tester'];
        $employee = [
            'username' => uniqid('config'), 'hash_version' => 2,
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'language_code' => 'en', 'language' => 'english',
        ];
        $grants = [['permission_id' => 'config', 'menu_group' => 'office']];
        $this->db->transBegin();
        try {
            $this->assertTrue(model(Employee::class)->save_employee($person, $employee, $grants, NEW_ENTRY));
            foreach (['saveSecurity', 'sendSecurityCode', 'resetSecurity'] as $action) {
                $this->withSession(['person_id' => $person['person_id'], 'menu_group' => 'office'])
                    ->post('config/' . $action, ['policy' => 'disabled', 'password' => 'password123'])
                    ->assertStatus(403);
            }
        } finally {
            $this->db->transRollback();
        }
    }

    public function testPostResetSecurity_RemovesMethodsAndAsksSetupOnlyWhenChosen(): void
    {
        $person = ['first_name' => 'Reset', 'last_name' => 'Tester'];
        $employee = [
            'username' => uniqid('reset'), 'hash_version' => 2,
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'language_code' => 'en', 'language' => 'english',
        ];
        $this->db->table('employee_security')->replace(['person_id' => 1, 'prompt' => 0]);
        $this->db->transBegin();
        try {
            $grants = [];
            $this->assertTrue(model(Employee::class)->save_employee($person, $employee, $grants, NEW_ENTRY));
            $target = (int) $person['person_id'];
            foreach ([['', 0], ['1', 2]] as [$require, $prompt]) {
                service('throttler')->remove('employee-security-1');
                $this->db->table('employee_security')->replace([
                    'person_id' => $target, 'prompt' => 0, 'email' => 'staff@example.test', 'recovery' => '[]',
                ]);
                $this->resetSession();
                $result = json_decode((string) $this->post('/config/resetSecurity', [
                    'target' => $target, 'confirmed' => '1', 'password' => 'pointofsale', 'require' => $require,
                ])->getJSON());
                $this->assertTrue($result->success);
                $row = $this->db->table('employee_security')->where('person_id', $target)->get()->getRow();
                $this->assertNull($row->email);
                $this->assertNull($row->recovery);
                $this->assertSame($prompt, (int) $row->prompt);
            }
        } finally {
            $this->db->transRollback();
            service('throttler')->remove('employee-security-1');
        }
    }

    public function testPostSaveSecurity_RequiresAdminPasswordAndSavesPolicy(): void
    {
        $this->resetSession();
        $this->db->table('employee_security')->replace(['person_id' => 1, 'prompt' => 0]);
        $input = ['policy' => 'disabled', 'app' => 'on', 'password' => 'incorrect'];
        try {
            $result = $this->post('/config/saveSecurity', $input);
            $this->assertFalse(json_decode($result->getJSON())->success);
            $input['password'] = 'pointofsale';
            $this->resetSession();
            $result = $this->post('/config/saveSecurity', $input);
            $this->assertTrue(json_decode($result->getJSON())->success);
            $this->assertSame('disabled', model(Appconfig::class)->get_value('two_factor_policy'));
        } finally {
            $this->db->table('app_config')->whereIn('key', ['two_factor_policy', 'two_factor_options'])->delete();
        }
    }


    public function testPostSaveSecurity_RequiredPolicyNeedsEnrolledAdministrator(): void
    {
        $codes = ['AAAAA-AAAAA-AAAAA-AAAAA', 'BBBBB-BBBBB-BBBBB-BBBBB'];
        $input = ['email' => 'on', 'password' => 'pointofsale'];
        $this->db->table('employee_security')->replace(['person_id' => 1, 'prompt' => 0]);
        service('throttler')->remove('employee-security-1');
        try {
            foreach (['admins', 'everyone'] as $policy) {
                $this->resetSession();
                $result = json_decode($this->post('/config/saveSecurity', ['policy' => $policy] + $input)->getJSON());
                $this->assertFalse($result->success);
                $this->assertSame(lang('Security2fa.policyEnroll'), $result->message);
                $this->assertSame('optional', model(Appconfig::class)->get_value('two_factor_policy', 'optional'));
            }
            $this->db->table('employee_security')->where('person_id', 1)->update([
                'email' => 'admin@example.com',
                'recovery' => json_encode(array_map(static fn (string $code): string => hash('sha256', $code), $codes)),
            ]);
            foreach (['admins', 'everyone'] as $index => $policy) {
                $this->resetSession();
                $result = $this->post('/config/saveSecurity', ['policy' => $policy, 'code' => $codes[$index]] + $input);
                $this->assertTrue(json_decode($result->getJSON())->success);
                $this->assertSame($policy, model(Appconfig::class)->get_value('two_factor_policy'));
            }
        } finally {
            $this->db->table('employee_security')->replace(['person_id' => 1, 'prompt' => 0]);
            $this->db->table('app_config')->whereIn('key', ['two_factor_policy', 'two_factor_options'])->delete();
        }
    }

    public function testPostSaveRewards_AcceptsOnlyAnExistingDefaultPackage(): void
    {
        $this->resetSession();
        $packages = [];
        foreach ([1 => 'Default', 2 => 'Bronze', 3 => 'Silver', 4 => 'Gold', 5 => 'Premium'] as $id => $name) {
            $packages["customer_reward_{$id}"] = $name;
            $packages["reward_points_{$id}"]   = '1';
        }

        try {
            $this->post('/config/saveRewards', $packages + ['customer_reward_enable' => '1', 'loyalty_default_package' => '2']);
            $this->assertSame('2', (string) config(OSPOS::class)->settings['loyalty_default_package']);

            $this->post('/config/saveRewards', $packages + ['customer_reward_enable' => '1', 'loyalty_default_package' => '999']);
            $this->assertSame('', (string) config(OSPOS::class)->settings['loyalty_default_package']);
        } finally {
            $this->post('/config/saveRewards', []);
        }
    }

    public function testPostSaveRewards_AcceptsOnlyValidLoyaltyRules(): void
    {
        $this->resetSession();
        $config = config(OSPOS::class);
        $before = array_filter($config->settings, static fn (string $key): bool => str_starts_with($key, 'loyalty_'), ARRAY_FILTER_USE_KEY);
        $rules  = [
            'loyalty_earn_mode'          => 'package',
            'loyalty_spend_per_point'    => '50',
            'loyalty_point_value'        => '0.5',
            'loyalty_redeem_min_points'  => '0',
            'loyalty_redeem_max_percent' => '75',
        ];
        $save = fn (array $post): bool => json_decode($this->post('/config/saveRewards', $post)->getJSON(), true)['success'];

        try {
            $this->assertTrue($save($rules));
            $saved = config(OSPOS::class)->settings;
            $this->assertSame('package', $saved['loyalty_earn_mode']);
            $this->assertSame('0.5', (string) $saved['loyalty_point_value']);
            $this->assertSame('0', (string) $saved['loyalty_redeem_min_points']);
            $this->assertSame('0', (string) $saved['loyalty_redeem_approval']);

            $invalid = [
                ['loyalty_earn_mode' => 'other'], ['loyalty_spend_per_point' => '0'], ['loyalty_point_value' => '0.001'], ['loyalty_point_value' => ''],
                ['loyalty_redeem_min_points' => '-1'], ['loyalty_redeem_max_percent' => '101'], ['loyalty_redeem_max_percent' => 'half'],
            ];
            foreach ($invalid as $change) {
                $this->assertFalse($save($change + $rules), json_encode($change));
            }
            $this->assertSame('75', (string) config(OSPOS::class)->settings['loyalty_redeem_max_percent']);
        } finally {
            model(Appconfig::class)->batch_save($before);
        }
    }

    public function testPostSaveRewards_AcceptsOnlyValidDoublePointDates(): void
    {
        $this->resetSession();
        $before = array_filter(config(OSPOS::class)->settings, static fn (string $key): bool => str_starts_with($key, 'loyalty_') || $key === 'customer_reward_enable', ARRAY_FILTER_USE_KEY);
        $rules  = ['loyalty_earn_mode' => 'amount', 'loyalty_spend_per_point' => '100', 'loyalty_point_value' => '1', 'loyalty_redeem_min_points' => '0', 'loyalty_redeem_max_percent' => '50'];
        $save   = function (string $from, string $to) use ($rules): array {
            $success  = json_decode($this->post('/config/saveRewards', ['loyalty_double_from' => $from, 'loyalty_double_to' => $to] + $rules)->getJSON(), true)['success'];
            $settings = config(OSPOS::class)->settings;

            return [$success, $settings['loyalty_double_from'], $settings['loyalty_double_to']];
        };

        try {
            $this->assertSame([true, '2026-12-30', '2027-01-02'], $save('2026-12-30', '2027-01-02'));
            foreach ([['2026-12-30', ''], ['', '2027-01-02'], ['2027-01-03', '2027-01-02'], ['2027-02-30', '2027-03-01'], ['30/12/2026', '02/01/2027']] as [$from, $to]) {
                $this->assertSame([false, '2026-12-30', '2027-01-02'], $save($from, $to), "{$from} {$to}");
            }
            $this->assertSame([true, '2027-01-02', '2027-01-02'], $save('2027-01-02', '2027-01-02'));
            $this->assertSame([true, '', ''], $save('', ''));
        } finally {
            model(Appconfig::class)->batch_save($before);
        }
    }

    public function testPostSaveMessage_AcceptsOnlyKnownSmsCompanies(): void
    {
        $this->resetSession();
        $before = array_filter(config(OSPOS::class)->settings, static fn (string $key): bool => str_starts_with($key, 'msg_') || str_starts_with($key, 'loyalty_') || in_array($key, ['protocol', 'customer_reward_enable'], true), ARRAY_FILTER_USE_KEY);
        $save   = fn (string $page, array $post): bool => json_decode($this->post('/config/' . $page, $post)->getJSON(), true)['success'];
        $sms    = ['msg_uid' => '', 'msg_pwd' => 'token', 'msg_src' => 'MyShop', 'msg_msg' => ''];
        $rules  = ['loyalty_earn_mode' => 'amount', 'loyalty_spend_per_point' => '100', 'loyalty_point_value' => '1', 'loyalty_redeem_min_points' => '0', 'loyalty_redeem_max_percent' => '50', 'loyalty_redeem_code' => '1'];

        try {
            model(Appconfig::class)->batch_save(['protocol' => 'mail', 'msg_gateway' => '', 'loyalty_redeem_code' => '0']);
            $this->assertFalse($save('saveRewards', $rules));

            $this->assertFalse($save('saveMessage', ['msg_gateway' => 'http://db'] + $sms));
            $this->assertSame('', config(OSPOS::class)->settings['msg_gateway']);
            $this->assertTrue($save('saveMessage', ['msg_gateway' => 'textlk'] + $sms));
            $this->assertSame('textlk', config(OSPOS::class)->settings['msg_gateway']);

            $this->assertTrue($save('saveRewards', $rules));
            $this->assertSame('1', (string) config(OSPOS::class)->settings['loyalty_redeem_code']);
        } finally {
            model(Appconfig::class)->batch_save($before);
        }
    }

    public function testPostSaveRewards_AcceptsOnlyUsableTiers(): void
    {
        $this->resetSession();
        $db       = \Config\Database::connect();
        $before   = array_filter(config(OSPOS::class)->settings, static fn (string $key): bool => str_starts_with($key, 'loyalty_') || $key === 'customer_reward_enable', ARRAY_FILTER_USE_KEY);
        $packages = $db->table('customers_packages')->get()->getResultArray();
        $post     = ['customer_reward_enable' => '1', 'loyalty_tiers' => '1', 'loyalty_default_package' => '1', 'loyalty_earn_mode' => 'amount', 'loyalty_spend_per_point' => '100',
            'loyalty_point_value' => '1', 'loyalty_redeem_min_points' => '0', 'loyalty_redeem_max_percent' => '50'];
        foreach ([1 => 'Default', 2 => 'Bronze', 3 => 'Silver', 4 => 'Gold', 5 => 'Premium'] as $id => $name) {
            $post += ["customer_reward_{$id}" => $name, "reward_points_{$id}" => '10', "tier_spend_{$id}" => ''];
        }
        $save  = fn (array $change): bool => json_decode($this->post('/config/saveRewards', $change + $post)->getJSON(), true)['success'];
        $spend = static fn (int $id): ?string => $db->table('customers_packages')->where('package_id', $id)->get()->getRow()->tier_spend;

        try {
            $invalid = [[], ['tier_spend_1' => '0'], ['tier_spend_1' => '0', 'tier_spend_2' => '0'], ['tier_spend_2' => '100', 'tier_spend_3' => '200'],
                ['tier_spend_1' => '0', 'tier_spend_2' => '-5'], ['tier_spend_1' => '0', 'tier_spend_2' => 'lots']];
            foreach ($invalid as $change) {
                $this->assertFalse($save($change), json_encode($change));
            }
            $this->assertNull($spend(2));

            $this->assertTrue($save(['tier_spend_1' => '0', 'tier_spend_2' => '25000']));
            $this->assertSame(['0.00', '25000.00', null], [$spend(1), $spend(2), $spend(3)]);
            $this->assertSame('1', (string) config(OSPOS::class)->settings['loyalty_tiers']);

            // A new package is kept even when its posted number is not the id the database gives it.
            $this->assertTrue($save(['tier_spend_1' => '0', 'tier_spend_2' => '25000', 'customer_reward_90' => 'Platinum', 'reward_points_90' => '70', 'tier_spend_90' => '90000']));
            $this->seeInDatabase('customers_packages', ['package_name' => 'Platinum', 'deleted' => 0, 'tier_spend' => 90000]);
        } finally {
            $db->table('customers_packages')->where('package_name', 'Platinum')->delete();
            $db->table('customers_packages')->updateBatch($packages, 'package_id');
            model(Appconfig::class)->batch_save($before);
        }
    }

    public function testPostSaveRewards_RestartsExpiryOnlyWhenMembersCouldLosePoints(): void
    {
        $this->resetSession();
        $before = array_filter(config(OSPOS::class)->settings, static fn (string $key): bool => str_starts_with($key, 'loyalty_') || $key === 'customer_reward_enable', ARRAY_FILTER_USE_KEY);
        $post   = ['customer_reward_enable' => '1', 'loyalty_earn_mode' => 'amount', 'loyalty_spend_per_point' => '100', 'loyalty_point_value' => '1',
            'loyalty_redeem_min_points' => '0', 'loyalty_redeem_max_percent' => '50'];
        foreach ([1 => 'Default', 2 => 'Bronze', 3 => 'Silver', 4 => 'Gold', 5 => 'Premium'] as $id => $name) {
            $post += ["customer_reward_{$id}" => $name, "reward_points_{$id}" => '10'];
        }
        $save = function (string $months, array $stored) use ($post): array {
            model(Appconfig::class)->batch_save($stored + ['customer_reward_enable' => '1', 'loyalty_expiry_from' => '2020-01-01']);
            $success = json_decode($this->post('/config/saveRewards', ['loyalty_expiry_months' => $months] + $post)->getJSON(), true)['success'];

            return [$success, config(OSPOS::class)->settings['loyalty_expiry_from']];
        };
        $today = date('Y-m-d');

        try {
            $this->assertSame([true, $today], $save('12', ['loyalty_expiry_months' => '0']));
            $this->assertSame([true, '2020-01-01'], $save('12', ['loyalty_expiry_months' => '12']));
            $this->assertSame([true, '2020-01-01'], $save('18', ['loyalty_expiry_months' => '12']));
            $this->assertSame([true, $today], $save('6', ['loyalty_expiry_months' => '12']));
            $this->assertSame([true, $today], $save('12', ['loyalty_expiry_months' => '12', 'customer_reward_enable' => '0']));
            foreach (['-1', '1.5', '121', '', 'year'] as $months) {
                $this->assertSame([false, '2020-01-01'], $save($months, ['loyalty_expiry_months' => '12']), $months);
            }
        } finally {
            model(Appconfig::class)->batch_save($before);
        }
    }
}
