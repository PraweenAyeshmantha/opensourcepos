<?php

namespace App\Controllers;

use App\Libraries\AiChatClient;
use App\Libraries\AiChatSettings;
use App\Libraries\Barcode_lib;
use App\Libraries\CustomerDisplay;
use App\Libraries\Mailchimp_lib;
use App\Libraries\LoyaltyRules;
use App\Libraries\RedeemCode;
use App\Libraries\Sms_lib;
use App\Libraries\ManagerApproval;
use App\Libraries\OfflinePriceList;
use App\Libraries\Receiving_lib;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Libraries\TwoFactor;
use App\Models\Appconfig;
use App\Models\Attribute;
use App\Models\Customer_rewards;
use App\Models\Dinner_table;
use App\Models\Item;
use App\Models\Module;
use App\Models\OfflineDevice;
use App\Models\Enums\Rounding_mode;
use App\Models\Stock_location;
use App\Models\Tax;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Encryption\EncrypterInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;
use Config\OSPOS;
use Config\Services;
use DateTimeImmutable;
use DirectoryIterator;
use NumberFormatter;
use ReflectionException;
use RuntimeException;

class Config extends Secure_Controller
{
    protected $helpers = ['security'];
    private BaseConnection $db;
    private EncrypterInterface $encrypter;
    private Barcode_lib $barcode_lib;
    private Sale_lib $sale_lib;
    private Receiving_lib $receiving_lib;
    private Tax_lib $tax_lib;
    private Appconfig $appconfig;
    private Attribute $attribute;
    private Customer_rewards $customer_rewards;
    private Dinner_table $dinner_table;
    protected Module $module;
    private Stock_location $stock_location;
    private Tax $tax;
    private array $config;


    public function __construct()
    {
        parent::__construct('config');

        $this->barcode_lib = new Barcode_lib();
        $this->sale_lib = new Sale_lib();
        $this->receiving_lib = new receiving_lib();
        $this->tax_lib = new Tax_lib();
        $this->appconfig = model(Appconfig::class);
        $this->attribute = model(Attribute::class);
        $this->customer_rewards = model(Customer_rewards::class);
        $this->dinner_table = model(Dinner_table::class);
        $this->module = model(Module::class);
        $this->stock_location = model(Stock_location::class);
        $this->tax = model(Tax::class);
        $this->config = config(OSPOS::class)->settings;
        $this->db = Database::connect();

        helper('security');
        if (checkEncryption()) {
            $this->encrypter = Services::encrypter();
        } else {
            log_message('alert', 'Error preparing encryption key');
        }
    }

    /**
     * This function loads all the licenses starting with the first one being OSPOS one
     */
    private function _licenses(): array    // TODO: remove hungarian notation.  Super long function.  Perhaps we need to refactor out functions?
    {
        $i = 0;
        $composer = false;
        $npmProd = false;
        $npmDev = false;
        $license = [];

        $license[$i]['title'] = 'Open Source Point of Sale ' . config('App')->application_version;

        if (file_exists('license/LICENSE')) {
            $license[$i]['text'] = file_get_contents('license/LICENSE', false, null, 0, 3000);
        } else {
            $license[$i]['text'] = 'LICENSE file must be in OSPOS license directory. You are not allowed to use OSPOS application until the distribution copy of LICENSE file is present.';
        }

        $dir = new DirectoryIterator('license');    // Read all the files in the dir license

        foreach ($dir as $fileinfo) {    // TODO: $fileinfo doesn't match our variable naming convention
            // License files must be in couples: .version (name & version) & .license (license text)
            if ($fileinfo->isFile()) {
                if ($fileinfo->getExtension() == 'version') {
                    ++$i;

                    $basename = 'license/' . $fileinfo->getBasename('.version');

                    $license[$i]['title'] = file_get_contents($basename . '.version', false, null, 0, 100);

                    $license_text_file = $basename . '.license';

                    if (file_exists($license_text_file)) {
                        $license[$i]['text'] = file_get_contents($license_text_file, false, null, 0, 2000);
                    } else {
                        $license[$i]['text'] = $license_text_file . ' file is missing';
                    }
                } elseif ($fileinfo->getBasename() == 'composer.LICENSES') {
                    // Set a flag to indicate that the composer.LICENSES file is available and needs to be attached at the end
                    $composer = true;
                } elseif ($fileinfo->getBasename() == 'npm-prod.LICENSES') {
                    // Set a flag to indicate that the npm-prod.LICENSES file is available and needs to be attached at the end
                    $npmProd = true;
                } elseif ($fileinfo->getBasename() == 'npm-dev.LICENSES') {
                    // Set a flag to indicate that the npm-dev.LICENSES file is available and needs to be attached at the end
                    $npmDev = true;
                }
            }
        }

        // Attach the licenses from the LICENSES file generated by Composer
        if ($composer) {
            ++$i;
            $license[$i]['title'] = 'Composer Libraries';
            $license[$i]['text'] = '';

            $file = file_get_contents('license/composer.LICENSES');
            $array = json_decode($file, true);

            if (isset($array['dependencies'])) {
                foreach ($array['dependencies'] as $dependency => $details) {
                    $license[$i]['text'] .= "library: $dependency\n";

                    foreach ($details as $key => $value) {
                        if (is_array($value)) {
                            $license[$i]['text'] .= "$key: " . implode(' ', $value) . "\n";
                        } else {
                            $license[$i]['text'] .= "$key: $value\n";
                        }
                    }

                    $license[$i]['text'] .= "\n";
                }
                $license[$i]['text'] = rtrim($license[$i]['text'], "\n");
            }
        }

        // Attach the licenses from the LICENSES file generated by license-report
        if ($npmProd) {
            ++$i;
            $license[$i]['title'] = 'NPM Production Libraries';
            $license[$i]['text'] = '';

            $file = file_get_contents('license/npm-prod.LICENSES');
            $array = json_decode($file, true);

            if (is_array($array)) {
                foreach ($array as $dependency) {
                    if (!is_array($dependency) || count(array_intersect(['name', 'author', 'homepage', 'installedVersion', 'licenseType'], array_keys($dependency))) !== 5) {
                        continue;
                    }

                    $license[$i]['text'] .= "library: {$dependency['name']}\n";
                    $license[$i]['text'] .= "authors: {$dependency['author']}\n";
                    $license[$i]['text'] .= "website: {$dependency['homepage']}\n";
                    $license[$i]['text'] .= "version: {$dependency['installedVersion']}\n";
                    $license[$i]['text'] .= "license: {$dependency['licenseType']}\n";

                    $license[$i]['text'] .= "\n";
                }
            }
            $license[$i]['text'] = rtrim($license[$i]['text'], "\n");
        }

        if ($npmDev) {
            ++$i;
            $license[$i]['title'] = 'NPM Development Libraries';
            $license[$i]['text'] = '';

            $file = file_get_contents('license/npm-dev.LICENSES');
            $array = json_decode($file, true);

            if (is_array($array)) {
                foreach ($array as $dependency) {
                    if (!is_array($dependency) || count(array_intersect(['name', 'author', 'homepage', 'installedVersion', 'licenseType'], array_keys($dependency))) !== 5) {
                        continue;
                    }

                    $license[$i]['text'] .= "library: {$dependency['name']}\n";
                    $license[$i]['text'] .= "authors: {$dependency['author']}\n";
                    $license[$i]['text'] .= "website: {$dependency['homepage']}\n";
                    $license[$i]['text'] .= "version: {$dependency['installedVersion']}\n";
                    $license[$i]['text'] .= "license: {$dependency['licenseType']}\n";

                    $license[$i]['text'] .= "\n";
                }
            }
            $license[$i]['text'] = rtrim($license[$i]['text'], "\n");
        }

        return $license;
    }

    /**
     * This function loads all the available themes in the dist/bootswatch directory
     * @return array
     */
    private function _themes(): array    // TODO: Hungarian notation
    {
        $themes = [];

        // Read all themes in the dist folder
        $dir = new DirectoryIterator('resources/bootswatch');

        foreach ($dir as $dirinfo) {    // TODO: $dirinfo doesn't follow naming convention
            if ($dirinfo->isDir() && !$dirinfo->isDot() && $dirinfo->getFileName() != 'fonts') {
                $file = $dirinfo->getFileName();
                $themes[$file] = ucfirst($file);
            }
        }

        asort($themes);

        return $themes;
    }

    /**
     * @return string
     */
    public function getIndex(): string
    {
        $data['config'] = $this->config;
        $data['stock_locations'] = $this->stock_location->get_all()->getResultArray();
        $data['dinner_tables'] = $this->dinner_table->get_all()->getResultArray();
        $data['customer_rewards'] = $this->customer_rewards->get_all()->getResultArray();
        $data['support_barcode'] = $this->barcode_lib->get_list_barcodes();
        $data['barcode_fonts'] = $this->barcode_lib->listfonts('fonts');
        $data['logo_exists'] = $this->config['company_logo'] != '';
        $data['logo_src'] = !empty($this->config['company_logo']) ? base_url('uploads/' . $this->config['company_logo']) : '';
        $data['line_sequence_options'] = $this->sale_lib->get_line_sequence_options();
        $data['register_mode_options'] = $this->sale_lib->get_register_mode_options();
        $data['invoice_type_options'] = $this->sale_lib->get_invoice_type_options();
        $data['keyboardShortcutOptions'] = $this->sale_lib->getKeyShortcutsOptions();
        $data['keyboardShortcuts'] = $this->sale_lib->getKeyShortcuts();
        $data['rounding_options'] = rounding_mode::get_rounding_options();
        $data['tax_code_options'] = $this->tax_lib->get_tax_code_options();
        $data['tax_category_options'] = $this->tax_lib->get_tax_category_options();
        $data['tax_jurisdiction_options'] = $this->tax_lib->get_tax_jurisdiction_options();
        $data['show_office_group'] = $this->module->get_show_office_group();
        $data['currency_code'] = $this->config['currency_code'] ?? '';
        $data['dbVersion'] = mysqli_get_server_info($this->db->getConnection());

        // Load all the license statements, they are already XSS cleaned in the private function
        $data['licenses'] = $this->_licenses();

        // Load all the themes, already XSS cleaned in the private function
        $data['themes'] = $this->_themes();

        // General related fields
        $image_allowed_types = ['jpg', 'jpeg', 'gif', 'svg', 'webp', 'bmp', 'png', 'tif', 'tiff'];
        $data['image_allowed_types'] = array_combine($image_allowed_types, $image_allowed_types);
        $data['selected_image_allowed_types'] = explode(',', $this->config['image_allowed_types']);

        // Integrations Related fields
        $data['mailchimp']     = [];
        $data['smtp_pass_set'] = !empty($this->config['smtp_pass']);
        $data['msg_pwd_set']   = !empty($this->config['msg_pwd']);

        if (checkEncryption()) {    // TODO: Hungarian notation
            if (!isset($this->encrypter)) {
                helper('security');
                $this->encrypter = Services::encrypter();
            }

            $data['mailchimp']['api_key']     = '';
            $data['mailchimp']['api_key_set'] = !empty($this->config['mailchimp_api_key']);

            $data['mailchimp']['list_id'] = (isset($this->config['mailchimp_list_id']) && !empty($this->config['mailchimp_list_id']))
                ? $this->encrypter->decrypt($this->config['mailchimp_list_id'])
                : '';

            // Remove any backup of .env created by check_encryption()
            removeBackup();
        } else {
            $data['mailchimp']['api_key']     = '';
            $data['mailchimp']['api_key_set'] = false;
            $data['mailchimp']['list_id']     = '';
        }

        $data['mailchimp']['lists'] = $this->_mailchimp();

        $data['aiChat']            = $this->aiChatData();
        $adminId = (int) session('person_id');
        if ($this->employee->isAdmin($adminId)) {
            $security = new TwoFactor();
            $state = $security->state($adminId);
            $data['storeSecurity'] = [
                'policy' => $security->policy(),
                'options' => $security->options(),
                'requiresCode' => $security->enabled($state) && $security->active(),
                'cloudposOff' => TwoFactor::switchedOff(),
                'canEmail' => $state->email !== null,
                'employees' => $this->db->table('employees')->select('employees.person_id, username')
                    ->select('f.email IS NOT NULL AS has_email, f.secret IS NOT NULL AS has_app', false)
                    ->join('employee_security f', 'employees.person_id = f.person_id')
                    ->where('deleted', 0)->where('employees.person_id !=', $adminId)
                    ->groupStart()->where('f.email IS NOT NULL')->orWhere('f.secret IS NOT NULL')->groupEnd()
                    ->orderBy('username')->get()->getResult(),
            ];
        }
        $data['settingsGroups']    = $this->settingsGroups($data);
        $data['settingsAttention'] = $this->settingsAttention();
        $data['receiptPreview']    = $this->receiptPreview();

        return view('configs/manage', $data);
    }

    /**
     * Sections of the settings home and sidebar, grouped as in the settings mockup. Each section shows one or
     * more existing form panes (saving keeps going through each form's own endpoint); two sections can share a
     * pane, in which case the second one lists the fields it shows and the first one shows the rest.
     */
    private function settingsGroups(array $data): array
    {
        $config          = $this->config;
        $on              = lang('Config.settings_on');
        $off             = lang('Config.settings_off');
        $state           = static fn (bool $enabled): string => mb_strtolower($enabled ? $on : $off);
        $posUi           = in_array($config['pos_ui'] ?? '', POS_UI_OPTIONS, true) ? $config['pos_ui'] : POS_UI_TRADITIONAL;
        $receiptTemplate = ($config['receipt_template'] ?? '') === 'receipt_short' ? 'receipt_short' : 'receipt_default';
        $discount        = (string) (float) ($config['default_sales_discount'] ?? 0);
        $taxRates        = count(array_filter(
            [$config['default_tax_1_rate'] ?? '', $config['default_tax_2_rate'] ?? ''],
            static fn ($rate): bool => is_numeric($rate) && (float) $rate > 0,
        ));
        $email   = $this->emailDeliveryReady();
        $ai      = new AiChatSettings($config);
        $sms     = Sms_lib::isConfigured($config);
        $dateTip = strtr((string) ($config['dateformat'] ?? ''), ['d' => 'dd', 'j' => 'd', 'm' => 'mm', 'n' => 'm', 'M' => 'mmm', 'F' => 'mmmm', 'Y' => 'yyyy', 'y' => 'yy']);

        $groups = [
            'business' => [
                'store_profile'   => [['info_tab'], [$config['company'] ?? '', $config['phone'] ?? '']],
                'stock_locations' => [['stock_tab'], [
                    lang('Config.settings_location_count', [count($data['stock_locations'])]),
                    implode(', ', array_column($data['stock_locations'], 'location_name')),
                ]],
                'tables' => [['table_tab'], empty($config['dinner_table_enable'])
                    ? [$off]
                    : [$on, lang('Config.settings_table_count', [count($data['dinner_tables'])])]],
            ],
            'selling' => [
                'register' => [['general_tab'], [
                    lang('Config.pos_ui_' . $posUi),
                    lang('Config.settings_default_discount', [(int) ($config['default_sales_discount_type'] ?? PERCENT) === FIXED ? to_currency($discount) : $discount . '%']),
                ]],
                'tax' => [['tax_tab'], [
                    lang(empty($config['tax_included']) ? 'Config.settings_tax_excluded' : 'Config.settings_tax_included'),
                    $taxRates > 0 ? lang('Config.settings_default_rate_count', [$taxRates]) : '',
                ]],
                'payments' => [['locale_tab'], [
                    $config['currency_code'] ?? '',
                    lang('Config.settings_decimals', [(int) ($config['currency_decimals'] ?? 0)]),
                    implode(', ', array_values(get_payment_options())),
                ]],
                'rewards' => [['reward_tab'], empty($config['customer_reward_enable'])
                    ? [$off]
                    : [$on, lang('Config.settings_package_count', [count($data['customer_rewards'])])]],
                'approvals' => [['approval_tab'], empty($config['approvals_enabled'])
                    ? [$off]
                    : [
                        $on,
                        empty($config['approval_discount']) ? '' : lang('Approvals.discounts'),
                        ($config['approval_returns'] ?? ManagerApproval::RETURNS_OFF) === ManagerApproval::RETURNS_OFF ? '' : lang('Approvals.returns'),
                    ]],
                'customer_display' => [['customer_display_tab'], CustomerDisplay::enabled($config)
                    ? [
                        $on,
                        CustomerDisplay::autoOpen($config) ? lang('Config.customer_display_auto_open') : '',
                        CustomerDisplay::fullscreen($config) ? lang('Config.customer_display_fullscreen') : '',
                        lang('Config.customer_display_images_count', [count(CustomerDisplay::images($config)), CustomerDisplay::MAX_IMAGES]),
                    ]
                    : [$off]],
                'offline' => [['offline_tab'], OfflinePriceList::enabled($config)
                    ? [$on, lang('Offline.computers') . ': ' . count(model(OfflineDevice::class)->active())]
                    : [$off]],
            ],
            'documents' => [
                'receipt' => [['receipt_tab'], [
                    lang('Config.' . $receiptTemplate),
                    empty($config['print_after_sale']) ? '' : lang('Config.settings_print_after_sale'),
                    lang('Config.settings_font_size', [(int) ($config['receipt_font_size'] ?? 0)]),
                ]],
                'invoices' => [['invoice_tab'], [
                    lang('Config.settings_invoices_state', [$state(! empty($config['invoice_enable']))]),
                    lang('Config.settings_quotes_state', [$state(! empty($config['invoice_enable']))]),
                    lang('Config.settings_work_orders_state', [$state(! empty($config['work_order_enable']))]),
                ]],
                'barcodes' => [['barcode_tab'], [
                    $config['barcode_type'] ?? '',
                    lang('Config.settings_per_row', [(int) ($config['barcode_num_in_row'] ?? 0)]),
                ]],
            ],
            'system' => [
                'appearance' => [['general_tab'], [
                    ucfirst((string) ($config['theme'] ?? '')),
                    lang('Config.settings_seasonal_state', [$state(($config['seasonal_period'] ?? 'dates') !== 'off')]),
                ], ['theme', 'seasonal_period', 'seasonal_always', 'seasonal_schedule', 'login_form', 'notify_horizontal_position', 'gcaptcha_enable', 'gcaptcha_site_key', 'gcaptcha_secret_key']],
                'regional' => [['locale_tab'], [
                    ucfirst((string) ($config['language'] ?? '')),
                    $config['timezone'] ?? '',
                    $dateTip,
                ], ['country_codes', 'language', 'timezone', 'datetimeformat', 'date_or_time_format', 'financial_year']],
                'shortcuts' => [['shortcuts_tab'], [lang('Config.settings_shortcuts_summary')]],
                'email'     => [['email_tabs', 'message_tabs'], $email || $sms
                    ? [$email ? strtoupper((string) ($config['protocol'] ?? '')) : '', $email && ($config['protocol'] ?? '') === 'smtp' ? ($config['smtp_host'] ?? '') : '', $sms ? 'SMS' : '']
                    : [lang('Config.settings_not_set_up')], [], ! $email && ! $sms],
                'integrations' => [['integrations_tabs'], [
                    lang('Config.mailchimp'),
                    lang(empty($data['mailchimp']['api_key_set']) ? 'Config.settings_not_connected' : 'Config.settings_connected'),
                ]],
                'ai_assistant' => [['ai_tabs'], $ai->usesOwnKey()
                    ? [lang('Config.settings_ai_own_key'), $ai->providerName(), $ai->model()]
                    : [lang('Config.settings_ai_system'), $ai->providerName()], [], $ai->keyRejectedAt() !== ''],
                ...(!isset($data['storeSecurity']) ? [] : [
                    'security' => [['security_tabs'], [
                        lang('Security2fa.title'), lang('Security2fa.' . $data['storeSecurity']['policy']),
                    ]],
                ]),
                'system_info' => [['system_tabs', 'license_tabs'], [lang('Config.settings_system_info_summary')]],
            ],
        ];

        $result = [];

        foreach ($groups as $groupKey => $sections) {
            $items = [];

            foreach ($sections as $sectionKey => $section) {
                [$panes, $summaryParts] = $section;

                $items[] = [
                    'key'       => $sectionKey,
                    'panes'     => $panes,
                    'fields'    => $section[2] ?? [],
                    'attention' => $section[3] ?? false,
                    'title'     => lang("Config.settings_section_{$sectionKey}"),
                    'summary'   => implode(' · ', array_filter(array_map('strval', $summaryParts), static fn (string $part): bool => trim($part) !== '')),
                ];
            }

            $result[] = ['key' => $groupKey, 'title' => lang("Config.settings_group_{$groupKey}"), 'sections' => $items];
        }

        return $result;
    }

    private function emailDeliveryReady(): bool
    {
        $protocol = $this->config['protocol'] ?? '';

        return ! (($protocol === 'smtp' && trim((string) ($this->config['smtp_host'] ?? '')) === '')
            || ($protocol === 'sendmail' && trim((string) ($this->config['mailpath'] ?? '')) === ''));
    }

    /**
     * Problems shown above the settings tiles, each with an icon (warning, mail or info), its action label and
     * the section that fixes it.
     */
    private function settingsAttention(): array
    {
        $config       = $this->config;
        $attention    = [];
        $returnPolicy = trim((string) ($config['return_policy'] ?? ''));

        if (preg_match('/[\p{L}\p{N}]/u', $returnPolicy) !== 1) {
            $attention[] = [
                'section' => 'store_profile',
                'icon'    => 'warning',
                'action'  => lang('Config.settings_fix'),
                'message' => $returnPolicy === ''
                    ? lang('Config.settings_attention_return_policy_empty')
                    : lang('Config.settings_attention_return_policy', [mb_strimwidth($returnPolicy, 0, 24, '…')]),
            ];
        }

        if (! $this->emailDeliveryReady()) {
            $attention[] = ['section' => 'email', 'icon' => 'mail', 'action' => lang('Config.settings_set_up'), 'message' => lang('Config.settings_attention_email_delivery')];
        }

        $ai = new AiChatSettings($config);
        if ($ai->keyRejectedAt() !== '') {
            $attention[] = [
                'section' => 'ai_assistant',
                'icon'    => 'warning',
                'action'  => lang('Config.settings_fix'),
                'message' => lang('Config.settings_attention_ai_key', [$ai->providerName()]),
            ];
        }

        $missingEmail   = trim((string) ($config['email'] ?? '')) === '';
        $missingWebsite = trim((string) ($config['website'] ?? '')) === '';

        if ($missingEmail || $missingWebsite) {
            $attention[] = [
                'section' => 'store_profile',
                'icon'    => 'info',
                'action'  => lang('Config.settings_add'),
                'message' => lang(match (true) {
                    $missingEmail && $missingWebsite => 'Config.settings_attention_store_email_website',
                    $missingEmail                    => 'Config.settings_attention_store_email',
                    default                          => 'Config.settings_attention_store_website',
                }),
            ];
        }

        return $attention;
    }

    /**
     * Sample sale for the receipt preview, totalled with the store's default tax rate and currency format.
     */
    private function receiptPreview(): array
    {
        $rate        = (float) ($this->config['default_tax_1_rate'] ?? 0);
        $taxIncluded = ! empty($this->config['tax_included']);
        $sample      = [
            ['number' => 1, 'price' => 410.0, 'quantity' => 2, 'discount' => 41.0],
            ['number' => 2, 'price' => 540.0, 'quantity' => 1, 'discount' => 0.0],
        ];

        $lines    = [];
        $subtotal = 0.0;
        $discount = 0.0;

        foreach ($sample as $line) {
            $lineTotal = $line['price'] * $line['quantity'] - $line['discount'];
            $subtotal += $lineTotal;
            $discount += $line['discount'];
            $lines[] = [
                'name'     => lang('Config.settings_preview_item', [$line['number']]),
                'price'    => to_currency((string) $line['price']),
                'quantity' => to_quantity_decimals((string) $line['quantity']),
                'total'    => to_currency((string) $lineTotal),
            ];
        }

        $tax = $taxIncluded ? $subtotal * $rate / (100 + $rate) : $subtotal * $rate / 100;

        return [
            'lines'    => $lines,
            'subtotal' => to_currency((string) $subtotal),
            'discount' => to_currency((string) $discount),
            'taxLabel' => lang('Sales.tax') . ' ' . to_tax_decimals($rate) . '%',
            'tax'      => to_currency((string) $tax),
            'total'    => to_currency((string) ($taxIncluded ? $subtotal : $subtotal + $tax)),
        ];
    }

    /**
     * Saves company information. Used in app/Views/configs/info_config.php
     *
     * @throws ReflectionException
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveInfo(): ResponseInterface
    {
        $upload_data = $this->upload_logo();
        $upload_success = empty($upload_data['error']);

        $batch_save_data = [
            'company'       => $this->request->getPost('company'),
            'address'       => $this->request->getPost('address'),
            'phone'         => $this->request->getPost('phone'),
            'email'         => strtolower($this->request->getPost('email', FILTER_SANITIZE_EMAIL)),
            'fax'           => $this->request->getPost('fax'),
            'website'       => $this->request->getPost('website', FILTER_SANITIZE_URL),
            'return_policy' => $this->request->getPost('return_policy')
        ];

        if (!empty($upload_data['orig_name']) && $upload_data['raw_name']) {
            $batch_save_data['company_logo'] = $upload_data['raw_name'] . '.' . $upload_data['file_ext'];
        }

        $result = $this->appconfig->batch_save($batch_save_data);
        $success = $upload_success && $result;
        $message = lang('Config.saved_' . ($success ? '' : 'un') . 'successfully');
        $message = $upload_success ? $message : strip_tags($upload_data['error']);

        return $this->response->setJSON(['success' => $success, 'message' => $message]);
    }


    /**
     * @return array
     */
    private function upload_logo(): array
    {
        $file = $this->request->getFile('company_logo');
        if (!$file) {
            return [];
        }

        helper(['form']);
        $validation_rule = [
            'company_logo' => [
                'label' => 'Company logo',
                'rules' => [
                    'uploaded[company_logo]',
                    'is_image[company_logo]',
                    'max_size[company_logo,1024]',
                    'mime_in[company_logo,image/png,image/jpg,image/jpeg,image/gif]',
                    'ext_in[company_logo,png,jpg,gif]',
                    'max_dims[company_logo,800,680]',
                ]
            ]
        ];

        if (!$this->validate($validation_rule)) {
            return (['error' => $this->validator->getError('company_logo')]);
        }


        $filename = $file->getClientName();
        $info = pathinfo($filename);
        helper('security');

        $file_info = [
            'orig_name' => $filename,
            'raw_name'  => sanitize_filename($info['filename']),
            'file_ext'  => $file->guessExtension()
        ];

        $file->move(FCPATH . 'uploads/', $file_info['raw_name'] . '.' . $file_info['file_ext'], true);

        return ($file_info);
    }

    /**
     * Saves general configuration. Used in app/Views/configs/general_config.php
     *
     * @throws ReflectionException
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveGeneral(): ResponseInterface
    {
        $rules = [
            'theme'           => 'permit_empty|themeExists',
            'pos_ui' => [
                'label' => lang('Config.pos_ui'),
                'rules' => 'permit_empty|in_list[' . implode(',', POS_UI_OPTIONS) . ']',
            ],
            'seasonal_theme'  => [
                'label' => lang('Config.seasonal_theme'),
                'rules' => 'permit_empty|in_list[off,' . implode(',', SEASONAL_THEMES) . ']',
            ],
            'seasonal_period' => [
                'label' => lang('Config.seasonal_period'),
                'rules' => 'permit_empty|in_list[' . implode(',', SEASONAL_PERIODS) . ']',
            ],
            'purchase_order_buffer' => [
                'label'  => lang('Config.purchase_order_buffer'),
                'rules'  => 'permit_empty|nonNegativeDecimal',
                'errors' => ['nonNegativeDecimal' => lang('Config.purchase_order_buffer_number')],
            ],
        ];
        if (!$this->validate($rules)) {
            $errors = $this->validator->getErrors();
            return $this->response->setJSON(['success' => false, 'message' => reset($errors)]);
        }

        $postedSchedule = $this->request->getPost('seasonal_schedule');
        $seasonalSchedule = is_array($postedSchedule) ? $this->readSeasonalSchedule($postedSchedule) : null;
        $seasonalError = $seasonalSchedule !== null ? $this->validateSeasonalSchedule($seasonalSchedule) : null;
        if ($seasonalError !== null) {
            return $this->response->setJSON(['success' => false, 'message' => $seasonalError]);
        }

        $batchSaveData = [
            'sale_item_editor'                  => $this->request->getPost('sale_item_editor') != null,
            'pos_ui'                            => $this->request->getPost('pos_ui') ?: POS_UI_TRADITIONAL,
            'theme'                             => $this->request->getPost('theme'),
            'seasonal_theme'                    => $this->request->getPost('seasonal_theme') ?: 'off',
            'seasonal_period'                   => $this->request->getPost('seasonal_period') ?: 'dates',
            'login_form'                        => $this->request->getPost('login_form'),
            'default_sales_discount_type'       => $this->request->getPost('default_sales_discount_type') != null,
            'default_sales_discount'            => parse_decimals($this->request->getPost('default_sales_discount')),
            'default_receivings_discount_type'  => $this->request->getPost('default_receivings_discount_type') != null,
            'default_receivings_discount'       => parse_decimals($this->request->getPost('default_receivings_discount')),
            'enforce_privacy'                   => $this->request->getPost('enforce_privacy') != null,
            'receiving_calculate_average_price' => $this->request->getPost('receiving_calculate_average_price') != null,
            'lines_per_page'                    => $this->request->getPost('lines_per_page', FILTER_SANITIZE_NUMBER_INT),
            'notify_horizontal_position'        => $this->request->getPost('notify_horizontal_position'),
            'notify_vertical_position'          => $this->request->getPost('notify_vertical_position'),
            'image_max_width'                   => $this->request->getPost('image_max_width', FILTER_SANITIZE_NUMBER_INT),
            'image_max_height'                  => $this->request->getPost('image_max_height', FILTER_SANITIZE_NUMBER_INT),
            'image_max_size'                    => $this->request->getPost('image_max_size', FILTER_SANITIZE_NUMBER_INT),
            'image_allowed_types'               => implode(',', $this->request->getPost('image_allowed_types')),
            'gcaptcha_enable'                   => $this->request->getPost('gcaptcha_enable') != null,
            'gcaptcha_secret_key'               => $this->request->getPost('gcaptcha_secret_key'),
            'gcaptcha_site_key'                 => $this->request->getPost('gcaptcha_site_key'),
            'suggestions_first_column'          => $this->validateSuggestionsColumn($this->request->getPost('suggestions_first_column'), 'first'),
            'suggestions_second_column'         => $this->validateSuggestionsColumn($this->request->getPost('suggestions_second_column'), 'other'),
            'suggestions_third_column'          => $this->validateSuggestionsColumn($this->request->getPost('suggestions_third_column'), 'other'),
            'giftcard_number'                   => $this->request->getPost('giftcard_number'),
            'derive_sale_quantity'              => $this->request->getPost('derive_sale_quantity') != null,
            'multi_pack_enabled'                => $this->request->getPost('multi_pack_enabled') != null,
            'include_hsn'                       => $this->request->getPost('include_hsn') != null,
            'category_dropdown'                 => $this->request->getPost('category_dropdown') != null
        ];

        foreach ($seasonalSchedule ?? [] as $theme => $entry) {
            $batchSaveData["seasonal_{$theme}_enabled"] = $entry['enabled'];
            $batchSaveData["seasonal_{$theme}_start"] = $entry['start'];
            $batchSaveData["seasonal_{$theme}_end"] = $entry['end'];
        }

        $purchaseOrderBuffer = trim((string) $this->request->getPost('purchase_order_buffer'));
        if ($purchaseOrderBuffer !== '') {
            $batchSaveData['purchase_order_buffer'] = sprintf('%.3F', (float) parse_quantity($purchaseOrderBuffer));
        }

        $this->module->set_show_office_group($this->request->getPost('show_office_group') != null);

        $this->db->transStart();

        $attributeSuccess = true;
        if ($batchSaveData['category_dropdown']) {
            $definitionData['definition_name'] = 'ospos_category';
            $definitionData['definition_flags'] = 0;
            $definitionData['definition_type'] = 'DROPDOWN';
            $definitionData['definition_id'] = CATEGORY_DEFINITION_ID;
            $definitionData['deleted'] = 0;

            $attributeSuccess = $this->attribute->saveDefinition($definitionData, CATEGORY_DEFINITION_ID);
        } elseif ($batchSaveData['category_dropdown'] == NO_DEFINITION_ID) {
            $attributeSuccess = $this->attribute->deleteDefinition(CATEGORY_DEFINITION_ID);
        }

        $success = $attributeSuccess && $this->appconfig->batch_save($batchSaveData);

        $this->db->transComplete();

        $success = $success && $this->db->transStatus();

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * Checks a number against the currently selected locale. Used in app/Views/configs/locale_config.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postCheckNumberLocale(): ResponseInterface
    {
        $numberLocale = $this->request->getPost('number_locale');
        $saveNumberLocale = $this->request->getPost('save_number_locale');
        $postedCurrencySymbol = $this->request->getPost('currency_symbol');
        $postedCurrencyCode = $this->request->getPost('currency_code');

        $fmt = new NumberFormatter($numberLocale, NumberFormatter::CURRENCY);

        // Use posted values if provided, otherwise fall back to locale defaults
        $currencySymbol = $postedCurrencySymbol !== '' ? $postedCurrencySymbol : $fmt->getSymbol(NumberFormatter::CURRENCY_SYMBOL);
        $currencyCode = $postedCurrencyCode !== '' ? $postedCurrencyCode : $fmt->getTextAttribute(NumberFormatter::CURRENCY_CODE);

        // Update saved locale if it changed
        if ($numberLocale !== $saveNumberLocale) {
            $saveNumberLocale = $numberLocale;
        }

        if ($this->request->getPost('thousands_separator') == 'false') {
            $fmt->setTextAttribute(NumberFormatter::GROUPING_SEPARATOR_SYMBOL, '');
        }

        $fmt->setSymbol(NumberFormatter::CURRENCY_SYMBOL, $currencySymbol);
        $numberLocaleExample = $fmt->format(1234567890.12300);

        return $this->response->setJSON([
            'success'               => $numberLocaleExample != false,
            'save_number_locale'    => $saveNumberLocale,
            'number_locale_example' => $numberLocaleExample,
            'currency_symbol'       => $currencySymbol,
            'currency_code'         => $currencyCode,
        ]);
    }

    /**
     * Saves locale configuration. Used in app/Views/configs/locale_config.php
     *
     * @throws ReflectionException
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveLocale(): ResponseInterface
    {
        $rules = [
            'payment_reference_code_min' => 'required|integer|greater_than[0]',
            'payment_reference_code_max' => 'required|integer|gte_field[payment_reference_code_min]',
        ];
        if (!$this->validate($rules)) {
            $errors = $this->validator->getErrors();
            return $this->response->setJSON(['success' => false, 'message' => reset($errors)]);
        }

        $language = $this->request->getPost('language');
        if (!in_array($language, array_keys(get_languages()), true)) {
            return $this->response->setJSON(['success' => false, 'message' => 'Invalid language']);
        }

        $exploded = explode(":", $language);
        $currency_symbol = $this->request->getPost('currency_symbol');
        $batch_save_data = [
            'currency_symbol'            => htmlspecialchars($currency_symbol ?? ''),
            'currency_code'              => $this->request->getPost('currency_code'),
            'language_code'              => $exploded[0],
            'language'                   => $exploded[1],
            'timezone'                   => $this->request->getPost('timezone'),
            'dateformat'                 => $this->request->getPost('dateformat'),
            'timeformat'                 => $this->request->getPost('timeformat'),
            'thousands_separator'        => $this->request->getPost('thousands_separator') != null,
            'number_locale'              => $this->request->getPost('number_locale'),
            'currency_decimals'          => $this->request->getPost('currency_decimals', FILTER_SANITIZE_NUMBER_INT),
            'tax_decimals'               => $this->request->getPost('tax_decimals', FILTER_SANITIZE_NUMBER_INT),
            'quantity_decimals'          => $this->request->getPost('quantity_decimals', FILTER_SANITIZE_NUMBER_INT),
            'country_codes'              => htmlspecialchars($this->request->getPost('country_codes')),
            'payment_options_order'      => $this->request->getPost('payment_options_order'),
            'payment_reference_code_min' => $this->request->getPost('payment_reference_code_min', FILTER_SANITIZE_NUMBER_INT),
            'payment_reference_code_max' => $this->request->getPost('payment_reference_code_max', FILTER_SANITIZE_NUMBER_INT),
            'date_or_time_format'        => $this->request->getPost('date_or_time_format') != null,
            'cash_decimals'              => $this->request->getPost('cash_decimals', FILTER_SANITIZE_NUMBER_INT),
            'cash_rounding_code'         => $this->request->getPost('cash_rounding_code'),
            'financial_year'             => $this->request->getPost('financial_year', FILTER_SANITIZE_NUMBER_INT)
        ];

        $success = $this->appconfig->batch_save($batch_save_data);

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * Saves email configuration. Used in app/Views/configs/email_config.php
     *
     * @throws ReflectionException
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveEmail(): ResponseInterface
    {
        $postedPass = (string) $this->request->getPost('smtp_pass');

        if (checkEncryption() && $postedPass !== '') {
            $password = $this->encrypter->encrypt($postedPass);
        } else {
            $password = (string) ($this->config['smtp_pass'] ?? '');
        }

        $protocol = $this->request->getPost('protocol');
        $mailpath = $this->request->getPost('mailpath');

        $rules = [
            'mailpath' => [
                'label' => lang('Config.email_mailpath'),
                'rules' => ($protocol === 'sendmail' ? 'required' : 'permit_empty') . '|valid_path_strict'
            ]
        ];
        $messages = [
            'mailpath' => [
                'required'          => lang('Config.mailpath_invalid'),
                'valid_path_strict' => lang('Config.mailpath_invalid')
            ]
        ];

        if ($error = $this->validateFields($rules, $messages)) {
            return $error;
        }

        $batch_save_data = [
            'protocol'     => $protocol,
            'mailpath'     => $mailpath,
            'smtp_host'    => $this->request->getPost('smtp_host'),
            'smtp_user'    => $this->request->getPost('smtp_user'),
            'smtp_pass'    => $password,
            'smtp_port'    => $this->request->getPost('smtp_port', FILTER_SANITIZE_NUMBER_INT),
            'smtp_timeout' => $this->request->getPost('smtp_timeout', FILTER_SANITIZE_NUMBER_INT),
            'smtp_crypto'  => $this->request->getPost('smtp_crypto')
        ];

        $success = $this->appconfig->batch_save($batch_save_data);

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * Saves SMS message configuration. Used in app/Views/configs/message_config.php.
     *
     * @throws ReflectionException
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveMessage(): ResponseInterface
    {
        $postedPwd = (string) $this->request->getPost('msg_pwd');

        if (checkEncryption() && $postedPwd !== '') {
            $password = $this->encrypter->encrypt($postedPwd);
        } else {
            $password = (string) ($this->config['msg_pwd'] ?? '');
        }

        $batch_save_data = [
            'msg_msg' => $this->request->getPost('msg_msg'),
            'msg_uid' => $this->request->getPost('msg_uid'),
            'msg_pwd' => $password,
            'msg_src' => $this->request->getPost('msg_src')
        ];

        $gateway = $this->request->getPost('msg_gateway');
        if ($gateway !== null) {
            if ($gateway !== '' && !isset(Sms_lib::GATEWAYS[$gateway])) {
                return $this->response->setJSON(['success' => false, 'message' => lang('Config.saved_unsuccessfully')]);
            }
            $batch_save_data['msg_gateway'] = $gateway;
        }

        $success = $this->appconfig->batch_save($batch_save_data);

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * This function fetches all the available lists from Mailchimp for the given API key
     */
    private function _mailchimp(string $api_key = ''): array    // TODO: Hungarian notation
    {
        $mailchimp_lib = new Mailchimp_lib(['api_key' => $api_key]);

        $result = [];

        $lists = $mailchimp_lib->getLists();
        if ($lists !== false) {
            if (is_array($lists) && !empty($lists['lists']) && is_array($lists['lists'])) {
                foreach ($lists['lists'] as $list) {
                    $result[$list['id']] = $list['name'] . ' [' . $list['stats']['member_count'] . ']';
                }
            }
        }

        return $result;
    }

    /**
     * Gets Mailchimp lists when a valid API key is inserted. Used in app/Views/configs/integrations_config.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postCheckMailchimpApiKey(): ResponseInterface
    {
        $lists = $this->_mailchimp($this->request->getPost('mailchimp_api_key'));
        $success = count($lists) > 0;

        return $this->response->setJSON([
            'success'         => $success,
            'message'         => lang('Config.mailchimp_key_' . ($success ? '' : 'un') . 'successfully'),
            'mailchimp_lists' => $lists
        ]);
    }

    /**
     * Saves Mailchimp configuration. Used in app/Views/configs/integrations_config.php
     *
     * @throws ReflectionException
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveMailchimp(): ResponseInterface
    {
        $postedKey  = (string) $this->request->getPost('mailchimp_api_key');
        $postedList = (string) $this->request->getPost('mailchimp_list_id');

        if (checkEncryption()) {
            $api_key = $postedKey !== ''
                ? $this->encrypter->encrypt($postedKey)
                : (string) ($this->config['mailchimp_api_key'] ?? '');

            $list_id = $postedList !== ''
                ? $this->encrypter->encrypt($postedList)
                : (string) ($this->config['mailchimp_list_id'] ?? '');
        } else {
            $api_key = $postedKey !== ''
                ? (string) $postedKey
                : (string) ($this->config['mailchimp_api_key'] ?? '');

            $list_id = $postedList !== ''
                ? (string) $postedList
                : (string) ($this->config['mailchimp_list_id'] ?? '');
        }

        $batch_save_data = ['mailchimp_api_key' => $api_key, 'mailchimp_list_id' => $list_id];

        $success = $this->appconfig->batch_save($batch_save_data);

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * Values for app/Views/configs/ai_config.php. The saved key itself never reaches the page.
     */
    private function aiChatData(): array
    {
        $ai = new AiChatSettings($this->config);

        return [
            'mode'            => $ai->mode(),
            'provider'        => $ai->savedProvider(),
            'model'           => $ai->savedModel(),
            'keySet'          => $ai->hasSavedKey(),
            'keyHint'         => $ai->keyHint(),
            'fallback'        => $ai->fallbackToSystem(),
            'insights'        => $ai->answersBusinessQuestions(),
            'insightsAdmin'   => $this->isAiAdmin(),
            'encryption'      => isset($this->encrypter),
            'systemReady'     => (string) env('gemini.apiKey', '') !== '',
            'systemProvider'  => AiChatSettings::providerLabel(AiChatSettings::SYSTEM_PROVIDER),
            'systemModel'     => AiChatSettings::systemModel(),
            'dailyUserLimit'  => max(1, (int) env('aiChat.dailyUserLimit', 100)),
            'dailyStoreLimit' => max(1, (int) env('aiChat.dailyStoreLimit', 1000)),
            'providers'       => array_map(
                static fn (array $provider): array => ['name' => $provider['name'], 'model' => $provider['model'], 'keyPrefix' => $provider['key_prefix']],
                AiChatSettings::PROVIDERS,
            ),
        ];
    }

    /**
     * Checks a key with its provider and lists the chat models it can use. With no key posted, the saved key
     * is checked when it belongs to the same provider. Used in app/Views/configs/ai_config.php
     *
     * @noinspection PhpUnused
     */
    public function postTestAiChat(): ResponseInterface
    {
        $provider = $this->request->getPost('ai_chat_provider');
        if (! AiChatSettings::isProvider($provider)) {
            return $this->aiChatError(lang('Config.ai_chat_provider_invalid'));
        }
        $apiKey = $this->aiChatKey($provider, trim((string) $this->request->getPost('ai_chat_api_key')));
        if (! is_string($apiKey)) {
            return $apiKey;
        }

        try {
            $models = AiChatSettings::clientFor($provider, Services::curlrequest(), $apiKey, '')->models();
        } catch (RuntimeException $exception) {
            return $this->aiChatProviderError($provider, $exception);
        }
        $preferred = AiChatSettings::PROVIDERS[$provider]['model'];

        return $this->response->setJSON([
            'success'  => true,
            'message'  => lang('Config.ai_chat_connected', [count($models)]),
            'models'   => $models,
            'selected' => in_array($preferred, $models, true) ? $preferred : ($models[0] ?? ''),
        ]);
    }

    /**
     * Saves the AI chat choice. An own key is checked with its provider before it is stored, encrypted.
     * Used in app/Views/configs/ai_config.php
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postSaveAiChat(): ResponseInterface
    {
        $mode     = $this->request->getPost('ai_chat_mode');
        $fallback = $this->request->getPost('ai_chat_fallback') === '1' ? '1' : '0';

        if (! in_array($mode, [AiChatSettings::MODE_SYSTEM, AiChatSettings::MODE_OWN_KEY], true)) {
            return $this->aiChatError(lang('Config.ai_chat_mode_invalid'));
        }

        $provider = $this->request->getPost('ai_chat_provider');
        if ($mode === AiChatSettings::MODE_OWN_KEY && ! AiChatSettings::isProvider($provider)) {
            return $this->aiChatError(lang('Config.ai_chat_provider_invalid'));
        }
        // An administrator agreed to one recipient of the figures, so a change of recipient switches them off.
        $saved         = new AiChatSettings($this->config);
        $sameRecipient = $saved->mode() === $mode && ($mode === AiChatSettings::MODE_SYSTEM || $saved->savedProvider() === $provider);
        $insights      = $sameRecipient && $saved->answersBusinessQuestions() ? '1' : '0';
        if ($this->isAiAdmin()) {
            $insights = $this->request->getPost('ai_chat_insights') === '1' ? '1' : '0';
        } elseif ($insights === '0' && $this->request->getPost('ai_chat_insights') === '1') {
            return $this->aiChatError(lang('Config.ai_chat_insights_admin'));
        }
        if ($mode === AiChatSettings::MODE_SYSTEM) {
            return $this->aiChatSaved(['ai_chat_mode' => AiChatSettings::MODE_SYSTEM, 'ai_chat_fallback' => $fallback, 'ai_chat_insights' => $insights]);
        }
        $model = trim((string) $this->request->getPost('ai_chat_model'));
        if ($model === AiChatSettings::CUSTOM_MODEL) {
            $model = trim((string) $this->request->getPost('ai_chat_model_custom'));
        }
        if (preg_match(AiChatClient::MODEL_PATTERN, $model) !== 1) {
            return $this->aiChatError(lang('Config.ai_chat_model_invalid'));
        }
        $postedKey = trim((string) $this->request->getPost('ai_chat_api_key'));
        $apiKey    = $this->aiChatKey($provider, $postedKey);
        if (! is_string($apiKey)) {
            return $apiKey;
        }

        try {
            AiChatSettings::clientFor($provider, Services::curlrequest(), $apiKey, $model)->models();
        } catch (RuntimeException $exception) {
            return $this->aiChatProviderError($provider, $exception);
        }

        $data = [
            'ai_chat_mode'      => AiChatSettings::MODE_OWN_KEY,
            'ai_chat_provider'  => $provider,
            'ai_chat_model'     => $model,
            'ai_chat_fallback'  => $fallback,
            'ai_chat_insights'  => $insights,
            'ai_chat_key_error' => '',
        ];
        if ($postedKey !== '') {
            $data['ai_chat_api_key']  = $this->encrypter->encrypt($postedKey);
            $data['ai_chat_key_hint'] = substr($postedKey, -4);
        }

        return $this->aiChatSaved($data);
    }

    /**
     * Deletes the saved key and returns AI chat to the system default. Used in app/Views/configs/ai_config.php
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postRemoveAiChatKey(): ResponseInterface
    {
        return $this->aiChatSaved([
            'ai_chat_mode'      => AiChatSettings::MODE_SYSTEM,
            'ai_chat_api_key'   => '',
            'ai_chat_key_hint'  => '',
            'ai_chat_insights'  => '0',
            'ai_chat_key_error' => '',
        ]);
    }

    /**
     * Sending business figures to an AI provider is an administrator's decision, not one for everyone who may change settings.
     */
    private function isAiAdmin(): bool
    {
        return $this->employee->isAdmin((int) $this->employee->get_logged_in_employee_info()->person_id);
    }

    /**
     * The posted key, else the saved one when it belongs to $provider; an error response when there is none.
     */
    private function aiChatKey(string $provider, string $postedKey): string|ResponseInterface
    {
        if (! isset($this->encrypter)) {
            return $this->aiChatError(lang('Config.ai_chat_encryption_required'));
        }
        if ($postedKey !== '') {
            return preg_match(AiChatSettings::KEY_PATTERN, $postedKey) === 1 ? $postedKey : $this->aiChatError(lang('Config.ai_chat_key_format'));
        }

        $saved  = new AiChatSettings($this->config, $this->encrypter);
        $apiKey = $saved->savedProvider() === $provider ? $saved->apiKey() : '';

        return $apiKey !== '' ? $apiKey : $this->aiChatError(lang('Config.ai_chat_key_required'));
    }

    private function aiChatProviderError(string $provider, RuntimeException $exception): ResponseInterface
    {
        $name = AiChatSettings::providerLabel($provider);

        return $this->aiChatError(match ($exception->getMessage()) {
            'authentication' => lang('Config.ai_chat_key_rejected', [$name]),
            'quota'          => lang('Config.ai_chat_quota', [$name]),
            default          => lang('Config.ai_chat_unavailable', [$name]),
        });
    }

    private function aiChatError(string $message): ResponseInterface
    {
        return $this->response->setJSON(['success' => false, 'message' => $message]);
    }

    /**
     * @throws ReflectionException
     */
    private function aiChatSaved(array $data): ResponseInterface
    {
        $success = $this->appconfig->batch_save($data);

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * Gets all stock locations. Used in app/Views/configs/stock_config.php
     *
     * @return string
     * @noinspection PhpUnused
     */
    public function getStockLocations(): string
    {
        $stock_locations = $this->stock_location->get_all()->getResultArray();

        return view('partial/stock_locations', ['stock_locations' => $stock_locations]);
    }

    /**
     * @return string
     */
    public function getDinnerTables(): string
    {
        $dinner_tables = $this->dinner_table->get_all()->getResultArray();

        return view('partial/dinner_tables', ['dinner_tables' => $dinner_tables]);
    }


    /**
     * Gets all tax categories.
     *
     * @return string
     */
    public function ajax_tax_categories(): string    // TODO: Is this function called anywhere in the code?
    {
        $tax_categories = $this->tax->get_all_tax_categories()->getResultArray();

        return view('partial/tax_categories', ['tax_categories' => $tax_categories]);
    }

    /**
     * Gets all customer rewards. Used in app/Views/configs/reward_config.php
     *
     * @return string
     * @noinspection PhpUnused
     */
    public function getCustomerRewards(): string
    {
        $customer_rewards = $this->customer_rewards->get_all()->getResultArray();

        return view('partial/customer_rewards', ['customer_rewards' => $customer_rewards]);
    }

    /**
     * @return void
     */
    private function _clear_session_state(): void    // TODO: Hungarian notation
    {
        $this->sale_lib->clear_sale_location();
        $this->sale_lib->clear_table();
        $this->sale_lib->clear_all();
        $this->receiving_lib = new Receiving_lib();
        $this->receiving_lib->clear_stock_source();
        $this->receiving_lib->clear_stock_destination();
        $this->receiving_lib->clear_all();
    }

    /**
     * Saves stock locations. Used in app/Views/configs/stock_config.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveLocations(): ResponseInterface
    {
        $this->db->transStart();

        $not_to_delete = [];
        foreach ($this->request->getPost() as $key => $value) {
            if (str_contains($key, 'stock_location')) {
                // Save or update
                foreach ($value as $location_id => $location_name) {
                    $location_data = ['location_name' => $location_name];
                    if ($this->stock_location->save_value($location_data, $location_id)) {
                        $location_id = $this->stock_location->get_location_id($location_name);
                        $not_to_delete[] = $location_id;
                        $this->_clear_session_state();
                    }
                }
            }
        }

        // All locations not available in post will be deleted now
        $deleted_locations = $this->stock_location->get_all()->getResultArray();

        foreach ($deleted_locations as $location => $location_data) {
            if (!in_array($location_data['location_id'], $not_to_delete)) {
                $this->stock_location->delete($location_data['location_id']);
            }
        }

        $this->db->transComplete();

        $success = $this->db->transStatus();

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * Saves all dinner tables. Used in app/Views/configs/table_config.php
     *
     * @throws ReflectionException
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveTables(): ResponseInterface
    {
        $this->db->transStart();

        $dinner_table_enable = $this->request->getPost('dinner_table_enable') != null;

        $this->appconfig->save(['dinner_table_enable' => $dinner_table_enable]);

        if ($dinner_table_enable) {
            $not_to_delete = [];
            foreach ($this->request->getPost() as $key => $value) {    // TODO: Not sure if this is the best way to filter the array
                if (strstr($key, 'dinner_table') && $key != 'dinner_table_enable') {
                    $dinner_table_id = preg_replace("/.*?_(\d+)$/", "$1", $key);
                    $not_to_delete[] = $dinner_table_id;

                    // Save or update
                    $table_data = ['name' => $value];
                    if ($this->dinner_table->save_value($table_data, $dinner_table_id)) {
                        $this->_clear_session_state();    // TODO: Remove hungarian notation.
                    }
                }
            }

            // All tables not available in post will be deleted now
            $deleted_tables = $this->dinner_table->get_all()->getResultArray();

            foreach ($deleted_tables as $dinner_tables => $table) {
                if (!in_array($table['dinner_table_id'], $not_to_delete)) {
                    $this->dinner_table->delete($table['dinner_table_id']);
                }
            }
        }

        $this->db->transComplete();

        $success = $this->db->transStatus();

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * Saves tax configuration. Used in app/Views/configs/tax_config.php
     *
     * @throws ReflectionException
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveTax(): ResponseInterface
    {
        $default_tax_1_rate = parse_tax(filter_var($this->request->getPost('default_tax_1_rate'), FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION));
        $default_tax_2_rate = parse_tax(filter_var($this->request->getPost('default_tax_2_rate'), FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION));

        if ((is_numeric($default_tax_1_rate) && $default_tax_1_rate < 0) || (is_numeric($default_tax_2_rate) && $default_tax_2_rate < 0)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Config.default_tax_rate_non_negative')]);
        }

        $batch_save_data = [
            'default_tax_1_rate'        => $default_tax_1_rate,
            'default_tax_1_name'        => $this->request->getPost('default_tax_1_name'),
            'default_tax_2_rate'        => $default_tax_2_rate,
            'default_tax_2_name'        => $this->request->getPost('default_tax_2_name'),
            'tax_included'              => $this->request->getPost('tax_included') != null,
            'use_destination_based_tax' => $this->request->getPost('use_destination_based_tax') != null,
            'default_tax_code'          => $this->request->getPost('default_tax_code'),
            'default_tax_category'      => $this->request->getPost('default_tax_category'),
            'default_tax_jurisdiction'  => $this->request->getPost('default_tax_jurisdiction'),
            'tax_id'                    => $this->request->getPost('tax_id', FILTER_SANITIZE_NUMBER_INT)
        ];

        $success = $this->appconfig->batch_save($batch_save_data);

        $message = lang('Config.saved_' . ($success ? '' : 'un') . 'successfully');

        return $this->response->setJSON(['success' => $success, 'message' => $message]);
    }

    /**
     * Saves customer rewards configuration. Used in app/Views/configs/reward_config.php
     *
      * @throws ReflectionException
      * @return ResponseInterface
      * @noinspection PhpUnused
      */
    public function postSaveRewards(): ResponseInterface
    {
        $defaultPackage = (int) $this->request->getPost('loyalty_default_package', FILTER_SANITIZE_NUMBER_INT);
        $loyaltyRules = $this->postedLoyaltyRules();
        if ($loyaltyRules === null) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Config.loyalty_rules_invalid')]);
        }
        if (!empty($loyaltyRules['loyalty_redeem_code']) && empty($this->config['loyalty_redeem_code']) && !RedeemCode::canSend($this->config)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Config.loyalty_redeem_code_setup')]);
        }
        $tierSpend = $this->postedTierSpend($defaultPackage, !empty($loyaltyRules['loyalty_tiers']));
        if ($tierSpend === null) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Config.loyalty_tiers_invalid')]);
        }

        $this->db->transStart();

        $customer_reward_enable = $this->request->getPost('customer_reward_enable') != null;


        $this->appconfig->batch_save(['customer_reward_enable' => $customer_reward_enable] + $loyaltyRules);

        if ($customer_reward_enable) {
            $not_to_delete = [];
            $array_save = [];
            foreach ($this->request->getPost() as $key => $value) {
                if (strstr($key, 'customer_reward') && $key != 'customer_reward_enable') {
                    $customer_reward_id = preg_replace("/.*?_(\d+)$/", "$1", $key);
                    $not_to_delete[] = $customer_reward_id;
                    $array_save[$customer_reward_id]['package_name'] = $value;
                } elseif (str_contains($key, 'reward_points')) {
                    $customer_reward_id = preg_replace("/.*?_(\d+)$/", "$1", $key);
                    $array_save[$customer_reward_id]['points_percent'] = $value;
                }
            }

            if (!empty($array_save)) {
                foreach ($array_save as $key => $value) {
                    // Save or update
                    $package_data = ['package_name' => $value['package_name'], 'points_percent' => $value['points_percent']];
                    if (array_key_exists($key, $tierSpend)) {
                        $package_data['tier_spend'] = $tierSpend[$key];
                    }
                    $isNew = !$this->customer_rewards->exists((int) $key);
                    $this->customer_rewards->save_value($package_data, $key);    // TODO: reflection exception
                    if ($isNew) {
                        // The database chooses the id, which differs from the posted one once a package was deleted.
                        $not_to_delete[] = $this->db->insertID();
                    }
                }
            }

            // All packages not available in post will be deleted now
            $deleted_packages = $this->customer_rewards->get_all()->getResultArray();

            foreach ($deleted_packages as $customer_rewards => $reward_category) {
                if (!in_array($reward_category['package_id'], $not_to_delete)) {
                    $this->customer_rewards->delete($reward_category['package_id']);
                }
            }

            $this->appconfig->save(['loyalty_default_package' => $this->customer_rewards->isActive($defaultPackage) ? $defaultPackage : '']);
        }

        $this->db->transComplete();

        $success = $this->db->transStatus();

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * @return array<int, float|null>|null the spending each posted package needs, null for packages given by hand,
     *                                     or null when the amounts cannot be used
     */
    private function postedTierSpend(int $defaultPackage, bool $tiersEnabled): ?array
    {
        $amounts = [];
        foreach ($this->request->getPost() ?? [] as $key => $value) {
            if (preg_match('/^tier_spend_(\d+)$/D', (string) $key, $match) !== 1) {
                continue;
            }
            $value = trim((string) $value);
            if ($value === '') {
                $amounts[(int) $match[1]] = null;
                continue;
            }
            $amount = parse_decimals($value, 2);
            if (preg_match('/\d/', $value) !== 1 || !is_numeric($amount) || $amount < 0) {
                return null;
            }
            $amounts[(int) $match[1]] = round((float) $amount, 2);
        }

        if (!$tiersEnabled || $this->request->getPost('customer_reward_enable') === null) {
            return $amounts;
        }

        $tiers = array_filter($amounts, static fn (?float $amount): bool => $amount !== null);
        $distinct = count(array_unique(array_map('strval', $tiers))) === count($tiers);
        // New members would otherwise start outside the tiers and never move.
        $defaultIsTier = $defaultPackage === 0 || isset($tiers[$defaultPackage]);

        return count($tiers) > 1 && $distinct && $defaultIsTier ? $amounts : null;
    }

    /**
     * @return array<string, string>|null the earning and redeeming rules, empty when the form did not send them,
     *                                    or null when one is not allowed
     */
    private function postedLoyaltyRules(): ?array
    {
        $earnMode = $this->request->getPost('loyalty_earn_mode');
        if ($earnMode === null) {
            return [];
        }
        if (!in_array($earnMode, LoyaltyRules::EARN_MODES, true)) {
            return null;
        }

        $rules = [
            'loyalty_earn_mode'       => $earnMode,
            'loyalty_redeem_approval' => $this->request->getPost('loyalty_redeem_approval') === null ? '0' : '1',
            'loyalty_redeem_code'     => $this->request->getPost('loyalty_redeem_code') === null ? '0' : '1',
            'loyalty_tiers'           => $this->request->getPost('loyalty_tiers') === null ? '0' : '1',
        ];
        $lowest = [
            'loyalty_spend_per_point'    => 0.01,
            'loyalty_point_value'        => 0.01,
            'loyalty_redeem_min_points'  => 0,
            'loyalty_redeem_max_percent' => 0.01,
        ];
        foreach ($lowest as $key => $least) {
            $value = parse_decimals(trim((string) $this->request->getPost($key)));
            if (!is_numeric($value) || round((float) $value, 2) < $least || ($key === 'loyalty_redeem_max_percent' && $value > 100)) {
                return null;
            }
            $rules[$key] = (string) round((float) $value, 2);
        }

        $months = $this->request->getPost('loyalty_expiry_months');
        if ($months !== null) {
            $months = trim((string) $months);
            if (preg_match('/^\d{1,3}$/D', $months) !== 1 || (int) $months > 120) {
                return null;
            }
            $rules['loyalty_expiry_months'] = (string) (int) $months;
            // The time starts again whenever the change could otherwise take points without notice: expiry turned on or
            // shortened, or rewards turned on after a break.
            $before = empty($this->config['customer_reward_enable']) ? 0 : (int) ($this->config['loyalty_expiry_months'] ?? 0);
            if ((int) $months > 0 && ($before === 0 || (int) $months < $before)) {
                $rules['loyalty_expiry_from'] = date('Y-m-d');
            }
        }

        $from = $this->request->getPost('loyalty_double_from');
        $to = $this->request->getPost('loyalty_double_to');
        if ($from !== null || $to !== null) {
            $from = trim((string) $from);
            $to = trim((string) $to);
            $validation = service('validation');
            if ($from . $to !== '' && (!$validation->check($from, 'required|valid_date[Y-m-d]') || !$validation->check($to, 'required|valid_date[Y-m-d]') || $from > $to)) {
                return null;
            }
            $rules['loyalty_double_from'] = $from;
            $rules['loyalty_double_to'] = $to;
        }

        return $rules;
    }

    /**
     * Saves barcode configuration. Used in app/Views/configs/barcode_config.php
     *
     * @throws ReflectionException
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveBarcode(): ResponseInterface
    {
        $batch_save_data = [
            'barcode_type'              => $this->request->getPost('barcode_type'),
            'barcode_width'             => $this->request->getPost('barcode_width', FILTER_SANITIZE_NUMBER_INT),
            'barcode_height'            => $this->request->getPost('barcode_height', FILTER_SANITIZE_NUMBER_INT),
            'barcode_font'              => $this->request->getPost('barcode_font'),
            'barcode_font_size'         => $this->request->getPost('barcode_font_size', FILTER_SANITIZE_NUMBER_INT),
            'barcode_first_row'         => $this->request->getPost('barcode_first_row'),
            'barcode_second_row'        => $this->request->getPost('barcode_second_row'),
            'barcode_third_row'         => $this->request->getPost('barcode_third_row'),
            'barcode_num_in_row'        => $this->request->getPost('barcode_num_in_row', FILTER_SANITIZE_NUMBER_INT),
            'barcode_page_width'        => $this->request->getPost('barcode_page_width', FILTER_SANITIZE_NUMBER_INT),
            'barcode_page_cellspacing'  => $this->request->getPost('barcode_page_cellspacing', FILTER_SANITIZE_NUMBER_INT),
            'barcode_generate_if_empty' => $this->request->getPost('barcode_generate_if_empty') != null,
            'allow_duplicate_barcodes'  => $this->request->getPost('allow_duplicate_barcodes') != null,
            'barcode_content'           => $this->request->getPost('barcode_content'),
            'barcode_formats'           => json_encode($this->request->getPost('barcode_formats'))
        ];

        $success = $this->appconfig->batch_save($batch_save_data);

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * Saves receipt configuration. Used in app/Views/configs/receipt_config.php.
     *
     * @throws ReflectionException
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveReceipt(): ResponseInterface
    {
        $batch_save_data = [
            'receipt_template'              => Sale_lib::isValidReceiptTemplate($this->request->getPost('receipt_template'))
                ? $this->request->getPost('receipt_template')
                : 'receipt_default',
            'receipt_font_size'             => $this->request->getPost('receipt_font_size', FILTER_SANITIZE_NUMBER_INT),
            'print_delay_autoreturn'        => $this->request->getPost('print_delay_autoreturn', FILTER_SANITIZE_NUMBER_INT),
            'email_receipt_check_behaviour' => $this->request->getPost('email_receipt_check_behaviour'),
            'print_receipt_check_behaviour' => $this->request->getPost('print_receipt_check_behaviour'),
            'hide_cash_change'              => $this->request->getPost('hide_cash_change') != null,
            'receipt_show_company_name'     => $this->request->getPost('receipt_show_company_name') != null,
            'receipt_show_taxes'            => $this->request->getPost('receipt_show_taxes') != null,
            'receipt_show_tax_ind'          => $this->request->getPost('receipt_show_tax_ind') != null,
            'receipt_show_total_discount'   => $this->request->getPost('receipt_show_total_discount') != null,
            'receipt_show_description'      => $this->request->getPost('receipt_show_description') != null,
            'receipt_show_serialnumber'     => $this->request->getPost('receipt_show_serialnumber') != null,
            'print_silently'                => $this->request->getPost('print_silently') != null,
            'print_header'                  => $this->request->getPost('print_header') != null,
            'print_footer'                  => $this->request->getPost('print_footer') != null,
            'print_top_margin'              => $this->request->getPost('print_top_margin', FILTER_SANITIZE_NUMBER_INT),
            'print_left_margin'             => $this->request->getPost('print_left_margin', FILTER_SANITIZE_NUMBER_INT),
            'print_bottom_margin'           => $this->request->getPost('print_bottom_margin', FILTER_SANITIZE_NUMBER_INT),
            'print_right_margin'            => $this->request->getPost('print_right_margin', FILTER_SANITIZE_NUMBER_INT)
        ];

        $success = $this->appconfig->batch_save($batch_save_data);

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * Saves keyboard shortcut bindings.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveShortcuts(): ResponseInterface
    {
        $allowedShortcuts = array_keys($this->sale_lib->getKeyShortcutsOptions());
        $currentShortcuts = $this->sale_lib->getKeyShortcuts();
        $batchSaveData = [];

        foreach ($currentShortcuts as $name => $shortcut) {
            $postedValue = trim((string)$this->request->getPost('key_' . $name));

            if (!in_array($postedValue, $allowedShortcuts, true)) {
                $postedValue = $shortcut['value'];
            }

            $batchSaveData['key_' . $name] = $postedValue;
        }

        $duplicateValues = array_filter(array_count_values($batchSaveData), static fn(int $count): bool => $count > 1);
        if (!empty($duplicateValues)) {
            return $this->response->setJSON([
                'success' => false,
                'message' => lang('Config.shortcuts_duplicate_bindings')
            ]);
        }

        $success = $this->appconfig->batch_save($batchSaveData);

        return $this->response->setJSON([
            'success' => $success,
            'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')
        ]);
    }

    /**
     * Saves invoice configuration. Used in app/Views/configs/invoice_config.php.
     *
     * @throws ReflectionException
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSaveInvoice(): ResponseInterface
    {
        $batch_save_data = [
            'invoice_enable'              => $this->request->getPost('invoice_enable') != null,
            'sales_invoice_format'        => $this->request->getPost('sales_invoice_format'),
            'sales_quote_format'          => $this->request->getPost('sales_quote_format'),
            'recv_invoice_format'         => $this->request->getPost('recv_invoice_format'),
            'invoice_default_comments'    => $this->request->getPost('invoice_default_comments'),
            'invoice_email_message'       => $this->request->getPost('invoice_email_message'),
            'line_sequence'               => $this->request->getPost('line_sequence'),
            'last_used_invoice_number'    => $this->request->getPost('last_used_invoice_number', FILTER_SANITIZE_NUMBER_INT),
            'last_used_quote_number'      => $this->request->getPost('last_used_quote_number', FILTER_SANITIZE_NUMBER_INT),
            'quote_default_comments'      => $this->request->getPost('quote_default_comments'),
            'work_order_enable'           => $this->request->getPost('work_order_enable') != null,
            'work_order_format'           => $this->request->getPost('work_order_format'),
            'last_used_work_order_number' => $this->request->getPost('last_used_work_order_number', FILTER_SANITIZE_NUMBER_INT),
            'invoice_type'                => Sale_lib::isValidInvoiceType($this->request->getPost('invoice_type'))
                ? $this->request->getPost('invoice_type')
                : 'invoice'
        ];

        $success = $this->appconfig->batch_save($batch_save_data);

        if ($success) {
            $settings = config(OSPOS::class)->settings;

            if ($settings['invoice_enable']) {
                $this->sale_lib->set_mode($settings['default_register_mode']);
            } else {
                $this->sale_lib->set_mode('sale');
            }
        }

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * Removes the company logo from the database. Used in app/Views/configs/info_config.php.
     *
     * @return ResponseInterface
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postRemoveLogo(): ResponseInterface
    {
        $success = $this->appconfig->save(['company_logo' => '']);

        return $this->response->setJSON(['success' => $success]);
    }

    /**
     * Yearly themes post a day and month for each end; moving themes post full dates.
     * A yearly row with nothing posted falls back to its usual season.
     *
     * @return array<string, array{enabled: bool, start: string, end: string}>
     */
    private function readSeasonalSchedule(array $posted): array
    {
        $schedule = [];

        foreach (SEASONAL_THEMES as $theme) {
            $row = is_array($posted[$theme] ?? null) ? $posted[$theme] : [];
            $enabled = !empty($row['enabled']);

            if (in_array($theme, SEASONAL_MOVING_THEMES, true)) {
                $schedule[$theme] = [
                    'enabled' => $enabled,
                    'start'   => trim((string) ($row['start'] ?? '')),
                    'end'     => trim((string) ($row['end'] ?? ''))
                ];
                continue;
            }

            [$defaultStart, $defaultEnd] = SEASONAL_YEARLY_DATES[$theme];
            $schedule[$theme] = [
                'enabled' => $enabled,
                'start'   => $this->postedMonthDay($row, 'start') ?? $defaultStart,
                'end'     => $this->postedMonthDay($row, 'end') ?? $defaultEnd
            ];
        }

        return $schedule;
    }

    private function postedMonthDay(array $row, string $end): ?string
    {
        $month = $row["{$end}_month"] ?? '';
        $day = $row["{$end}_day"] ?? '';
        if (!is_string($month) || !is_string($day) || $month === '' || $day === '') {
            return null;
        }

        return ctype_digit($month) && ctype_digit($day) ? sprintf('%02d-%02d', (int) $month, (int) $day) : '';
    }

    private function validateSeasonalSchedule(array $schedule): ?string
    {
        foreach ($schedule as $theme => $entry) {
            $name = lang("Config.seasonal_theme_$theme");

            if (!in_array($theme, SEASONAL_MOVING_THEMES, true)) {
                if (parseSeasonalMonthDay($entry['start']) === null || parseSeasonalMonthDay($entry['end']) === null) {
                    return lang('Config.seasonal_dates_required', ['theme' => $name]);
                }
                continue;
            }

            if ($entry['start'] === '' && $entry['end'] === '') {
                continue;
            }

            $start = parseSeasonalDate($entry['start']);
            $end = parseSeasonalDate($entry['end']);
            if ($start === null || $end === null) {
                return lang('Config.seasonal_dates_required', ['theme' => $name]);
            }

            $latestEnd = (new DateTimeImmutable($start))->modify('+1 year')->format('Y-m-d');
            if ($end < $start || $end > $latestEnd) {
                return lang('Config.seasonal_dates_order', ['theme' => $name]);
            }
        }

        $overlap = seasonalScheduleOverlap($schedule);
        if ($overlap !== null) {
            return lang('Config.seasonal_dates_overlap', [
                'first'  => lang("Config.seasonal_theme_{$overlap[0]}"),
                'second' => lang("Config.seasonal_theme_{$overlap[1]}")
            ]);
        }

        return null;
    }

    /**
     * Validates suggestions column configuration to prevent SQL injection.
     *
     * @param mixed $column The column value from POST
     * @param string $fieldType Either 'first' or 'other' to determine default fallback
     * @return string Validated column name
     */
    private function validateSuggestionsColumn(mixed $column, string $fieldType): string
    {
        if (!is_string($column)) {
            return $fieldType === 'first' ? 'name' : '';
        }

        $allowed = $fieldType === 'first'
            ? Item::ALLOWED_SUGGESTIONS_COLUMNS
            : Item::ALLOWED_SUGGESTIONS_COLUMNS_WITH_EMPTY;

        $fallback = $fieldType === 'first' ? 'name' : '';

        return in_array($column, $allowed, true) ? $column : $fallback;
    }

    public function postSendSecurityCode(): ResponseInterface
    {
        $id = (int) session('person_id');
        if (!$this->employee->isAdmin($id)) {
            return $this->response->setStatusCode(403);
        }
        $security = new TwoFactor();
        $state = $security->state($id);
        $flow = ['id' => $id];
        $sent = $state->email && $security->send($state, $state->email, $flow);
        if ($sent) {
            session()->set('storeSecurityProof', $flow);
        }

        return $this->securityResult($sent, $sent ? 'sent' : ($state->email ? $security->sendFailure : 'sendError'));
    }

    public function postSaveApprovals(): ResponseInterface
    {
        $enabled = $this->request->getPost('approvals_enabled') === null ? '0' : '1';
        // The settings form always posts the return rule; without it only the switch is saved and the rules are kept.
        if ($this->request->getPost('approval_returns') === null) {
            $success = $this->appconfig->batch_save(['approvals_enabled' => $enabled]);

            return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
        }

        $rules = [
            'approval_discount_percent' => 'permit_empty|decimal_locale|nonNegativeDecimal',
            'approval_discount_amount'  => 'permit_empty|decimal_locale|nonNegativeDecimal',
            'approval_return_amount'    => 'permit_empty|decimal_locale|nonNegativeDecimal',
            'approval_returns'          => 'required|in_list[' . implode(',', ManagerApproval::RETURN_OPTIONS) . ']',
        ];
        if (!$this->validate($rules)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Approvals.limit_invalid')]);
        }

        $amount = static function (?string $value): string {
            $parsed = parse_decimals(trim((string) $value) === '' ? '0' : (string) $value);

            return $parsed === false ? '0' : (string) $parsed;
        };
        $percent = $amount($this->request->getPost('approval_discount_percent'));
        if ((float) $percent > 100) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Approvals.limit_invalid')]);
        }
        $success = $this->appconfig->batch_save([
            'approvals_enabled'         => $enabled,
            'approval_discount'         => $this->request->getPost('approval_discount') === null ? '0' : '1',
            'approval_discount_percent' => $percent,
            'approval_discount_amount'  => $amount($this->request->getPost('approval_discount_amount')),
            'approval_returns'          => (string) $this->request->getPost('approval_returns'),
            'approval_return_amount'    => $amount($this->request->getPost('approval_return_amount')),
        ]);

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * Saves the customer display switch, its welcome line and its pictures. Pictures are checked by content,
     * stored under random names in uploads/customer_display and removed from disk when taken off the list.
     *
     * @noinspection PhpUnused
     */
    public function postSaveCustomerDisplay(): ResponseInterface
    {
        $message = trim((string) $this->request->getPost('customer_display_message'));
        if (mb_strlen($message) > CustomerDisplay::MESSAGE_LENGTH) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Config.customer_display_message_too_long', [CustomerDisplay::MESSAGE_LENGTH])]);
        }

        $current = CustomerDisplay::images($this->config);
        $remove  = array_intersect($current, (array) ($this->request->getPost('customer_display_remove') ?? []));
        $kept    = array_values(array_diff($current, $remove));
        $files   = array_values(array_filter(
            $this->request->getFileMultiple('customer_display_images') ?? [],
            static fn ($file): bool => $file->getError() !== UPLOAD_ERR_NO_FILE,
        ));
        if (count($kept) + count($files) > CustomerDisplay::MAX_IMAGES) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Config.customer_display_too_many', [CustomerDisplay::MAX_IMAGES])]);
        }

        $types = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];
        foreach ($files as $file) {
            $type = $file->isValid() ? $file->getMimeType() : '';
            if (!isset($types[$type]) || $file->getSize() > 2 * 1024 * 1024 || @getimagesize($file->getTempName()) === false) {
                return $this->response->setJSON(['success' => false, 'message' => lang('Config.customer_display_image_invalid', [$file->getClientName()])]);
            }
        }

        $directory = dirname(CustomerDisplay::imagePath('x'));
        if ($files !== [] && !is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Config.saved_unsuccessfully')]);
        }

        $added = [];
        foreach ($files as $file) {
            $name = bin2hex(random_bytes(8)) . '.' . $types[$file->getMimeType()];
            $file->move($directory, $name);
            $added[] = $name;
        }

        $images  = array_merge($kept, $added);
        $success = $this->appconfig->batch_save([
            'customer_display_enabled'    => $this->request->getPost('customer_display_enabled') === null ? '0' : '1',
            'customer_display_auto_open'  => $this->request->getPost('customer_display_auto_open') === null ? '0' : '1',
            'customer_display_fullscreen' => $this->request->getPost('customer_display_fullscreen') === null ? '0' : '1',
            'customer_display_member'     => $this->request->getPost('customer_display_member') === null ? '0' : '1',
            'customer_display_message'    => $message,
            'customer_display_images'     => implode(',', $images),
        ]);
        foreach ($success ? $remove : $added as $name) {
            if (CustomerDisplay::isImageName($name) && is_file(CustomerDisplay::imagePath($name))) {
                unlink(CustomerDisplay::imagePath($name));
            }
        }
        if (!$success) {
            $images = $current;
        }

        return $this->response->setJSON([
            'success'     => $success,
            'message'     => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully'),
            'images'      => array_map(static fn (string $name): array => ['name' => $name, 'url' => base_url('uploads/' . CustomerDisplay::IMAGE_DIR . '/' . $name)], $images),
            'removeLabel' => lang('Config.customer_display_remove'),
            'countLabel'  => lang('Config.customer_display_images_count', [count($images), CustomerDisplay::MAX_IMAGES]),
        ]);
    }

    public function postSaveOffline(): ResponseInterface
    {
        $enabled = $this->request->getPost('offline_enabled') === null ? '0' : '1';
        // offline_used stays on, so computers can still send their sales after the feature is turned off.
        $success = $this->appconfig->batch_save(['offline_enabled' => $enabled] + ($enabled === '1' ? ['offline_used' => '1'] : []));

        return $this->response->setJSON(['success' => $success, 'message' => lang('Config.saved_' . ($success ? '' : 'un') . 'successfully')]);
    }

    /**
     * Lets the computer that asks sell offline. It receives its secret here, once.
     *
     * @noinspection PhpUnused
     */
    public function postAddOfflineDevice(): ResponseInterface
    {
        $name = trim((string) $this->request->getPost('name'));

        if ($name === '' || ! OfflinePriceList::enabled($this->config) || (new OfflinePriceList($this->config))->blockedReason() !== null) {
            return $this->response->setJSON(['success' => false]);
        }

        $device = model(OfflineDevice::class)->register($name, (int) $this->employee->get_logged_in_employee_info()->person_id);

        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON([
            'success' => true,
            'device'  => ['id' => $device['device_id'], 'code' => $device['code'], 'token' => $device['token'], 'name' => mb_substr($name, 0, 100)],
        ]);
    }

    /**
     * @noinspection PhpUnused
     */
    public function postRemoveOfflineDevice(): ResponseInterface
    {
        model(OfflineDevice::class)->remove((int) $this->request->getPost('device_id'));

        return $this->response->setJSON(['success' => true, 'message' => lang('Offline.removed')]);
    }

    public function postSaveSecurity(): ResponseInterface
    {
        return $this->changeSecurity(false);
    }

    public function postResetSecurity(): ResponseInterface
    {
        return $this->changeSecurity(true);
    }

    private function changeSecurity(bool $reset): ResponseInterface
    {
        $id = (int) session('person_id');
        if (!$this->employee->isAdmin($id)) {
            return $this->response->setStatusCode(403);
        }
        $security = new TwoFactor();
        $state = $security->state($id);
        $flow = session('storeSecurityProof') ?? [];
        if (($flow['id'] ?? null) !== $id) {
            $flow = [];
        }
        $employee = $this->db->table('employees')->where(['person_id' => $id, 'deleted' => 0])->get()->getRow();
        $password = $this->request->getPost('password');
        $code = $this->request->getPost('code');
        if (!$employee || !Services::throttler()->check('employee-security-' . $id, 10, 300)
            || !is_string($password) || !password_verify($password, $employee->password)
            || ($security->enabled($state) && $security->active() && (!is_string($code) || !$security->verify($state, $flow, trim($code))))) {
            $security->audit($state, 'verification_failed');
            return $this->securityResult(false, 'invalid');
        }
        session()->remove('storeSecurityProof');

        if ($reset) {
            $target = (int) $this->request->getPost('target');
            if ($target <= 0 || $target === $id || !$this->request->getPost('confirmed')
                || !$this->employee->canModifyEmployee($target, $id)
                || !$this->db->table('employees')->where(['person_id' => $target, 'deleted' => 0])->countAllResults()) {
                return $this->securityResult(false, 'invalid');
            }
            $security->update($security->state($target), [
                'prompt' => $this->request->getPost('require') ? 2 : 0, 'secret' => null, 'email' => null, 'recovery' => null, 'last_step' => 0,
            ], 'admin_reset');
            return $this->securityResult(true, 'saved');
        }

        $policy = $this->request->getPost('policy');
        $options = [];
        foreach (['app', 'email', 'prompt'] as $key) {
            $options[$key] = (bool) $this->request->getPost($key);
        }
        // An administrator without a method could be locked out at the next login.
        if (in_array($policy, ['admins', 'everyone'], true) && !$security->enabled($state)) {
            return $this->securityResult(false, 'policyEnroll');
        }
        if (!is_string($policy) || !$security->savePolicy($policy, $options)) {
            return $this->securityResult(false, 'policyError');
        }
        $security->audit($state, 'policy_' . $policy);
        return $this->securityResult(true, 'saved');
    }

    private function securityResult(bool $success, string $message): ResponseInterface
    {
        return $this->response->setJSON(['success' => $success, 'message' => lang('Security2fa.' . $message)]);
    }
}
