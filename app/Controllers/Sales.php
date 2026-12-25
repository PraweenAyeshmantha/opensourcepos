<?php

namespace App\Controllers;

use App\Libraries\Barcode_lib;
use App\Libraries\CustomerDisplay;
use InvalidArgumentException;
use App\Libraries\Email_lib;
use App\Libraries\LoyaltyRules;
use App\Libraries\ManagerApproval;
use App\Libraries\PromotionDiscount;
use App\Libraries\RedeemCode;
use App\Libraries\MobileNumber;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Libraries\Token_lib;
use App\Models\Appconfig;
use App\Models\ApprovalLog;
use App\Models\Customer;
use App\Models\Customer_rewards;
use App\Models\Dinner_table;
use App\Models\Employee;
use App\Models\Giftcard;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_kit;
use App\Models\LoyaltyExpiry;
use App\Models\LoyaltyTransaction;
use App\Models\Promotion;
use App\Models\Sale;
use App\Models\Stock_location;
use App\Models\Tokens\Token_invoice_count;
use App\Models\Tokens\Token_customer;
use App\Models\Tokens\Token_invoice_sequence;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;
use Config\OSPOS;
use ReflectionException;
use stdClass;

class Sales extends Secure_Controller
{
    private const CATALOG_PAGE_SIZE      = 48;
    private const CATALOG_CATEGORY_LIMIT = 100;
    private const CATALOG_PIN_LIMIT      = 48;

    protected $helpers = ['file'];
    private Barcode_lib $barcode_lib;
    private Email_lib $email_lib;
    private Sale_lib $sale_lib;
    private Tax_lib $tax_lib;
    private Token_lib $token_lib;
    private Customer $customer;
    private Customer_rewards $customer_rewards;
    private Dinner_table $dinner_table;
    protected Employee $employee;
    private Item $item;
    private Item_kit $item_kit;
    private Sale $sale;
    private Stock_location $stock_location;
    private array $config;
    private ?array $pendingApproval = null;
    private ?string $redeemNote = null;

    public function __construct()
    {
        parent::__construct('sales');

        $this->session = session();
        $this->barcode_lib = new Barcode_lib();
        $this->email_lib = new Email_lib();
        $this->sale_lib = new Sale_lib();
        $this->tax_lib = new Tax_lib();
        $this->token_lib = new Token_lib();
        $this->config = config(OSPOS::class)->settings;

        $this->customer = model(Customer::class);
        $this->sale = model(Sale::class);
        $this->item = model(Item::class);
        $this->item_kit = model(Item_kit::class);
        $this->stock_location = model(Stock_location::class);
        $this->customer_rewards = model(Customer_rewards::class);
        $this->dinner_table = model(Dinner_table::class);
        $this->employee = model(Employee::class);

        model(LoyaltyExpiry::class)->runDaily();
    }

    public function getIndex(): ResponseInterface|string
    {
        $this->session->set('allow_temp_items', 1);
        return $this->reload();
    }

    /**
     * The customer-facing screen, opened in its own window from the register's top bar.
     *
     * @noinspection PhpUnused
     */
    public function getCustomerDisplay(): string
    {
        if (!CustomerDisplay::enabled($this->config)) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('sales/customer_display', [
            'config'  => $this->config,
            'images'  => CustomerDisplay::images($this->config),
            'message' => CustomerDisplay::message($this->config),
        ]);
    }

    /**
     * What the customer display shows now. The display asks again whenever the register says the sale changed.
     *
     * @noinspection PhpUnused
     */
    public function getCustomerDisplayState(): ResponseInterface
    {
        if (!CustomerDisplay::enabled($this->config)) {
            return $this->response->setStatusCode(404)->setJSON(['phase' => 'off']);
        }

        $state = $this->customerDisplay()->state();
        // Only read here: let the register's next request have the session straight away.
        $this->session->close();

        return $this->response->setJSON($state);
    }

    private function customerDisplay(): CustomerDisplay
    {
        return new CustomerDisplay($this->config, $this->session, $this->sale_lib, $this->tax_lib);
    }

    private function rememberForCustomerDisplay(array $data): void
    {
        if (CustomerDisplay::enabled($this->config)) {
            $this->customerDisplay()->rememberCompleted((int) $data['sale_id_num'], (string) $data['total'], (string) $data['payments_total'], (string) $data['amount_change']);
        }
    }

    /**
     * Load the sale edit modal. Used in app/Views/sales/register.php.
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function getManage(): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        } else {
            $data['table_headers'] = get_sales_manage_table_headers();

            $data['filters'] = [
                'only_cash'         => lang('Sales.cash_filter'),
                'only_due'          => lang('Sales.due_filter'),
                'only_check'        => lang('Sales.check_filter'),
                'only_creditcard'   => lang('Sales.credit_filter'),
                'only_debit'        => lang('Sales.debit'),
                'only_bank_transfer'=> lang('Sales.bank_transfer'),
                'only_wallet'       => lang('Sales.wallet'),
                'only_invoices'     => lang('Sales.invoice_filter'),
                'selected_customer' => lang('Sales.selected_customer')
            ];

            if ($this->sale_lib->get_customer() != -1) {
                $selectedFilters = ['selected_customer'];
                $data['customer_selected'] = true;
            } else {
                $data['customer_selected'] = false;
                $selectedFilters = [];
            }

            // Restore filters from URL query string
            $filters = restoreTableFilters($this->request);
            if (!empty($filters['selected_filters'])) {
                $selectedFilters = array_merge($selectedFilters, $filters['selected_filters']);
            }
            if (isset($filters['start_date'])) {
                $data['start_date'] = $filters['start_date'];
            }
            if (isset($filters['end_date'])) {
                $data['end_date'] = $filters['end_date'];
            }
            $data['selected_filters'] = $selectedFilters;

            return view('sales/manage', $data);
        }
    }

    /**
     * @param int $rowId
     * @return ResponseInterface
     */
    public function getRow(int $rowId): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $saleInfo = $this->sale->get_info($rowId)->getRow();
        $dataRow = getSaleDataRow($saleInfo);

        return $this->response->setJSON($dataRow);
    }

    /**
     * @return ResponseInterface
     */
    public function getSearch(): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $search = $this->request->getGet('search', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $limit = $this->request->getGet('limit', FILTER_SANITIZE_NUMBER_INT);
        $offset = $this->request->getGet('offset', FILTER_SANITIZE_NUMBER_INT);
        $sort = $this->sanitizeSortColumn(salesHeaders(), $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS), 'sale_id');
        $order = $this->request->getGet('order', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $filters = [
            'sale_type'         => 'all',
            'location_id'       => 'all',
            'start_date'        => $this->request->getGet('start_date', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'end_date'          => $this->request->getGet('end_date', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'only_cash'         => false,
            'only_due'          => false,
            'only_check'        => false,
            'selected_customer' => false,
            'only_creditcard'   => false,
            'only_debit'        => false,
            'only_bank_transfer'=> false,
            'only_wallet'       => false,
            'only_invoices'     => $this->config['invoice_enable'] && $this->request->getGet('only_invoices', FILTER_SANITIZE_NUMBER_INT),
            'is_valid_receipt'  => $this->sale->isValidReceipt($search)
        ];

        // Check if any filter is set in the multiselect dropdown
        $requestFilters = array_fill_keys($this->request->getGet('filters', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?? [], true);
        $filters = array_merge($filters, $requestFilters);

        $sales = $this->sale->search($search, $filters, $limit, $offset, $sort, $order);
        $totalRows = $this->sale->get_found_rows($search, $filters);
        $payments = $this->sale->getPaymentsSummary($search, $filters);
        $paymentSummary = getSalesManagePaymentsSummary($payments);

        $dataRows = [];
        foreach ($sales->getResult() as $sale) {
            $dataRows[] = getSaleDataRow($sale);
        }

        if ($totalRows > 0) {
            $dataRows[] = getSaleDataLastRow($sales);
        }

        return $this->response->setJSON(['total' => $totalRows, 'rows' => $dataRows, 'payment_summary' => $paymentSummary]);
    }

    /**
     * Gets search suggestions for an item or item kit. Used in app/Views/sales/register.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getItemSearch(): ResponseInterface
    {
        $suggestions = [];
        $receipt = $search = (string) $this->request->getGet('term');

        if ($this->sale_lib->get_mode() == 'return' && $this->sale->isValidReceipt($receipt)) {
            // If a valid receipt or invoice was found the search term will be replaced with a receipt number (POS #)
            $suggestions[] = $receipt;
        }
        $this->session->close();
        $suggestions = array_merge($suggestions, $this->item->get_search_suggestions($search, ['search_custom' => false, 'is_deleted' => false], true, PHP_INT_MAX, true));
        $suggestions = array_merge($suggestions, $this->item_kit->get_search_suggestions($search, PHP_INT_MAX, true));

        if ($search !== '') {
            $lowerSearch = mb_strtolower($search);
            $ranked = array_map(static function ($suggestion) use ($search, $lowerSearch): array {
                $label = is_array($suggestion) ? $suggestion['label'] : $suggestion;
                $fields = is_array($suggestion) ? ($suggestion['matches'] ?? [$suggestion['match']]) : [$suggestion];
                $best = [3, PHP_INT_MAX];
                foreach ($fields as $field) {
                    $position = mb_stripos($field, $search);
                    $candidate = [mb_strtolower($field) === $lowerSearch ? 0 : ($position === 0 ? 1 : ($position === false ? 3 : 2)), $position === false ? PHP_INT_MAX : $position];
                    $best = min($best, $candidate);
                }

                return ['suggestion' => $suggestion, 'rank' => [...$best, mb_strtolower($label)]];
            }, $suggestions);
            usort($ranked, static fn (array $left, array $right): int => $left['rank'] <=> $right['rank']);
            $suggestions = array_column($ranked, 'suggestion');
        }
        $uniqueSuggestions = [];
        foreach ($suggestions as $suggestion) {
            $key = is_array($suggestion) ? (string) $suggestion['value'] : $suggestion;
            if (!isset($uniqueSuggestions[$key])) {
                if (is_array($suggestion)) {
                    unset($suggestion['match'], $suggestion['matches']);
                }
                $uniqueSuggestions[$key] = $suggestion;
            }
        }
        $suggestions = array_slice(array_values($uniqueSuggestions), 0, 25);

        return $this->response->setJSON($suggestions);
    }

    /**
     * @return ResponseInterface
     */
    public function suggest_search(): ResponseInterface
    {
        $search = $this->request->getPost('term') != ''
            ? $this->request->getPost('term')
            : null;

        $suggestions = $this->sale->get_search_suggestions($search);

        return $this->response->setJSON($suggestions);
    }

    /**
     * Set a given customer. Used in app/Views/sales/register.php.
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postSelectCustomer(): ResponseInterface|string
    {
        $customerId = (int) $this->request->getPost('customer', FILTER_SANITIZE_NUMBER_INT);
        if ($this->customer->exists($customerId)) {
            $this->useCustomer($customerId);
        }

        return $this->reload();
    }

    /**
     * Puts the member with a mobile number on the sale. An unknown number is reported back first, so the
     * cashier can confirm it before it is enrolled.
     *
     * @noinspection PhpUnused
     */
    public function postSelectMember(): ResponseInterface|string
    {
        $mobile = MobileNumber::normalize((string) $this->request->getPost('mobile'));

        if ($mobile === null) {
            return $this->reload(['error' => lang('Sales.pos_member_invalid')]);
        }

        $rewardsEnabled = ! empty($this->config['customer_reward_enable']);
        $customerId     = $this->customer->findByMobile($mobile);

        if ($customerId === null) {
            if (! $rewardsEnabled) {
                return $this->reload(['error' => lang('Sales.pos_member_unknown', [MobileNumber::toLocal($mobile)])]);
            }

            if ($this->request->getPost('enroll') !== '1') {
                return $this->response->setJSON(['unknown_mobile' => MobileNumber::toLocal($mobile)]);
            }

            $employeeId = (int) $this->employee->get_logged_in_employee_info()->person_id;
            $customerId = $this->customer->enroll($mobile, (string) $this->request->getPost('name'), $employeeId);

            if ($customerId === null) {
                return $this->reload(['error' => lang('Sales.transaction_failed')]);
            }
        } else {
            $this->customer->joinDefaultPackage($customerId);
        }

        $this->useCustomer($customerId);

        return $this->reload($rewardsEnabled && $this->customer->get_info($customerId)->package_id === null
            ? ['warning' => lang('Sales.pos_member_no_package')]
            : []);
    }

    private function useCustomer(int $customerId): void
    {
        // Points already put on the bill belong to the previous customer.
        if ($this->sale_lib->get_customer() !== $customerId) {
            $this->sale_lib->clear_rewards_remainder();
            $this->sale_lib->delete_payment(lang('Sales.rewards'));
        }

        $this->sale_lib->set_customer($customerId);
        $customer = $this->customer->get_info($customerId);

        // Apply customer default discount to items that have 0 discount
        if ($customer->discount != '') {
            $this->sale_lib->apply_customer_discount($customer->discount, $customer->discount_type);
        }
    }

    /**
     * Changes the sale mode in the register to carry out different types of sales
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postChangeMode(): ResponseInterface|string
    {
        $mode = $this->request->getPost('mode', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $this->sale_lib->set_mode($mode);

        if ($mode == 'sale') {
            $this->sale_lib->set_sale_type(SALE_TYPE_POS);
        } elseif ($mode == 'sale_quote') {
            $this->sale_lib->set_sale_type(SALE_TYPE_QUOTE);
        } elseif ($mode == 'sale_work_order') {
            $this->sale_lib->set_sale_type(SALE_TYPE_WORK_ORDER);
        } elseif ($mode == 'sale_invoice') {
            $this->sale_lib->set_sale_type(SALE_TYPE_INVOICE);
        } else {
            $this->sale_lib->set_sale_type(SALE_TYPE_RETURN);
        }

        if ($this->config['dinner_table_enable']) {
            $occupied_dinner_table = $this->request->getPost('dinner_table', FILTER_SANITIZE_NUMBER_INT);
            $released_dinner_table = $this->sale_lib->get_dinner_table();
            $occupied = $this->dinner_table->is_occupied($released_dinner_table);

            if ($occupied && ($occupied_dinner_table != $released_dinner_table)) {
                $this->dinner_table->swap_tables($released_dinner_table, $occupied_dinner_table);
            }

            $this->sale_lib->set_dinner_table($occupied_dinner_table);
        }

        $stock_location = $this->request->getPost('stock_location', FILTER_SANITIZE_NUMBER_INT);

        if (!$stock_location || $stock_location == $this->sale_lib->get_sale_location()) {
            // TODO: The code below was removed in 2017 by @steveireland. We either need to reinstate some of it or remove this entire if block but we can't leave an empty if block
            //            $dinner_table = $this->request->getPost('dinner_table');
            //            $this->sale_lib->set_dinner_table($dinner_table);
        } elseif ($this->stock_location->is_allowed_location($stock_location, 'sales')) {
            $this->sale_lib->set_sale_location($stock_location);
        }

        $this->sale_lib->empty_payments();

        return $this->reload();
    }

    /**
     * @param int $sale_type
     * @return ResponseInterface|string
     */
    public function change_register_mode(int $sale_type): ResponseInterface|string
    {
        $mode = match ($sale_type) {
            SALE_TYPE_QUOTE => 'sale_quote',
            SALE_TYPE_WORK_ORDER => 'sale_work_order',
            SALE_TYPE_INVOICE => 'sale_invoice',
            SALE_TYPE_RETURN => 'return',
            default => 'sale' // SALE_TYPE_POS
        };

        $this->sale_lib->set_mode($mode);
        return $this->reload();
    }


    /**
     * Sets the sales comment. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetComment(): ResponseInterface
    {
        $this->sale_lib->set_comment($this->request->getPost('comment', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the invoice number. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetInvoiceNumber(): ResponseInterface|string
    {
        $this->sale_lib->set_invoice_number($this->request->getPost('sales_invoice_number', FILTER_SANITIZE_NUMBER_INT));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * @return ResponseInterface
     */
    public function postSetPaymentType(): ResponseInterface|string    // TODO: This function does not appear to be called anywhere in the code.
    {
        $this->sale_lib->set_payment_type($this->request->getPost('selected_payment_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        return $this->reload();
    }

    /**
     * Sets PrintAfterSale flag. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postSetPrintAfterSale(): ResponseInterface
    {
        $this->sale_lib->set_print_after_sale($this->request->getPost('sales_print_after_sale') != 'false');
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the flag to include prices in the work order. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetPriceWorkOrders(): ResponseInterface
    {
        $price_work_orders = parse_decimals($this->request->getPost('price_work_orders'));
        $this->sale_lib->set_price_work_orders($price_work_orders);
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Sets the flag to email receipt to the customer. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postSetEmailReceipt(): ResponseInterface
    {
        $this->sale_lib->set_email_receipt($this->request->getPost('email_receipt', FILTER_SANITIZE_FULL_SPECIAL_CHARS));
        return $this->response->setJSON(['success' => true]);
    }

    /**
     * Add a payment to the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postAddPayment(): ResponseInterface|string
    {
        $data = [];
        $giftcard = model(Giftcard::class);
        $paymentType = $this->request->getPost('payment_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if (!is_string($paymentType) || $paymentType === '') {
            $data['error'] = lang('Sales.must_enter_numeric');

            return $this->reload($data);
        }

        if (
            $paymentType !== lang('Sales.giftcard')
            && $paymentType !== lang('Sales.rewards')
            && (str_contains($paymentType, lang('Sales.giftcard')) || str_contains($paymentType, lang('Sales.rewards')))
        ) {
            $data['error'] = lang('Sales.must_enter_numeric');

            return $this->reload($data);
        }

        $isReturnMode = $this->sale_lib->get_mode() === 'return';
        $amountTenderedRule = $isReturnMode ? 'trim|required|decimal_locale' : 'trim|required|decimal_locale|nonNegativeDecimal';

        if ($paymentType === lang('Sales.giftcard')) {
            $rules    = ['amount_tendered' => 'trim|required|integer'];
            $messages = ['amount_tendered' => lang('Sales.must_enter_numeric_giftcard')];
        } elseif (in_array($paymentType, get_reference_code_payment_types())) {
            $min      = (int)($this->config['payment_reference_code_min'] ?? 3);
            $max      = (int)($this->config['payment_reference_code_max'] ?? 20);
            $rules    = [
                'amount_tendered' => $amountTenderedRule,
                'reference_code'  => "trim|required|alpha_numeric|min_length[$min]|max_length[$max]",
            ];
            $messages = [
                'amount_tendered' => [
                    'required'           => lang('Sales.must_enter_numeric'),
                    'decimal_locale'     => lang('Sales.must_enter_numeric'),
                    'nonNegativeDecimal' => lang('Sales.negative_amount_tendered'),
                ],
                'reference_code'  => [
                    'required'      => lang('Sales.must_enter_reference_code'),
                    'alpha_numeric' => lang('Sales.reference_code_invalid_characters'),
                    'min_length'    => lang('Sales.reference_code_length_error'),
                    'max_length'    => lang('Sales.reference_code_length_error'),
                ],
            ];
        } else {
            $rules    = ['amount_tendered' => $amountTenderedRule];
            $messages = [
                'amount_tendered' => [
                    'required'           => lang('Sales.must_enter_numeric'),
                    'decimal_locale'     => lang('Sales.must_enter_numeric'),
                    'nonNegativeDecimal' => lang('Sales.negative_amount_tendered'),
                ],
            ];
        }

        if (!$this->validate($rules, $messages)) {
            $errors = $this->validator->getErrors();
            $data['error'] = $errors ? reset($errors) : lang('Sales.must_enter_numeric');
        } else {
            if ($paymentType === lang('Sales.giftcard')) {
                // For giftcard payments, the register input amount_tendered becomes the giftcard number
                $amountTendered = parse_decimals($this->request->getPost('amount_tendered'));
                $giftcardNumber = $amountTendered;

                $payments = $this->sale_lib->getPayments();
                $paymentType = $paymentType . ':' . $giftcardNumber;
                $currentPaymentsWithGiftcard = isset($payments[$paymentType]) ? $payments[$paymentType]['payment_amount'] : 0;
                $currentGiftcardValue = $giftcard->get_giftcard_value($giftcardNumber);
                $currentGiftcardCustomer = $giftcard->get_giftcard_customer($giftcardNumber);
                $customerId = $this->sale_lib->get_customer();

                if (isset($currentGiftcardCustomer) && $currentGiftcardCustomer != $customerId && $currentGiftcardCustomer != null) {
                    $data['error'] = lang('Giftcards.cannot_use', [$giftcardNumber]);
                } elseif (($currentGiftcardValue - $currentPaymentsWithGiftcard) <= 0 && $this->sale_lib->get_mode() === 'sale') {
                    $data['error'] = lang('Giftcards.remaining_balance', [$giftcardNumber, $currentGiftcardValue]);
                } else {
                    $newGiftcardValue = $giftcard->get_giftcard_value($giftcardNumber) - $this->sale_lib->get_amount_due();
                    $newGiftcardValue = max($newGiftcardValue, 0);
                    $this->sale_lib->set_giftcard_remainder($newGiftcardValue);
                    $newGiftcardValue = to_currency($newGiftcardValue);
                    $data['warning'] = lang('Giftcards.remaining_balance', [$giftcardNumber, $newGiftcardValue]);
                    $amountTendered = min($this->sale_lib->get_amount_due(), $giftcard->get_giftcard_value($giftcardNumber));

                    $this->sale_lib->addPayment($paymentType, $amountTendered);
                }
            } elseif ($paymentType === lang('Sales.rewards')) {
                $customerId = $this->sale_lib->get_customer();
                $packageId = $this->customer->get_info($customerId)->package_id;
                if (!empty($packageId)) {
                    $points = (float) $this->customer->get_info($customerId)->points;
                    $data = $this->addRewardsPayment($points, (float) parse_decimals($this->request->getPost('amount_tendered')));
                }
            } elseif ($paymentType === lang('Sales.cash')) {
                $amountDue = $this->sale_lib->get_total();
                $salesTotal = $this->sale_lib->get_total(false);
                $amountTendered = parse_decimals($this->request->getPost('amount_tendered'));
                $this->sale_lib->addPayment($paymentType, $amountTendered);
                $cashAdjustmentAmount = $amountDue - $salesTotal;
                if ($cashAdjustmentAmount <> 0) {
                    $this->session->set('cash_mode', CASH_MODE_TRUE);
                    $this->sale_lib->addPayment(lang('Sales.cash_adjustment'), $cashAdjustmentAmount, null, CASH_ADJUSTMENT_TRUE);
                }
            } else {
                $amountTendered = parse_decimals($this->request->getPost('amount_tendered'));
                $referenceCode = $this->request->getPost('reference_code');
                $this->sale_lib->addPayment($paymentType, $amountTendered, $referenceCode);
            }
        }

        return $this->reload($data);
    }

    /**
     * Pays with points: the amount typed, or as much as the shop's rules, the balance and the bill allow.
     *
     * @return array<string, string> the message for the register
     */
    private function addRewardsPayment(float $points, float $amount): array
    {
        $paymentType = lang('Sales.rewards');
        $rules = new LoyaltyRules($this->config);
        $due = $this->sale_lib->get_amount_due();
        $paid = $this->rewardsPaid();
        $available = $this->redeemableRewards($points);

        if ((float) $due > 0) {
            $total = (float) $this->sale_lib->get_total(false);
            $allowed = $amount > 0 ? min($available, $amount) : $available;
            if ($available <= 0 && $rules->valueOf($points) - $paid <= 0) {
                return ['error' => lang('Sales.rewards_remaining_balance') . to_currency((string) $rules->valueOf($points))];
            }
            if ($available <= 0 && $paid > 0) {
                return ['error' => lang('Sales.rewards_limit', [to_currency((string) $rules->redeemLimit($total))])];
            }
            if ($available <= 0 || !$rules->meetsMinimum($paid + $allowed)) {
                $most = min($points, $rules->pointsFor($rules->redeemLimit($total)));

                return ['error' => lang('Sales.rewards_minimum', [$rules->minPoints(), $most])];
            }
            $available = $allowed;
        }

        // The untouched amount due keeps the decimals that decide whether the sale is paid.
        $this->sale_lib->addPayment($paymentType, $available === (float) $due ? $due : (string) $available);
        $remaining = $rules->valueOf(max(0, $points - $rules->pointsFor($paid + $available)));
        $this->sale_lib->set_rewards_remainder((string) $remaining);

        return ['warning' => lang('Sales.rewards_remaining_balance') . to_currency((string) $remaining)];
    }

    private function rewardsPaid(): float
    {
        return (float) ($this->sale_lib->getPayments()[lang('Sales.rewards')]['payment_amount'] ?? 0);
    }

    /**
     * What points can still pay on the current sale. A refund can be given in points in full.
     */
    private function redeemableRewards(float $points): float
    {
        $due = (float) $this->sale_lib->get_amount_due();

        return $due <= 0 ? $due : (new LoyaltyRules($this->config))
            ->redeemable($points, (float) $this->sale_lib->get_total(false), $due, $this->rewardsPaid());
    }

    /**
     * The cart can change after points are added, so the rules are checked again when the sale is completed.
     */
    private function rewardsPaymentError(): ?string
    {
        $paid = $this->rewardsPaid();
        if ($paid <= 0) {
            return null;
        }
        $rules = new LoyaltyRules($this->config);
        $limit = $rules->redeemLimit((float) $this->sale_lib->get_total(false));
        if (round($paid - $limit, totals_decimals()) > 0) {
            return lang('Sales.rewards_limit', [to_currency((string) $limit)]);
        }

        return $rules->meetsMinimum($paid) ? null : lang('Sales.rewards_minimum', [$rules->minPoints(), $rules->pointsFor($limit)]);
    }

    /**
     * Multiple Payments. Used in app/Views/sales/register.php
     *
     * @param string $payment_id
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getDeletePayment(string $payment_id): ResponseInterface|string
    {
        helper('url');

        $this->sale_lib->delete_payment(base64url_decode($payment_id));

        return $this->reload();
    }

    /**
     * Add an item to the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postApplyBillDiscount(): ResponseInterface|string
    {
        $raw = (string) $this->request->getPost('bill_discount_value');
        $type = (string) $this->request->getPost('bill_discount_type');
        $block = $this->sale_lib->getBillDiscountBlock();
        if ($block !== null) {
            return $this->reload(['error' => lang($block)]);
        }
        if (!$this->validate(['bill_discount_value' => 'trim|required|decimal_locale|nonNegativeDecimal'])) {
            return $this->reload(['error' => lang('Sales.bill_discount_invalid')]);
        }
        $value = parse_decimals($raw, 4);
        if ($value === false || !is_numeric($value)) {
            return $this->reload(['error' => lang('Sales.bill_discount_invalid')]);
        }
        try {
            $this->sale_lib->applyBillDiscount($type, number_format((float) $value, 4, '.', ''));
        } catch (InvalidArgumentException $exception) {
            return $this->reload(['error' => lang('Sales.bill_discount_invalid')]);
        }
        return $this->reload();
    }

    public function getItemMatches(): ResponseInterface
    {
        return $this->response->setJSON($this->findItemMatches(
            trim((string) $this->request->getGet('term')),
            (string) $this->request->getGet('item_id')
        ));
    }

    public function getCatalog(): ResponseInterface
    {
        $category = trim((string) $this->request->getGet('category'));
        $term     = trim((string) $this->request->getGet('term'));
        $kits     = $this->request->getGet('kits') === '1';
        $offset   = max(0, (int) $this->request->getGet('offset'));
        $location = (int) $this->sale_lib->get_sale_location();
        $this->session->close();

        $db       = db_connect();
        $saleable = static fn () => $db->table('items')->where('items.deleted', 0)->whereIn('items.item_type', [ITEM, ITEM_AMOUNT_ENTRY]);
        $entries  = [];
        $pins     = $this->catalogPins((string) ($this->config['pos_pinned_items'] ?? ''));

        if ($kits) {
            $builder = $db->table('item_kits')->select('item_kit_id, name');
            if ($term !== '') {
                $builder->like('name', $term);
                $this->orderCatalogByRelevance($builder, $db, $term, 'name');
            } else {
                $this->orderCatalogByPins($builder, $db, 'item_kit_id', $pins, 'KIT ');
            }
            $rows = $builder->orderBy('name')->orderBy('item_kit_id')->limit(self::CATALOG_PAGE_SIZE + 1, $offset)->get()->getResult();

            foreach (array_slice($rows, 0, self::CATALOG_PAGE_SIZE) as $row) {
                $value     = 'KIT ' . $row->item_kit_id;
                $entries[] = ['value' => $value, 'name' => $row->name, 'price' => '', 'stock' => null, 'low' => false, 'pinned' => in_array($value, $pins, true)];
            }
        } else {
            $builder = $saleable()
                ->select('items.item_id, items.name, items.pack_name, items.unit_price, items.stock_type, items.reorder_level, item_quantities.quantity')
                ->join('item_quantities', 'item_quantities.item_id = items.item_id AND item_quantities.location_id = ' . $location, 'left');
            if ($category !== '') {
                $builder->where('items.category', $category);
            }
            if ($term !== '') {
                $builder->groupStart()->like('items.name', $term)->orLike('items.item_number', $term)->groupEnd();
                $this->orderCatalogByRelevance($builder, $db, $term, 'items.name', 'items.item_number');
            } else {
                $this->orderCatalogByPins($builder, $db, 'items.item_id', $pins, '');
            }
            $rows = $builder->orderBy('items.name')->orderBy('items.item_id')->limit(self::CATALOG_PAGE_SIZE + 1, $offset)->get()->getResult();

            foreach (array_slice($rows, 0, self::CATALOG_PAGE_SIZE) as $row) {
                $tracksStock = (int) $row->stock_type === HAS_STOCK;
                $quantity    = (float) ($row->quantity ?? 0);
                $entries[]   = [
                    'value'  => (string) $row->item_id,
                    'name'   => $row->name . (! empty($this->config['multi_pack_enabled']) ? NAME_SEPARATOR . $row->pack_name : ''),
                    'price'  => to_currency($row->unit_price),
                    'stock'  => $tracksStock ? to_quantity_decimals($quantity) : null,
                    'low'    => $tracksStock && $quantity <= (float) $row->reorder_level,
                    'pinned' => in_array((string) $row->item_id, $pins, true),
                ];
            }
        }

        $catalog = ['items' => $entries, 'more' => count($rows) > self::CATALOG_PAGE_SIZE];
        if ($offset === 0) {
            $catalog['categories'] = array_column(
                $saleable()->distinct()->select('items.category')->where('items.category !=', '')
                    ->orderBy('items.category')->limit(self::CATALOG_CATEGORY_LIMIT)->get()->getResultArray(),
                'category',
            );
            $catalog['hasKits'] = $db->table('item_kits')->countAllResults() > 0;
        }

        return $this->response->setJSON($catalog);
    }

    /**
     * Pins an item or kit to the top of the touch register's product grid, or unpins it. Pins are shared by
     * every till of the store and kept in the app_config key pos_pinned_items, oldest pin first.
     */
    public function postPinCatalogItem(): ResponseInterface
    {
        $value  = trim((string) $this->request->getPost('item'));
        $pinned = $this->request->getPost('pinned') === '1';

        if (preg_match('/^(?:KIT )?[1-9]\d*$/', $value) !== 1 || ($pinned && ! $this->isSaleableCatalogValue($value))) {
            return $this->response->setJSON(['success' => false]);
        }

        $appconfig = model(Appconfig::class);
        $pins      = array_values(array_diff($this->catalogPins($appconfig->get_value('pos_pinned_items')), [$value]));

        if ($pinned) {
            if (count($pins) >= self::CATALOG_PIN_LIMIT) {
                return $this->response->setJSON(['success' => false]);
            }
            $pins[] = $value;
        }

        $saved = $appconfig->save(['pos_pinned_items' => json_encode($pins, JSON_THROW_ON_ERROR)]);

        return $this->response->setJSON(['success' => $saved, 'pinned' => $pinned]);
    }

    /**
     * @return list<string> Catalog values ("12" for an item, "KIT 3" for a kit)
     */
    private function catalogPins(string $stored): array
    {
        $pins = json_decode($stored, true);
        if (! is_array($pins)) {
            return [];
        }

        return array_values(array_unique(array_filter($pins, static fn ($pin): bool => is_string($pin) && preg_match('/^(?:KIT )?[1-9]\d*$/', $pin) === 1)));
    }

    private function isSaleableCatalogValue(string $value): bool
    {
        $db = db_connect();

        if (str_starts_with($value, 'KIT ')) {
            return $db->table('item_kits')->where('item_kit_id', (int) substr($value, 4))->countAllResults() === 1;
        }

        return $db->table('items')->where('item_id', (int) $value)->where('deleted', 0)
            ->whereIn('item_type', [ITEM, ITEM_AMOUNT_ENTRY])->countAllResults() === 1;
    }

    /**
     * Search results rank exact name or item number matches first, then names starting with the term, names
     * with a word starting with it, item numbers starting with it, and finally any other match.
     */
    private function orderCatalogByRelevance(BaseBuilder $builder, BaseConnection $db, string $term, string $nameColumn, ?string $numberColumn = null): void
    {
        $name    = $db->protectIdentifiers($nameColumn);
        $exact   = $db->escape($term);
        $prefix  = $db->escape($db->escapeLikeString($term) . '%');
        $word    = $db->escape('% ' . $db->escapeLikeString($term) . '%');
        $number  = $numberColumn === null ? null : $db->protectIdentifiers($numberColumn);
        $ranking = "CASE WHEN {$name} = {$exact}" . ($number === null ? '' : " OR {$number} = {$exact}") . ' THEN 0'
            . " WHEN {$name} LIKE {$prefix} ESCAPE '!' THEN 1"
            . " WHEN {$name} LIKE {$word} ESCAPE '!' THEN 2"
            . ($number === null ? '' : " WHEN {$number} LIKE {$prefix} ESCAPE '!' THEN 3")
            . ' ELSE 4 END';

        $builder->orderBy($ranking, '', false);
    }

    private function orderCatalogByPins(BaseBuilder $builder, BaseConnection $db, string $idColumn, array $pins, string $prefix): void
    {
        $ids = [];

        foreach ($pins as $pin) {
            if ($prefix === '' ? ctype_digit($pin) : str_starts_with($pin, $prefix)) {
                $ids[] = (int) substr($pin, strlen($prefix));
            }
        }

        if ($ids === []) {
            return;
        }

        $cases = '';

        foreach ($ids as $position => $id) {
            $cases .= " WHEN {$id} THEN {$position}";
        }

        $builder->orderBy('CASE ' . $db->protectIdentifiers($idColumn) . $cases . ' ELSE ' . count($ids) . ' END', '', false);
    }

    private function findItemMatches(string $term, string $selectedId): array
    {
        if ($term === '' || ($this->sale_lib->get_mode() === 'return' && $this->sale->isValidReceipt($term))) {
            return [];
        }
        $db = db_connect();
        $base = static function () use ($db) {
            return $db->table('items')->select('item_id, name, pack_name, item_number, unit_price, category')
                ->where('deleted', 0)->whereIn('item_type', [ITEM, ITEM_AMOUNT_ENTRY]);
        };
        $query = $base();
        if ($selectedId !== '') {
            if (!ctype_digit($selectedId) || (int) $selectedId < 1) {
                return [];
            }
            $selected = $base()->where('item_id', (int) $selectedId)->get()->getRow();
            if ($selected === null) {
                return [];
            }
            $query->groupStart()->where('name', $selected->name);
            if ($selected->item_number !== null && $selected->item_number !== '') {
                $query->orWhere('item_number', $selected->item_number);
            }
            $query->groupEnd();
        } else {
            $query->where('item_number', $term);
        }
        $rows = $query->orderBy('name')->orderBy('item_id')->get()->getResult();
        if ($selectedId === '' && count($rows) === 0) {
            $fallback = $base()->groupStart()->like('name', $term)->orLike('item_number', $term)->groupEnd();
            $this->orderCatalogByRelevance($fallback, $db, $term, 'name', 'item_number');
            $rows = $fallback->orderBy('name')->orderBy('item_id')->get()->getResult();
        }
        $location = $this->sale_lib->get_sale_location();
        $stocks = [];
        if ($rows !== []) {
            $stockRows = $db->table('item_quantities')->select('item_id, quantity')
                ->where('location_id', $location)->whereIn('item_id', array_column($rows, 'item_id'))->get()->getResult();
            foreach ($stockRows as $stockRow) {
                $stocks[(int) $stockRow->item_id] = $stockRow->quantity;
            }
        }
        $matches = [];
        foreach ($rows as $row) {
            $matches[] = [
                'id' => (int) $row->item_id,
                'name' => $row->name . (!empty($this->config['multi_pack_enabled']) ? NAME_SEPARATOR . $row->pack_name : ''),
                'barcode' => $row->item_number ?? '',
                'price' => to_currency_no_money($row->unit_price),
                'stock' => to_quantity_decimals($stocks[(int) $row->item_id] ?? 0),
                'category' => (string) ($row->category ?? ''),
            ];
        }
        return $matches;
    }

    private function selectedItem(?string $id = null): ?stdClass
    {
        $id ??= (string) $this->request->getPost('selected_item_id');
        if ($id === '' || !ctype_digit($id) || (int) $id < 1) {
            return null;
        }
        $item = $this->item->get_info((int) $id);
        return (int) $item->item_id === (int) $id && !$item->deleted && in_array((int) $item->item_type, [ITEM, ITEM_AMOUNT_ENTRY], true) ? $item : null;
    }

    public function postItemEditor(): ResponseInterface
    {
        $itemId   = (string) $this->request->getPost('item');
        $quantity = null;
        $price    = null;
        $this->token_lib->parse_barcode($quantity, $price, $itemId);
        $selectedItem = $this->selectedItem();
        if ($selectedItem === null && ($this->item_kit->is_valid_item_kit($itemId) || ($this->sale_lib->get_mode() === 'return' && $this->sale->isValidReceipt($itemId)))) {
            return $this->response->setJSON(['legacy' => true]);
        }
        $item = $selectedItem ?? $this->item->get_info_by_id_or_number($itemId, false);
        if (empty($item)) {
            return $this->response->setJSON(['legacy' => true]);
        }
        $discount     = $this->config['default_sales_discount'];
        $discountType = $this->config['default_sales_discount_type'];
        $customerId   = $this->sale_lib->get_customer();
        if ($customerId !== NEW_ENTRY) {
            $customer = $this->customer->get_info($customerId);
            if ($customer->discount != '') {
                $discount     = $customer->discount;
                $discountType = $customer->discount_type;
            }
        }

        if ($this->sale_lib->get_mode() !== 'return') {
            $promotionPercent = model(Promotion::class)->findPercent((int) $item->item_id, (string) $item->category, date('Y-m-d'));
            if ($promotionPercent !== null) {
                $chosen = PromotionDiscount::choose((string) ($price ?? $item->unit_price), (string) $discount, (int) $discountType, $promotionPercent);
                $discount = $chosen['value'];
                $discountType = $chosen['type'];
            }
        }

        return $this->response->setJSON([
            'name'         => $item->name . (!empty($this->config['multi_pack_enabled']) ? NAME_SEPARATOR . $item->pack_name : ''),
            'price'        => to_currency_no_money($price ?? $item->unit_price),
            'quantity'     => to_quantity_decimals($this->sale_lib->get_mode() === 'return' ? -$quantity : $quantity),
            'discount'     => $discountType ? to_currency_no_money($discount) : to_decimals($discount),
            'discountType' => (int) $discountType,
            'serialized'   => (bool) $item->is_serialized,
        ]);
    }

    public function postAdd(): ResponseInterface|string
    {
        $matchedId = null;
        if ($this->request->isAJAX() && $this->request->getPost('match_and_add') === '1') {
            $term = trim((string) $this->request->getPost('item'));
            $suggestion = (string) $this->request->getPost('suggested_item_id');
            $matches = $this->findItemMatches($term, $suggestion);
            if (count($matches) > 1) {
                return $this->response->setJSON(['matches' => $matches]);
            }
            if ($suggestion !== '' && $matches === []) {
                return $this->reload(['error' => lang('Sales.unable_to_add_item')]);
            }
            $matchedId = $matches === [] ? null : (string) ($suggestion !== '' ? $suggestion : $matches[0]['id']);
        }
        $data = [];

        $discount = $this->config['default_sales_discount'];
        $discountType = $this->config['default_sales_discount_type'];

        // Check if any discount is assigned to the selected customer
        $customerId = $this->sale_lib->get_customer();
        if ($customerId != NEW_ENTRY) {
            // Load the customer discount if any
            $customerDiscount = $this->customer->get_info($customerId)->discount;
            $customerDiscountType = $this->customer->get_info($customerId)->discount_type;
            if ($customerDiscount != '') {
                $discount = $customerDiscount;
                $discountType = $customerDiscountType;
            }
        }

        $selectedItem = $this->selectedItem($matchedId);
        if ($this->request->getPost('selected_item_id') !== null && $selectedItem === null) {
            return $this->reload(['error' => lang('Sales.unable_to_add_item')]);
        }
        $itemIdentifier = $this->request->getPost('item', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $this->token_lib->parse_barcode($quantity, $price, $itemIdentifier);
        $hasLabelPrice = $price !== null;
        $mode = $this->sale_lib->get_mode();
        $quantity = ($mode == 'return') ? -$quantity : $quantity;
        $itemLocation = $this->sale_lib->get_sale_location();

        $editorName = null;
        if (! empty($this->config['sale_item_editor']) && $this->request->getPost('editor_confirmed') === '1') {
            $rules = [
                'editor_name'          => 'trim|required|max_length[255]',
                'editor_price'         => 'trim|required|decimal_locale|nonNegativeDecimal',
                'editor_quantity'      => 'trim|required|decimal_locale',
                'editor_discount'      => 'trim|required|decimal_locale|nonNegativeDecimal',
                'editor_discount_type' => 'required|in_list[0,1]',
            ];
            $itemInfo = $selectedItem ?? $this->item->get_info_by_id_or_number($itemIdentifier, false);
            if (! $this->validate($rules) || empty($itemInfo)) {
                return $this->reload(['error' => lang('Sales.error_editing_item')]);
            }
            $newPrice        = parse_decimals($this->request->getPost('editor_price'));
            $newPrice        = number_format((float) $newPrice, totals_decimals(), '.', '');
            $newQuantity     = parse_decimals($this->request->getPost('editor_quantity'));
            $newDiscount     = parse_decimals($this->request->getPost('editor_discount'));
            $newDiscountType = (int) $this->request->getPost('editor_discount_type');
            $originalPrice   = $price ?? $itemInfo->unit_price;
            $employeeId      = $this->employee->get_logged_in_employee_info()->person_id;
            if ((! $this->employee->has_grant('sales_change_price', $employeeId) || ! $this->employee->has_grant('items', $employeeId)) && bccomp((string) $newPrice, (string) $originalPrice, totals_decimals()) !== 0) {
                return $this->reload(['error' => lang('Sales.not_authorized')]);
            }
            if (($mode !== 'return' && $newQuantity < 0) || ($itemInfo->is_serialized && bccomp((string) $newQuantity, (string) $quantity, 3) !== 0)
                                                         || ($newDiscountType === PERCENT && $newDiscount > 100)
                                                         || ($newDiscountType === FIXED && bccomp((string) $newDiscount, bcmul((string) abs($newQuantity), (string) $newPrice, totals_decimals()), totals_decimals()) > 0)) {
                return $this->reload(['error' => lang('Sales.error_editing_item')]);
            }
            $newName = trim((string) $this->request->getPost('editor_name'));
            $originalName = $itemInfo->name . (!empty($this->config['multi_pack_enabled']) ? NAME_SEPARATOR . $itemInfo->pack_name : '');
            if ($newName !== $originalName || bccomp((string) $newPrice, (string) $originalPrice, totals_decimals()) !== 0 || bccomp((string) $newDiscount, (string) $discount, totals_decimals()) !== 0 || $newDiscountType !== (int) $discountType) {
                $editorName = $newName;
            }

            foreach ($this->sale_lib->get_cart() as $existingLine) {
                if ((int) $existingLine['item_id'] === (int) $itemInfo->item_id && (int) $existingLine['item_location'] === (int) $itemLocation
                    && ($existingLine['name'] !== $newName || bccomp((string) $existingLine['price'], (string) $newPrice, totals_decimals()) !== 0
                                                           || bccomp((string) $existingLine['discount'], (string) $newDiscount, totals_decimals()) !== 0 || (int) $existingLine['discount_type'] !== $newDiscountType)) {
                    $editorName = $newName;
                }
            }
            $quantity      = (string) $newQuantity;
            $price         = (string) $newPrice;
            $discount      = (string) $newDiscount;
            $discountType = $newDiscountType;
        }

        if ($selectedItem === null && $mode == 'return' && $this->sale->isValidReceipt($itemIdentifier)) {
            $this->sale_lib->return_entire_sale($itemIdentifier);
        } elseif ($selectedItem === null && $this->item_kit->is_valid_item_kit($itemIdentifier)) {
            // Add kit item to order if one is assigned
            $pieces = explode(' ', $itemIdentifier);

            $itemKitId = (count($pieces) > 1) ? $pieces[1] : $itemIdentifier;
            $itemKitInfo = $this->item_kit->get_info($itemKitId);
            $kitItemId = $itemKitInfo->kit_item_id;
            $kitPriceOption = $itemKitInfo->price_option;
            $kitPrintOption = $itemKitInfo->print_option; // 0-all, 1-priced, 2-kit-only

            if ($discountType == $itemKitInfo->kit_discount_type) {
                if ($itemKitInfo->kit_discount > $discount) {
                    $discount = $itemKitInfo->kit_discount;
                }
            } else {
                $discount = $itemKitInfo->kit_discount;
                $discountType = $itemKitInfo->kit_discount_type;
            }

            $printOption = PRINT_ALL; // Always include in list of items on invoice // TODO: This variable is never used in the code

            if (!empty($kitItemId)) {
                if (!$this->sale_lib->add_item($kitItemId, $itemLocation, $quantity, $discount, $discountType, PRICE_MODE_KIT, $kitPriceOption, $kitPrintOption, $price, hasLabelPrice: $hasLabelPrice)) {
                    $data['error'] = lang('Sales.unable_to_add_item');
                } else {
                    $data['warning'] = $this->sale_lib->out_of_stock($itemKitId, $itemLocation);
                }
            }

            // Add item kit items to order
            $stockWarning = null;
            if (!$this->sale_lib->add_item_kit($itemIdentifier, $itemLocation, $discount, $discountType, $kitPriceOption, $kitPrintOption, $stockWarning)) {
                $data['error'] = lang('Sales.unable_to_add_item');
            } elseif ($stockWarning != null) {
                $data['warning'] = $stockWarning;
            }
        } else {
            if ($itemIdentifier == '' || !$this->sale_lib->add_item($itemIdentifier, $itemLocation, $quantity, $discount, $discountType, PRICE_MODE_STANDARD, null, null, $price, saleItemName: $editorName, preserveBillDiscount: false, selectedItemId: $selectedItem === null ? null : (int) $selectedItem->item_id, hasLabelPrice: $hasLabelPrice)) {
                $data['error'] = lang('Sales.unable_to_add_item');
            } else {
                $this->sale_lib->applyPromotionToItem((int) $itemIdentifier);
                $data['warning'] = $this->sale_lib->out_of_stock($itemIdentifier, $itemLocation);
            }
        }

        return $this->reload($data);
    }

    /**
     * Edit an item in the sale. Used in app/Views/sales/register.php
     *
     * @param string $line
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postEditItem(string $line): ResponseInterface|string
    {
        $data = [];

        $rules = [
            'price'    => 'trim|required|decimal_locale|nonNegativeDecimal',
            'quantity' => 'trim|required|decimal_locale',
            'discount' => 'trim|permit_empty|decimal_locale|nonNegativeDecimal',
        ];

        if ($this->request->getPost('name') !== null) {
            $rules['name'] = 'trim|required|max_length[255]';
        }

        $messages = [
            'price' => [
                'nonNegativeDecimal' => lang('Sales.negative_price_invalid'),
            ],
            'discount' => [
                'nonNegativeDecimal' => lang('Sales.negative_discount_invalid'),
            ],
        ];

        if ($this->validate($rules, $messages)) {
            $name = $this->request->getPost('name');
            $name = $name === null ? null : trim($name);
            $description = $this->request->getPost('description', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $serialnumber = $this->request->getPost('serialnumber', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $price = parse_decimals($this->request->getPost('price'));
            $price = $price !== false ? number_format((float) $price, totals_decimals(), '.', '') : $price;
            $quantity = parse_decimals($this->request->getPost('quantity'));
            $discount_type = $this->request->getPost('discount_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $discount = $discount_type
                ? parse_quantity($this->request->getPost('discount'))
                : parse_decimals($this->request->getPost('discount'));
            $discount = $discount ?: 0;

            // Return mode legitimately uses negative quantities for refunds
            if ($this->sale_lib->get_mode() != 'return' && $quantity < 0) {
                $data['error'] = lang('Sales.negative_quantity_invalid');
                return $this->reload($data);
            }

            // Business logic: discount bounds depend on discount_type and item values
            if ($discount_type == PERCENT && $discount > 100) {
                $data['error'] = lang('Sales.discount_percent_exceeds_100');
                return $this->reload($data);
            }

            $precision = totals_decimals();
            if ($discount_type == FIXED && bccomp((string)$discount, bcmul((string)abs($quantity), (string)$price, $precision), $precision) > 0) {
                $data['error'] = lang('Sales.discount_exceeds_item_total');
                return $this->reload($data);
            }

            // sales_change_price grant is enforced server-side here; the UI-only "change_price" flag must not be trusted
            $current_price = $this->sale_lib->get_cart()[$line]['price'] ?? null;
            $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
            if ($current_price !== null && bccomp((string)$price, (string)$current_price, $precision) != 0 && !$this->employee->has_grant('sales_change_price', $employee_id)) {
                $data['error'] = lang('Sales.not_authorized');
                return $this->reload($data);
            }

            $item_location = $this->request->getPost('location', FILTER_SANITIZE_NUMBER_INT);
            $discounted_total = $this->request->getPost('discounted_total') != ''
                ? parse_decimals($this->request->getPost('discounted_total') ?? '')
                : null;

            if ($this->sale_lib->isRestoredBillDiscountLine($line) && !$this->isSmallerRestoredReturn($line, (string) $quantity, (string) $price, (string) $discount, $discount_type, $discounted_total === null ? null : (string) $discounted_total)) {
                $data['error'] = lang('Sales.bill_discount_receipt_line');
                return $this->reload($data);
            }

            $this->sale_lib->edit_item($line, $description, $serialnumber, $quantity, $discount, $discount_type, $price, $discounted_total, $name);

            // A bill discount that survives the edit means no amount changed, so the payments still match the total.
            if (!$this->sale_lib->billDiscountClearsOnEdit()) {
                $this->sale_lib->empty_payments();
            }

            $data['warning'] = $this->sale_lib->out_of_stock($this->sale_lib->get_item_id($line), $item_location);
        } else {
            $errors = $this->validator->getErrors();
            $data['error'] = $errors ? reset($errors) : lang('Sales.error_editing_item');
        }

        return $this->reload($data);
    }

    /**
     * Deletes an item specified in the parameter from the shopping cart. Used in app/Views/sales/register.php
     *
     * @param int $item_id
     * @return ResponseInterface
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function getDeleteItem(int $item_id): ResponseInterface|string
    {
        $this->sale_lib->delete_item($item_id);

        $this->sale_lib->empty_payments();

        return $this->reload();
    }

    /**
     * Remove the current customer from the sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getRemoveCustomer(): ResponseInterface|string
    {
        $this->sale_lib->clear_giftcard_remainder();
        $this->sale_lib->clear_rewards_remainder();
        $this->sale_lib->delete_payment(lang('Sales.rewards'));
        $this->sale_lib->clear_invoice_number();
        $this->sale_lib->clear_quote_number();
        $this->sale_lib->remove_customer();

        return $this->reload();
    }

    /**
     * Complete and finalize a sale. Used in app/Views/sales/register.php
     *
     * @return string
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postComplete(): string    // TODO: this function is huge.  Probably should be refactored.
    {
        // The page the cashier pressed Complete on may be older than the open sale, so its own ID is looked up first.
        $savedSale = $this->sale->findByUuid((string) $this->request->getPost('sale_uuid')) ?? $this->sale->findByUuid($this->sale_lib->getSaleUuid());
        if ($savedSale !== null) {
            return $this->showSavedSale($savedSale);
        }

        $saleId = $this->sale_lib->get_sale_id();
        $data = [];
        $data['dinner_table'] = $this->sale_lib->get_dinner_table();

        $data['cart'] = $this->sale_lib->get_cart();

        $data['include_hsn'] = (bool)$this->config['include_hsn'];
        $time = time();
        $data['transaction_time'] = to_datetime($time);
        $data['transaction_date'] = to_date($time);
        $data['show_stock_locations'] = $this->stock_location->show_locations('sales');
        $data['comments'] = $this->sale_lib->get_comment();
        $employeeId = $this->employee->get_logged_in_employee_info()->person_id;
        $employeeInfo = $this->employee->get_info($employeeId);
        $data['employee'] = $employeeInfo->first_name . ' ' . mb_substr($employeeInfo->last_name, 0, 1);

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ": " . $this->config['account_number'];
        }

        if ($this->config['tax_id'] != '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ": " . $this->config['tax_id'];
        }

        $data['invoice_number_enabled'] = $this->sale_lib->is_invoice_mode();
        $data['cur_giftcard_value'] = $this->sale_lib->get_giftcard_remainder();
        $data['cur_rewards_value'] = $this->sale_lib->get_rewards_remainder();
        $data['print_after_sale'] = $this->session->get('sales_print_after_sale');
        $data['price_work_orders'] = $this->sale_lib->is_price_work_orders();
        $data['email_receipt'] = $this->sale_lib->is_email_receipt();
        $customerId = $this->sale_lib->get_customer();
        $invoiceNumber = $this->sale_lib->get_invoice_number();
        $data["invoice_number"] = $invoiceNumber;
        $workOrderNumber = $this->sale_lib->get_work_order_number();
        $data["work_order_number"] = $workOrderNumber;
        $quoteNumber = $this->sale_lib->get_quote_number();
        $data["quote_number"] = $quoteNumber;
        $customerInfo = $this->_load_customer_data($customerId, $data);

        if ($customerInfo != null) {
            $data["customer_comments"] = $customerInfo->comments;
            $data['tax_id'] = $customerInfo->tax_id;
        }
        $taxDetails = $this->tax_lib->get_taxes($data['cart']);    // TODO: Duplicated code
        $data['taxes'] = $taxDetails[0];
        $data['discount'] = $this->sale_lib->get_discount();
        $data['bill_discount'] = $this->sale_lib->getBillDiscount();
        $data['payments'] = $this->sale_lib->getPayments();

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($taxDetails[0]);
        $data['subtotal'] = $totals['subtotal'];
        $data['total'] = $totals['total'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_rounding'] = $this->session->get('cash_rounding');
        $data['cash_mode'] = $this->session->get('cash_mode');    // TODO: Duplicated code
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total'] = $totals['cash_total'];
        $data['non_cash_total'] = $totals['total'];
        $data['cash_amount_due'] = $totals['cash_amount_due'];
        $data['non_cash_amount_due'] = $totals['amount_due'];

        // Prevent negative total sales (fraud/theft vector) - returns can have negative totals for legitimate refunds
        if ($this->sale_lib->get_mode() != 'return' && bccomp($totals['total'], '0') < 0) {
            $data['error'] = lang('Sales.negative_total_invalid');
            return $this->reload($data);
        }

        if (!$totals['payments_cover_total'] && !$this->sale_lib->is_invoice_mode() && !$this->sale_lib->is_quote_mode()) {
            $data['error'] = lang('Sales.amount_due_not_covered');
            return $this->reload($data);
        }

        if (!$this->sale_lib->is_quote_mode() && !$this->sale_lib->is_work_order_mode()) {
            $rewardsError = $this->rewardsPaymentError();
            if ($rewardsError !== null) {
                $data['error'] = $rewardsError;
                return $this->reload($data);
            }

            $codeBlock = $this->requireRedeemCode($employeeId, is_object($customerInfo) ? $customerInfo : null);
            if ($codeBlock !== null) {
                return $codeBlock;
            }

            $approvalBlock = $this->requireApproval($employeeId, (int) $customerId, $data['cart']);
            if ($approvalBlock !== null) {
                return $approvalBlock;
            }
        }

        if ($data['cash_mode']) {    // TODO: Convert this to ternary notation
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        if ($data['amount_change'] > 0) {
            // Save cash refund to the cash payment transaction if found, if not then add as new Cash transaction

            if (array_key_exists(lang('Sales.cash'), $data['payments'])) {
                $data['payments'][lang('Sales.cash')]['cash_refund'] = $data['amount_change'];
            } else {
                $payment = [
                    lang('Sales.cash') => [
                        'payment_type'   => lang('Sales.cash'),
                        'payment_amount' => 0,
                        'cash_refund'    => $data['amount_change']
                    ]
                ];

                $data['payments'] += $payment;
            }
        }

        $data['print_price_info'] = true;

        if ($this->sale_lib->is_invoice_mode()) {
            $invoiceFormat = $this->config['sales_invoice_format'];

            // Generate final invoice number (if using the invoice in sales by receipt mode then the invoice number can be manually entered or altered in some way
            if (!empty($invoiceFormat) && $invoiceNumber == null) {
                // The user can retain the default encoded format or can manually override it.  It still passes through the rendering step.
                $invoiceNumber = $this->token_lib->render($invoiceFormat);
            }


            if ($saleId == NEW_ENTRY && $this->sale->check_invoice_number_exists($invoiceNumber)) {
                $data['error'] = lang('Sales.invoice_number_duplicate', [$invoiceNumber]);
                return $this->reload($data);
            } else {
                $data['invoice_number'] = $invoiceNumber;
                $data['sale_status'] = COMPLETED;
                $saleType = SALE_TYPE_INVOICE;

                $invoiceType = $this->config['invoice_type'];
                if (!Sale_lib::isValidInvoiceType($invoiceType)) {
                    $invoiceType = 'invoice';
                }
                $invoiceView = $invoiceType;

                // Save the data to the sales table
                $data['sale_id_num'] = $this->sale->save_value($saleId, $data['sale_status'], $data['cart'], $customerId, $employeeId, $data['comments'], $invoiceNumber, $workOrderNumber, $quoteNumber, $saleType, $data['payments'], $data['dinner_table'], $taxDetails, $this->sale_lib->getBillDiscountSettings(), $this->sale_lib->getSaleUuid());
                $data['sale_id'] = 'POS ' . $data['sale_id_num'];

                // Resort and filter cart lines for printing
                $data['cart'] = $this->sale_lib->sortAndFilterCart($data['cart']);

                if ($data['sale_id_num'] === INSUFFICIENT_GIFTCARD_BALANCE) {
                    $data['error_message'] = lang('Sales.insufficient_giftcard_balance');
                    return $this->reload($data);
                } elseif ($data['sale_id_num'] === INSUFFICIENT_REWARD_POINTS) {
                    $data['error_message'] = lang('Sales.insufficient_reward_points');
                    return $this->reload($data);
                } elseif ($data['sale_id_num'] == NEW_ENTRY) {
                    $data['error_message'] = lang('Sales.transaction_failed');
                    return $this->reload($data);
                } else {
                    $this->recordApprovals((int) $data['sale_id_num']);
                    $data['loyalty_points'] = model(LoyaltyTransaction::class)->getSaleSummary((int) $data['sale_id_num'], (int) $customerId);
                    $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
                    $this->rememberForCustomerDisplay($data);
                    $this->sale_lib->clear_all();
                    return view('sales/' . $invoiceView, $data);
                }
            }
        } elseif ($this->sale_lib->is_work_order_mode()) {

            if (!($data['price_work_orders'] == 1)) {
                $data['print_price_info'] = false;
            }

            $data['sales_work_order'] = lang('Sales.work_order');
            $data['work_order_number_label'] = lang('Sales.work_order_number');

            if ($workOrderNumber == null) {
                // Generate work order number
                $workOrderFormat = $this->config['work_order_format'];
                $workOrderNumber = $this->token_lib->render($workOrderFormat);
            }

            if ($saleId == NEW_ENTRY && $this->sale->check_work_order_number_exists($workOrderNumber)) {
                $data['error'] = lang('Sales.work_order_number_duplicate');
                return $this->reload($data);
            } else {
                $data['work_order_number'] = $workOrderNumber;
                $data['sale_status'] = SUSPENDED;
                $saleType = SALE_TYPE_WORK_ORDER;

                $data['sale_id_num'] = $this->sale->save_value($saleId, $data['sale_status'], $data['cart'], $customerId, $employeeId, $data['comments'], $invoiceNumber, $workOrderNumber, $quoteNumber, $saleType, $data['payments'], $data['dinner_table'], $taxDetails, $this->sale_lib->getBillDiscountSettings());

                if ($data['sale_id_num'] === INSUFFICIENT_GIFTCARD_BALANCE) {
                    $data['error_message'] = lang('Sales.insufficient_giftcard_balance');
                    return $this->reload($data);
                } elseif ($data['sale_id_num'] === INSUFFICIENT_REWARD_POINTS) {
                    $data['error_message'] = lang('Sales.insufficient_reward_points');
                    return $this->reload($data);
                } elseif ($data['sale_id_num'] == NEW_ENTRY) {
                    $data['error_message'] = lang('Sales.transaction_failed');
                    return $this->reload($data);
                }

                $this->sale_lib->set_suspended_id($data['sale_id_num']);

                $data['cart'] = $this->sale_lib->sortAndFilterCart($data['cart']);

                $data['barcode'] = null;

                $this->sale_lib->clear_all();
                return view('sales/work_order', $data);
            }
        } elseif ($this->sale_lib->is_quote_mode()) {
            $data['sales_quote'] = lang('Sales.quote');
            $data['quote_number_label'] = lang('Sales.quote_number');

            if ($quoteNumber == null) {
                // Generate quote number
                $quoteFormat = $this->config['sales_quote_format'];
                $quoteNumber = $this->token_lib->render($quoteFormat);
            }

            if ($saleId == NEW_ENTRY && $this->sale->check_quote_number_exists($quoteNumber)) {
                $data['error'] = lang('Sales.quote_number_duplicate');
                return $this->reload($data);
            } else {
                $data['quote_number'] = $quoteNumber;
                $data['sale_status'] = SUSPENDED;
                $saleType = SALE_TYPE_QUOTE;

                $data['sale_id_num'] = $this->sale->save_value($saleId, $data['sale_status'], $data['cart'], $customerId, $employeeId, $data['comments'], $invoiceNumber, $workOrderNumber, $quoteNumber, $saleType, $data['payments'], $data['dinner_table'], $taxDetails, $this->sale_lib->getBillDiscountSettings());

                if ($data['sale_id_num'] === INSUFFICIENT_GIFTCARD_BALANCE) {
                    $data['error_message'] = lang('Sales.insufficient_giftcard_balance');
                    return $this->reload($data);
                } elseif ($data['sale_id_num'] === INSUFFICIENT_REWARD_POINTS) {
                    $data['error_message'] = lang('Sales.insufficient_reward_points');
                    return $this->reload($data);
                } elseif ($data['sale_id_num'] == NEW_ENTRY) {
                    $data['error_message'] = lang('Sales.transaction_failed');
                    return $this->reload($data);
                }

                $this->sale_lib->set_suspended_id($data['sale_id_num']);

                $data['cart'] = $this->sale_lib->sortAndFilterCart($data['cart']);
                $data['barcode'] = null;

                $this->sale_lib->clear_all();
                return view('sales/quote', $data);
            }
        } else {
            // Save the data to the sales table
            $data['sale_status'] = COMPLETED;
            if ($this->sale_lib->is_return_mode()) {
                $saleType = SALE_TYPE_RETURN;
            } else {
                $saleType = SALE_TYPE_POS;
            }

            $data['sale_id_num'] = $this->sale->save_value($saleId, $data['sale_status'], $data['cart'], $customerId, $employeeId, $data['comments'], $invoiceNumber, $workOrderNumber, $quoteNumber, $saleType, $data['payments'], $data['dinner_table'], $taxDetails, $this->sale_lib->getBillDiscountSettings(), $this->sale_lib->getSaleUuid());

            $data['sale_id'] = 'POS ' . $data['sale_id_num'];

            $data['cart'] = $this->sale_lib->sortAndFilterCart($data['cart']);

            if ($data['sale_id_num'] === INSUFFICIENT_GIFTCARD_BALANCE) {
                $data['error_message'] = lang('Sales.insufficient_giftcard_balance');
                return $this->reload($data);
            } elseif ($data['sale_id_num'] === INSUFFICIENT_REWARD_POINTS) {
                $data['error_message'] = lang('Sales.insufficient_reward_points');
                return $this->reload($data);
            } elseif ($data['sale_id_num'] == NEW_ENTRY) {
                $data['error_message'] = lang('Sales.transaction_failed');
                return $this->reload($data);
            } else {
                $this->recordApprovals((int) $data['sale_id_num']);
                $data['loyalty_points'] = model(LoyaltyTransaction::class)->getSaleSummary((int) $data['sale_id_num'], (int) $customerId);
                $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);

                // Validate receipt template to prevent path traversal
                $receiptTemplate = $this->config['receipt_template'] ?? '';
                if (!Sale_lib::isValidReceiptTemplate($receiptTemplate)) {
                    $receiptTemplate = 'receipt_default';
                }
                $data['receipt_template_view'] = $receiptTemplate;

                $this->rememberForCustomerDisplay($data);
                $this->sale_lib->clear_all();
                return view('sales/receipt', $data);
            }
        }
    }

    /**
     * Tells a register that lost the answer to its last sale whether that sale was saved.
     *
     * @noinspection PhpUnused
     */
    public function getSaleStatus(string $uuid = ''): ResponseInterface
    {
        $sale = $this->sale->findByUuid($uuid);

        if ($sale === null) {
            return $this->response->setJSON(['saved' => false]);
        }

        return $this->response->setJSON([
            'saved'   => true,
            'message' => lang('Sales.already_saved', ['POS ' . $sale->sale_id]),
            'receipt' => $this->mayOpenSavedSale($sale) ? site_url('sales/savedReceipt/' . $sale->sale_uuid) : null,
        ]);
    }

    /**
     * The receipt of a sale the cashier just made, for when the page that should have shown it never arrived.
     *
     * @noinspection PhpUnused
     */
    public function getSavedReceipt(string $uuid = ''): ResponseInterface|string
    {
        $sale = $this->sale->findByUuid($uuid);

        if ($sale === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $this->showSavedSale($sale);
    }

    private function mayOpenSavedSale(object $sale): bool
    {
        $personId = (int) $this->session->get('person_id');

        return (int) $sale->employee_id === $personId || $this->employee->has_grant('reports_sales', $personId);
    }

    private function showSavedSale(object $sale): ResponseInterface|string
    {
        if ($sale->sale_uuid === $this->sale_lib->getSaleUuid()) {
            $this->sale_lib->clear_all();
        }

        if (!$this->mayOpenSavedSale($sale)) {
            return $this->reload(['warning' => lang('Sales.already_saved', ['POS ' . $sale->sale_id])]);
        }

        // Loading a receipt uses the open sale's place in the session, and the cashier may have started the next one.
        $openSale = $this->session->get();
        $data = $this->_load_sale_data((int) $sale->sale_id);
        $this->session->remove(array_keys(array_diff_key($this->session->get(), $openSale)));
        $this->session->set($openSale);

        $data['print_after_sale'] = $this->sale_lib->is_print_after_sale();

        return view($sale->invoice_number === null ? 'sales/receipt' : 'sales/' . $data['invoice_view'], $data);
    }

    /**
     * Email PDF invoice to customer. Used in app/Views/sales/form.php, invoice.php, quote.php, tax_invoice.php and work_order.php
     *
     * @param int $saleId
     * @param string $type
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getSendPdf(int $saleId, string $type = 'invoice'): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $saleData = $this->_load_sale_data($saleId);

        $result = false;
        $message = lang('Sales.invoice_no_email');

        if (!empty($saleData['customer_email'])) {
            $to = $saleData['customer_email'];
            $number = array_key_exists($type . "_number", $saleData) ?  $saleData[$type . "_number"] : "";
            $subject = lang('Sales.' . $type) . ' ' . $number;

            $text = $this->config['invoice_email_message'];
            $tokens = [
                new Token_invoice_sequence($number),
                new Token_invoice_count('POS ' . $saleData['sale_id']),
                new Token_customer((array)$saleData)
            ];
            $text = $this->token_lib->render($text, $tokens);
            $saleData['mimetype'] = $this->email_lib->getLogoMimeType();

            // Build img_tag for email views that need it (receipt_email.php)
            $saleData['img_tag'] = $this->email_lib->buildLogoImgTag();

            // Generate email attachment: invoice in PDF format
            $view = Services::renderer();
            $html = $view->setData($saleData)->render("sales/$type" . '_email', $saleData);

            // Load PDF helper
            helper(['dompdf', 'file']);
            $filename = sys_get_temp_dir() . '/' . lang('Sales.' . $type) . '-' . str_replace('/', '-', $number) . '.pdf';
            if (file_put_contents($filename, create_pdf($html)) !== false) {
                $result = $this->email_lib->sendEmail($to, $subject, $text, $filename);
            }

            $message = lang($result ? "Sales." . $type . "_sent" : "Sales." . $type . "_unsent") . ' ' . $to;
        }

        $this->sale_lib->clear_all();

        return $this->response->setJSON(['success' => $result, 'message' => $message, 'id' => $saleId]);
    }

    /**
     * Emails sales receipt to customer. Used in app/Views/sales/receipt.php
     *
     * @param int $saleId
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getSendReceipt(int $saleId): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $saleData = $this->_load_sale_data($saleId);

        $result = false;
        $message = lang('Sales.receipt_no_email');

        if (!empty($saleData['customer_email'])) {
            $saleData['barcode'] = $this->barcode_lib->generate_receipt_barcode($saleData['sale_id']);
            $saleData['img_tag'] = $this->email_lib->buildLogoImgTag();

            $to = $saleData['customer_email'];
            $subject = lang('Sales.receipt');

            $view = Services::renderer();
            $text = $view->setData($saleData)->render('sales/receipt_email');

            $result = $this->email_lib->sendEmail($to, $subject, $text);

            $message = lang($result ? 'Sales.receipt_sent' : 'Sales.receipt_unsent') . ' ' . $to;
        }

        $this->sale_lib->clear_all();

        return $this->response->setJSON(['success' => $result, 'message' => $message, 'id' => $saleId]);
    }

    /**
     * @param int $customer_id
     * @param array $data
     * @param bool $stats
     * @return array|stdClass|string|null
     */
    private function _load_customer_data(int $customer_id, array &$data, bool $stats = false): array|string|stdClass|null    // TODO: Hungarian notation
    {
        $customer_info = '';

        if ($customer_id != NEW_ENTRY) {
            $customer_info = $this->customer->get_info($customer_id);
            $data['customer_id'] = $customer_id;

            if (!empty($customer_info->company_name)) {
                $data['customer'] = $customer_info->company_name;
            } else {
                $data['customer'] = $customer_info->first_name . ' ' . $customer_info->last_name;
            }

            $data['first_name'] = $customer_info->first_name;
            $data['last_name'] = $customer_info->last_name;
            $data['customer_email'] = $customer_info->email;
            $data['customer_address'] = $customer_info->address_1;

            if (!empty($customer_info->zip) || !empty($customer_info->city)) {
                $data['customer_location'] = $customer_info->zip . ' ' . $customer_info->city . "\n" . $customer_info->state;
            } else {
                $data['customer_location'] = '';
            }

            $data['customer_account_number'] = $customer_info->account_number;
            $data['customer_discount'] = $customer_info->discount;
            $data['customer_discount_type'] = $customer_info->discount_type;
            $package_id = $this->customer->get_info($customer_id)->package_id;

            if ($package_id != null) {
                $package_name = $this->customer_rewards->get_name($package_id);
                $points = $this->customer->get_info($customer_id)->points;
                $data['customer_rewards']['package_id'] = $package_id;
                $data['customer_rewards']['points'] = (float) $points;
                $data['customer_rewards']['package_name'] = $package_name;
                $data['customer_rewards']['double'] = !empty($this->config['customer_reward_enable']) && (new LoyaltyRules($this->config))->multiplierOn(date('Y-m-d')) > 1;
            }

            if ($stats) {
                $cust_stats = $this->customer->get_stats($customer_id);
                $data['customer_total'] = empty($cust_stats) ? 0 : $cust_stats->total;
            }

            $data['customer_info'] = implode("\n", [
                $data['customer'],
                $data['customer_address'],
                $data['customer_location']
            ]);

            if ($data['customer_account_number']) {
                $data['customer_info'] .= "\n" . lang('Sales.account_number') . ": " . $data['customer_account_number'];
            }

            if ($customer_info->tax_id != '') {
                $data['customer_info'] .= "\n" . lang('Sales.tax_id') . ": " . $customer_info->tax_id;
            }
            $data['tax_id'] = $customer_info->tax_id;
        }

        return $customer_info;
    }

    /**
     * @param $sale_id
     * @return array
     */
    private function _load_sale_data($sale_id): array    // TODO: Hungarian notation
    {
        $this->sale_lib->clear_all();
        $cash_rounding = $this->sale_lib->reset_cash_rounding();
        $data['cash_rounding'] = $cash_rounding;

        $sale_info = $this->sale->get_info($sale_id)->getRowArray();
        $this->sale_lib->copy_entire_sale($sale_id);
        $data = [];
        $data['cart'] = $this->sale_lib->get_cart();
        $data['payments'] = $this->sale_lib->getPayments();
        $data['selected_payment_type'] = $this->sale_lib->get_payment_type();

        $tax_details = $this->tax_lib->get_taxes($data['cart'], $sale_id);
        $data['taxes'] = $this->sale->get_sales_taxes($sale_id);
        $data['discount'] = $this->sale_lib->get_discount();
        $data['bill_discount'] = $this->sale_lib->getBillDiscount();
        $data['transaction_time'] = to_datetime(strtotime($sale_info['sale_time']));
        $data['transaction_date'] = to_date(strtotime($sale_info['sale_time']));
        $data['show_stock_locations'] = $this->stock_location->show_locations('sales');

        $data['include_hsn'] = (bool)$this->config['include_hsn'];

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);
        $this->session->set('cash_adjustment_amount', $totals['cash_adjustment_amount']);
        $data['subtotal'] = $totals['subtotal'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_mode'] = $this->session->get('cash_mode');    // TODO: Duplicated code.
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];
        $data['cash_total'] = $totals['cash_total'];
        $data['non_cash_total'] = $totals['total'];
        $data['cash_amount_due'] = $totals['cash_amount_due'];
        $data['non_cash_amount_due'] = $totals['amount_due'];

        if ($data['cash_mode'] && ($data['selected_payment_type'] === lang('Sales.cash') || $data['payments_total'] > 0)) {
            $data['total'] = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total'] = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        $employee_info = $this->employee->get_info($this->sale_lib->get_employee());
        $data['employee'] = $employee_info->first_name . ' ' . mb_substr($employee_info->last_name, 0, 1);
        $this->_load_customer_data($this->sale_lib->get_customer(), $data);

        $data['sale_id_num'] = $sale_id;
        $data['sale_id'] = 'POS ' . $sale_id;
        $data['loyalty_points'] = model(LoyaltyTransaction::class)->getSaleSummary((int) $sale_id, (int) $sale_info['customer_id']);
        $data['comments'] = $sale_info['comment'];
        $data['invoice_number'] = $sale_info['invoice_number'];
        $data['quote_number'] = $sale_info['quote_number'];
        $data['sale_status'] = $sale_info['sale_status'];

        $data['company_info'] = implode("\n", [$this->config['address'], $this->config['phone']]);    // TODO: Duplicated code.

        if ($this->config['account_number']) {
            $data['company_info'] .= "\n" . lang('Sales.account_number') . ": " . $this->config['account_number'];
        }
        if ($this->config['tax_id'] != '') {
            $data['company_info'] .= "\n" . lang('Sales.tax_id') . ": " . $this->config['tax_id'];
        }

        $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['sale_id']);
        $data['print_after_sale'] = false;
        $data['price_work_orders'] = false;

        if ($this->sale_lib->get_mode() == 'sale_invoice') {    // TODO: Duplicated code.
            $data['mode_label'] = lang('Sales.invoice');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_quote') {
            $data['mode_label'] = lang('Sales.quote');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_work_order') {
            $data['mode_label'] = lang('Sales.work_order');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'return') {
            $data['mode_label'] = lang('Sales.return');
            $data['customer_required'] = lang('Sales.customer_optional');
        } else {
            $data['mode_label'] = lang('Sales.receipt');
            $data['customer_required'] = lang('Sales.customer_optional');
        }

        $invoice_type = $this->config['invoice_type'];
        if (!Sale_lib::isValidInvoiceType($invoice_type)) {
            $invoice_type = 'invoice';
        }
        $data['invoice_view'] = $invoice_type;

        // Validate receipt template to prevent path traversal
        $receipt_template = $this->config['receipt_template'] ?? '';
        if (!Sale_lib::isValidReceiptTemplate($receipt_template)) {
            $receipt_template = 'receipt_default';
        }
        $data['receipt_template_view'] = $receipt_template;

        return $data;
    }

    private function redeemCode(): RedeemCode
    {
        $points = (new LoyaltyRules($this->config))->pointsFor($this->rewardsPaid());

        return new RedeemCode($this->sale_lib->getSaleUuid(), (int) $this->sale_lib->get_customer(), $points);
    }

    /**
     * Stops a sale paid with points until the customer gives the code sent to them. A manager can approve instead, and
     * has to when no code can be sent.
     */
    private function requireRedeemCode(int $employeeId, ?object $customer): ResponseInterface|string|null
    {
        $this->redeemNote = null;
        if ($customer === null || $this->rewardsPaid() <= 0 || !(new LoyaltyRules($this->config))->codeRequired()) {
            return null;
        }

        $code = $this->redeemCode();
        $askManager = $this->request->getPost('loyalty_code_manager') === '1' || $this->request->getPost('approval_username') !== null;
        if ($code->isVerified() || $askManager) {
            return null;
        }

        $error = null;
        $posted = trim((string) $this->request->getPost('loyalty_code'));
        if ($posted !== '') {
            $error = $code->check($posted);
            if ($error === null) {
                return null;
            }
        } elseif ($code->sentTo() === [] || $this->request->getPost('loyalty_code_resend') === '1') {
            $error = $code->send($customer, $employeeId);
        }

        if ($code->sentTo() === [] && $posted === '') {
            $this->redeemNote = lang($error);

            return null;
        }

        return $this->reload(['approval' => ['code' => [
            'points' => (new LoyaltyRules($this->config))->pointsFor($this->rewardsPaid()),
            'amount' => to_currency((string) $this->rewardsPaid()),
            'to'     => $code->sentTo(),
            'error'  => $error === null ? null : lang($error),
        ]]]);
    }

    /**
     * Stops the sale with the manager approval dialog when the cart needs approval and none was given.
     * On success the approvals are kept until recordApprovals() links them to the saved sale.
     */
    private function requireApproval(int $employeeId, int $customerId, array $cart): ResponseInterface|string|null
    {
        $this->pendingApproval = null;
        $approval = new ManagerApproval($this->config);
        $requests = [];
        if ($approval->enabled()) {
            [$baseDiscount, $baseDiscountType] = $this->automaticDiscount($customerId);
            $requests = $approval->requests($cart, $baseDiscount, $baseDiscountType, fn (array $line): ?string => $this->promotionPercent($line));
        }

        // Has its own switch in the reward settings, because a mobile number alone identifies the customer.
        $rules = new LoyaltyRules($this->config);
        $rewardsPaid = $this->rewardsPaid();
        if ($rewardsPaid > 0 && ($rules->codeRequired() ? !$this->redeemCode()->isVerified() : $rules->approvalRequired())) {
            $requests[] = [
                'action' => ManagerApproval::ACTION_REDEEM,
                'amount' => (string) $rewardsPaid,
                'detail' => ['points' => $rules->pointsFor($rewardsPaid)],
            ];
        }
        if ($requests === []) {
            return null;
        }

        if ($this->employee->has_grant('sales_approve', $employeeId)) {
            $this->pendingApproval = ['requests' => $requests, 'outcome' => ManagerApproval::OUTCOME_SELF, 'approver' => $employeeId, 'reason' => null];
            return null;
        }

        $username = trim((string) $this->request->getPost('approval_username'));
        $password = (string) $this->request->getPost('approval_password');
        $reason   = trim((string) $this->request->getPost('approval_reason'));
        if ($username === '' && $password === '') {
            return $this->reload(['approval' => $this->approvalDialog($requests, $reason)]);
        }

        if (!Services::throttler()->check('manager-approval-' . $employeeId, 5, 300)) {
            return $this->reload(['approval' => $this->approvalDialog($requests, $reason, lang('Approvals.too_many'))]);
        }

        $approverId = $this->employee->verifyCredentials($username, $password);
        $error = null;
        if ($approverId === null) {
            $error = lang('Approvals.invalid');
        } elseif ($approverId === $employeeId) {
            $error = lang('Approvals.own_sale');
        } elseif (!$this->employee->has_grant('sales_approve', $approverId)) {
            $error = lang('Approvals.not_allowed');
        }

        if ($error !== null) {
            $log = model(ApprovalLog::class);
            foreach ($requests as $request) {
                $log->record($request['action'], ManagerApproval::OUTCOME_FAILED_AUTH, $employeeId, $approverId, $request['amount'], $request['detail'] + ['username' => mb_substr($username, 0, 64)], $reason, $this->request->getIPAddress());
            }
            return $this->reload(['approval' => $this->approvalDialog($requests, $reason, $error)]);
        }

        $this->pendingApproval = ['requests' => $requests, 'outcome' => ManagerApproval::OUTCOME_APPROVED, 'approver' => $approverId, 'reason' => $reason];
        return null;
    }

    private function recordApprovals(int $saleId): void
    {
        $employeeId = $this->employee->get_logged_in_employee_info()->person_id;
        $rules = new LoyaltyRules($this->config);
        if ($this->rewardsPaid() > 0 && $rules->codeRequired() && $this->redeemCode()->isVerified()) {
            model(ApprovalLog::class)->record(ManagerApproval::ACTION_REDEEM, ManagerApproval::OUTCOME_CODE, $employeeId, null, (string) $this->rewardsPaid(), ['points' => $rules->pointsFor($this->rewardsPaid())], null, $this->request->getIPAddress(), $saleId);
            $this->redeemCode()->forget();
        }
        if ($this->pendingApproval === null) {
            return;
        }
        $log = model(ApprovalLog::class);
        foreach ($this->pendingApproval['requests'] as $request) {
            $log->record($request['action'], $this->pendingApproval['outcome'], $employeeId, $this->pendingApproval['approver'], $request['amount'], $request['detail'], $this->pendingApproval['reason'], $this->request->getIPAddress(), $saleId);
        }
        $this->pendingApproval = null;
    }

    /**
     * The discount the register gives a line by itself: the customer's discount, or the store default.
     *
     * @return array{string, int}
     */
    private function automaticDiscount(int $customerId): array
    {
        $discount = (string) ($this->config['default_sales_discount'] ?? '0');
        $discountType = (int) ($this->config['default_sales_discount_type'] ?? PERCENT);
        if ($customerId !== NEW_ENTRY) {
            $customer = $this->customer->get_info($customerId);
            if (($customer->discount ?? '') !== '' && $customer->discount !== null) {
                $discount = (string) $customer->discount;
                $discountType = (int) $customer->discount_type;
            }
        }

        return [is_numeric($discount) ? $discount : '0', $discountType];
    }

    private function promotionPercent(array $line): ?string
    {
        if (isset($line['promotion_percent'])) {
            return (string) $line['promotion_percent'];
        }
        $itemInfo = $this->item->get_info((int) $line['item_id']);

        return model(Promotion::class)->findPercent((int) $line['item_id'], (string) ($itemInfo->category ?? ''), date('Y-m-d'));
    }

    private function approvalDialog(array $requests, string $reason, ?string $error = null): array
    {
        $lines = [];
        foreach ($requests as $request) {
            $amount = to_currency($request['amount']);
            $detail = $request['detail'];
            if ($request['action'] === ManagerApproval::ACTION_RETURN) {
                $lines[] = lang($detail['without_receipt'] ? 'Approvals.request_return_no_receipt' : 'Approvals.request_return', [$amount]);
            } elseif ($request['action'] === ManagerApproval::ACTION_REDEEM) {
                $lines[] = lang('Approvals.request_redeem', [$amount, $detail['points']]);
            } elseif (bccomp($detail['percent_limit'], '0', 4) > 0 && bccomp($detail['percent'], $detail['percent_limit'], 4) > 0) {
                $lines[] = lang('Approvals.request_discount_percent', [$amount, $detail['percent'], $detail['percent_limit']]);
            } elseif (bccomp($detail['amount_limit'], '0', 4) > 0) {
                $lines[] = lang('Approvals.request_discount_amount', [$amount, to_currency($detail['amount_limit'])]);
            } else {
                $lines[] = lang('Approvals.request_discount', [$amount, $detail['percent']]);
            }
        }

        return ['lines' => $lines, 'reason' => $reason, 'error' => $error ?? $this->redeemNote];
    }

    /**
     * @param array $data
     * @return void
     */
    private function reload(array $data = []): ResponseInterface|string
    {
        // Saved, but the server stopped before it could empty the cart. Selling it again would count it twice.
        $savedSale = $this->sale_lib->get_cart() === [] ? null : $this->sale->findByUuid($this->sale_lib->getSaleUuid());
        if ($savedSale !== null) {
            $this->sale_lib->clear_all();
            $data['warning'] = lang('Sales.already_saved', ['POS ' . $savedSale->sale_id]);
        }
        $data['sale_uuid'] = $this->sale_lib->getSaleUuid();

        $sale_id = $this->session->get('sale_id');    // TODO: This variable is never used

        if ($sale_id == '') {
            $sale_id = NEW_ENTRY;
            $this->session->set('sale_id', NEW_ENTRY);
        }
        $cash_rounding = $this->sale_lib->reset_cash_rounding();

        // cash_rounding indicates only that the site is configured for cash rounding
        $data['cash_rounding'] = $cash_rounding;

        $data['cart'] = $this->sale_lib->get_cart();
        $data['bill_discount_settings'] = $this->sale_lib->getBillDiscountSettings();
        $data['bill_discount_total'] = '0';
        foreach ($data['cart'] as $line) {
            $data['bill_discount_total'] = bcadd($data['bill_discount_total'], (string) ($line['bill_discount'] ?? '0'));
        }
        if ($this->session->get('bill_discount_cleared')) {
            $this->session->remove('bill_discount_cleared');
            $data['warning'] = trim(($data['warning'] ?? '') . ' ' . lang('Sales.bill_discount_cleared'));
        }
        $data['item_points'] = $data['cart'] === [] || empty($this->config['customer_reward_enable']) || $this->sale_lib->get_mode() === 'return'
            ? []
            : model(Promotion::class)->bonusPoints(array_values(array_unique(array_map(intval(...), array_column($data['cart'], 'item_id')))), date('Y-m-d'));
        $billDiscountBlock = $data['cart'] === [] ? null : $this->sale_lib->getBillDiscountBlock();
        $data['bill_discount_block'] = $billDiscountBlock === null ? null : lang($billDiscountBlock);
        $data['bill_discount_confirm'] = $this->sale_lib->billDiscountClearsOnEdit();
        $data['bill_discount_reapply'] = $data['cart'] !== [] && $billDiscountBlock === null && $data['bill_discount_settings'] === []
            ? $this->sale_lib->getBillDiscountReapply()
            : [];
        $customer_info = $this->_load_customer_data($this->sale_lib->get_customer(), $data, true);

        $data['modes'] = $this->sale_lib->get_register_mode_options();
        $data['mode'] = $this->sale_lib->get_mode();
        $data['selected_table'] = $this->sale_lib->get_dinner_table();
        $data['empty_tables'] = $this->sale_lib->get_empty_tables($data['selected_table']);
        $data['stock_locations'] = $this->stock_location->get_allowed_locations('sales');
        $data['stock_location'] = $this->sale_lib->get_sale_location();
        $data['tax_exclusive_subtotal'] = $this->sale_lib->get_subtotal(true, true);
        $tax_details = $this->tax_lib->get_taxes($data['cart']);    // TODO: Duplicated code.
        $data['taxes'] = $tax_details[0];
        $data['discount'] = $this->sale_lib->get_discount();
        $data['bill_discount'] = $this->sale_lib->getBillDiscount();
        $data['payments'] = $this->sale_lib->getPayments();

        // Returns 'subtotal', 'total', 'cash_total', 'payment_total', 'amount_due', 'cash_amount_due', 'payments_cover_total'
        $totals = $this->sale_lib->get_totals($tax_details[0]);

        $data['item_count'] = $totals['item_count'];
        $data['total_units'] = $totals['total_units'];
        $data['subtotal'] = $totals['subtotal'];
        $data['total'] = $totals['total'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];

        // cash_mode indicates whether this sale is going to be processed using cash_rounding
        $cash_mode = $this->session->get('cash_mode');
        $data['cash_mode'] = $cash_mode;
        $data['prediscount_subtotal'] = $totals['prediscount_subtotal'];    // TODO: Duplicated code.
        $data['cash_total'] = $totals['cash_total'];
        $data['non_cash_total'] = $totals['total'];
        $data['cash_amount_due'] = $totals['cash_amount_due'];
        $data['non_cash_amount_due'] = $totals['amount_due'];

        $data['selected_payment_type'] = $this->sale_lib->get_payment_type();

        if ($data['cash_mode'] && ($data['selected_payment_type'] == lang('Sales.cash') || $data['payments_total'] > 0)) {
            $data['total'] = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total'] = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }

        $data['amount_change'] = $data['amount_due'] * -1;

        $data['comment'] = $this->sale_lib->get_comment();
        $data['email_receipt'] = $this->sale_lib->is_email_receipt();

        $data['rewards_redeemable'] = isset($data['customer_rewards']) ? $this->redeemableRewards($data['customer_rewards']['points']) : 0;
        if ($customer_info && $this->config['customer_reward_enable']) {
            $data['payment_options'] = $this->sale->get_payment_options(true, true);
        } else {
            $data['payment_options'] = $this->sale->get_payment_options();
        }

        $data['reference_code_payment_types'] = get_reference_code_payment_types();

        $data['items_module_allowed'] = $this->employee->has_grant('items', $this->employee->get_logged_in_employee_info()->person_id);
        $data['change_price'] = $this->employee->has_grant('sales_change_price', $this->employee->get_logged_in_employee_info()->person_id);

        $temp_invoice_number = $this->sale_lib->get_invoice_number();
        $invoice_format = $this->config['sales_invoice_format'];

        if ($temp_invoice_number == null || $temp_invoice_number == '') {
            $temp_invoice_number = $this->token_lib->render($invoice_format, [], false);
        }

        $data['invoice_number'] = $temp_invoice_number;

        $data['print_after_sale'] = $this->sale_lib->is_print_after_sale();
        $data['price_work_orders'] = $this->sale_lib->is_price_work_orders();

        $data['pos_mode'] = $data['mode'] == 'sale' || $data['mode'] == 'return';

        $data['quote_number'] = $this->sale_lib->get_quote_number();
        $data['work_order_number'] = $this->sale_lib->get_work_order_number();
        $data['keyboardShortcuts'] = $this->sale_lib->getKeyShortcuts();

        // TODO: the if/else set below should be converted to a switch
        if ($this->sale_lib->get_mode() == 'sale_invoice') {    // TODO: Duplicated code.
            $data['mode_label'] = lang('Sales.invoice');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_quote') {
            $data['mode_label'] = lang('Sales.quote');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'sale_work_order') {
            $data['mode_label'] = lang('Sales.work_order');
            $data['customer_required'] = lang('Sales.customer_required');
        } elseif ($this->sale_lib->get_mode() == 'return') {
            $data['mode_label'] = lang('Sales.return');
            $data['customer_required'] = lang('Sales.customer_optional');
        } else {
            $data['mode_label'] = lang('Sales.receipt');
            $data['customer_required'] = lang('Sales.customer_optional');
        }

        $registerView = 'sales/register';
        $posUi = $this->config['pos_ui'] ?? POS_UI_TRADITIONAL;
        if (in_array($posUi, [POS_UI_MODERN, POS_UI_SCANNER], true)) {
            $registerView = 'sales/register_modern';
            $data['posLayout'] = $posUi === POS_UI_SCANNER ? 'scanner' : 'touch';
            $data['suspended_count'] = count($this->sale->get_all_suspended($this->sale_lib->get_customer()));
            $data['can_view_takings'] = $this->employee->has_grant('reports_sales', $this->employee->get_logged_in_employee_info()->person_id);
        }

        $registerFragment = $this->request->isAJAX()
            && ($this->request->getPost('register_fragment') === '1' || $this->request->getGet('register_fragment') === '1');
        $data['registerFragment'] = $registerFragment;
        if ($registerFragment) {
            $fragmentResponse = clone $this->response;
            $fragmentResponse->setBody(view($registerView, $data));
            service('honeypot')->attachHoneypot($fragmentResponse);

            return $this->response->setJSON(json_encode(['register' => $fragmentResponse->getBody(), 'error' => $data['error'] ?? null], JSON_HEX_TAG | JSON_THROW_ON_ERROR));
        }

        return view($registerView, $data);
    }

    /**
     * Load the sales receipt for a sale. Used in app/Views/sales/form.php
     *
     * @param int $saleId
     * @return string
     * @noinspection PhpUnused
     */
    public function getReceipt(int $saleId): string|ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        }

        $data = $this->_load_sale_data($saleId);
        $this->sale_lib->clear_all();

        return view('sales/receipt', $data);
    }

    /**
     * Loads the sales invoice for a sale. Used in app/Views/sales/form.php
     *
     * @param int $saleId
     * @return string
     * @noinspection PhpUnused
     */
    public function getInvoice(int $saleId): string|ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        }

        $data = $this->_load_sale_data($saleId);
        $this->sale_lib->clear_all();

        return view('sales/' . $data['invoice_view'], $data);
    }

    /**
     * Edits an existing sale or work order. Used in app/Views/sales/form.php
     *
     * @param int $saleId
     * @return string
     * @throws ReflectionException
     */
    public function getEdit(int $saleId): string|ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return redirect()->to('no_access/sales/reports_sales');
        }

        $data = [];

        $saleInfo = $this->sale->get_info($saleId)->getRowArray();
        $data['selected_customer_id'] = $saleInfo['customer_id'];
        $data['selected_customer_name'] = $saleInfo['customer_name'];
        $employeeInfo = $this->employee->get_info($saleInfo['employee_id']);
        $data['selected_employee_id'] = $saleInfo['employee_id'];
        $data['selected_employee_name'] = $employeeInfo->first_name . ' ' . $employeeInfo->last_name;
        $data['sale_info'] = $saleInfo;
        $balanceDue = round($saleInfo['amount_due'] - $saleInfo['amount_tendered'] + $saleInfo['cash_refund'], totals_decimals(), PHP_ROUND_HALF_UP);

        if (!$this->sale_lib->reset_cash_rounding() && $balanceDue < 0) {
            $balanceDue = 0;
        }

        $data['payments'] = [];

        foreach ($this->sale->get_sale_payments($saleId)->getResult() as $payment) {
            foreach (get_object_vars($payment) as $property => $value) {
                $payment->$property = $value;
            }
            $data['payments'][] = $payment;
        }

        $data['payment_type_new'] = PAYMENT_TYPE_UNASSIGNED;
        $data['payment_amount_new'] = $balanceDue;

        $data['balance_due'] = $balanceDue != 0;

        // Gift cards and points can't be chosen in a sale transaction edit, which moves neither balance
        $paymentOptions = $this->sale->get_payment_options(false, false);

        if ($this->sale_lib->reset_cash_rounding()) {
            $paymentOptions[lang('Sales.cash_adjustment')] = lang('Sales.cash_adjustment');
        }

        $data['payment_options'] = $paymentOptions;
        $data['reference_code_payment_types'] = get_reference_code_payment_types();

        // Set up a slightly modified list of payment types for new payment entry
        $paymentOptions["--"] = lang('Common.none_selected_text');

        $data['new_payment_options'] = $paymentOptions;

        return view('sales/form', $data);
    }

    /**
     * @param int $sale_id
     * @return ResponseInterface
     * @throws ReflectionException
     */
    public function postDelete(int $sale_id = NEW_ENTRY, bool $update_inventory = true): ResponseInterface
    {
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $has_grant = $this->employee->has_grant('sales_delete', $employee_id);

        if (!$has_grant) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        } else {
            $sale_ids = $sale_id == NEW_ENTRY ? $this->request->getPost('ids', FILTER_SANITIZE_NUMBER_INT) : [$sale_id];

            if ($this->sale->delete_list($sale_ids, $employee_id, $update_inventory)) {
                return $this->response->setJSON([
                    'success' => true,
                    'message' => lang('Sales.successfully_deleted') . ' ' . count($sale_ids) . ' ' . lang('Sales.one_or_multiple'),
                    'ids'     => $sale_ids
                ]);
            } else {
                return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_deleted')]);
            }
        }
    }

    /**
     * @param int $sale_id
     * @param bool $update_inventory
     * @return ResponseInterface
     */
    public function restore(int $sale_id = NEW_ENTRY, bool $update_inventory = true): ResponseInterface
    {
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $has_grant = $this->employee->has_grant('sales_delete', $employee_id);

        if (!$has_grant) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        } else {
            $sale_ids = $sale_id == NEW_ENTRY ? $this->request->getPost('ids', FILTER_SANITIZE_NUMBER_INT) : [$sale_id];

            if ($this->sale->restore_list($sale_ids, $employee_id, $update_inventory)) {
                return $this->response->setJSON([
                    'success' => true,
                    'message' => lang('Sales.successfully_restored') . ' ' . count($sale_ids) . ' ' . lang('Sales.one_or_multiple'),
                    'ids'     => $sale_ids
                ]);
            } else {
                return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_restored')]);
            }
        }
    }

    /**
     * Editing a sale does not take or return points, so what was paid with them has to stay as it was.
     */
    private function changesRewardsPayment(int $saleId, array $payments): bool
    {
        return $this->paidWithPoints($payments) !== $this->paidWithPoints($this->sale->get_sale_payments($saleId)->getResultArray());
    }

    /**
     * The points used to pay belong to the customer the sale was completed with.
     */
    private function changesRewardsCustomer(int $saleId, int $customerId): bool
    {
        return $customerId !== (int) $this->sale->get_info($saleId)->getRow()?->customer_id
            && $this->paidWithPoints($this->sale->get_sale_payments($saleId)->getResultArray()) !== 0.0;
    }

    private function paidWithPoints(array $payments): float
    {
        return round(array_sum(array_map(
            static fn (array $row): float => html_entity_decode((string) $row['payment_type'], ENT_QUOTES) === lang('Sales.rewards') ? (float) $row['payment_amount'] : 0.0,
            $payments
        )), totals_decimals());
    }

    /**
     * This saves the sale from the update sale view (sales/form).
     * It only updates the sales table and payments.
     * @param int $saleId
     * @return ResponseInterface
     * @throws ReflectionException
     */
    public function postSave(int $saleId = NEW_ENTRY): ResponseInterface
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $newdate = $this->request->getPost('date', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $employeeId = $this->employee->get_logged_in_employee_info()->person_id;
        $inventory = model(Inventory::class);
        $dateFormatter = date_create_from_format($this->config['dateformat'] . ' ' . $this->config['timeformat'], $newdate);
        $saleTime = $dateFormatter->format('Y-m-d H:i:s');

        $saleData = [
            'sale_time'      => $saleTime,
            'customer_id'    => $this->request->getPost('customer_id') != '' ? $this->request->getPost('customer_id', FILTER_SANITIZE_NUMBER_INT) : null,
            'employee_id'    => $this->request->getPost('employee_id') != '' ? $this->request->getPost('employee_id', FILTER_SANITIZE_NUMBER_INT) : null,
            'comment'        => $this->request->getPost('comment', FILTER_SANITIZE_FULL_SPECIAL_CHARS),
            'invoice_number' => $this->request->getPost('invoice_number') != '' ? $this->request->getPost('invoice_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS) : null
        ];

        // Validate reference_code for the new payment if applicable
        $paymentTypeNewCheck = $this->request->getPost('payment_type_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $paymentAmountNewCheck = $this->request->getPost('payment_amount_new');
        if ($paymentTypeNewCheck != PAYMENT_TYPE_UNASSIGNED && !empty($paymentAmountNewCheck)
            && in_array($paymentTypeNewCheck, get_reference_code_payment_types())) {
            $min = (int)($this->config['payment_reference_code_min'] ?? 3);
            $max = (int)($this->config['payment_reference_code_max'] ?? 40);
            $rules = [
                'reference_code_new' => "trim|required|alpha_numeric|min_length[$min]|max_length[$max]",
            ];
            $messages = [
                'reference_code_new' => [
                    'required'      => lang('Sales.must_enter_reference_code'),
                    'alpha_numeric' => lang('Sales.reference_code_invalid_characters'),
                    'min_length'    => lang('Sales.reference_code_length_error'),
                    'max_length'    => lang('Sales.reference_code_length_error'),
                ],
            ];
            if (!$this->validate($rules, $messages)) {
                $errors = $this->validator->getErrors();
                return $this->response->setJSON(['success' => false, 'message' => reset($errors), 'id' => $saleId]);
            }
        }

        // In order to maintain tradition the only element that can change on prior payments is the payment type
        $amountTendered = 0;
        $numberOfPayments = $this->request->getPost('number_of_payments', FILTER_SANITIZE_NUMBER_INT);
        for ($i = 0; $i < $numberOfPayments; ++$i) {
            $paymentId = $this->request->getPost("payment_id_$i", FILTER_SANITIZE_NUMBER_INT);
            $paymentType = $this->request->getPost("payment_type_$i", FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $paymentAmount = parse_decimals($this->request->getPost("payment_amount_$i"));
            $refundType = $this->request->getPost("refund_type_$i", FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $cashRefund = parse_decimals($this->request->getPost("refund_amount_$i"));
            $referenceCode = $this->request->getPost("reference_code_$i", FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null;

            $cashAdjustment = $paymentType == lang('Sales.cash_adjustment') ? CASH_ADJUSTMENT_TRUE : CASH_ADJUSTMENT_FALSE;

            if (!$cashAdjustment) {
                $amountTendered += $paymentAmount - $cashRefund;
            }

            // Non-cash positive refund amounts
            if (empty(strstr($refundType, lang('Sales.cash'))) && $cashRefund > 0) {    // TODO: This if and the one below can be combined.
                // Change it to be a new negative payment (a "non-cash refund")
                $paymentType = $refundType;
                $paymentAmount = $paymentAmount - $cashRefund;
                $cashRefund = 0.00;
            }

            $saleData['payments'][] = [
                'payment_id'      => $paymentId,
                'payment_type'    => $paymentType,
                'payment_amount'  => $paymentAmount,
                'cash_refund'     => $cashRefund,
                'cash_adjustment' => $cashAdjustment,
                'employee_id'     => $employeeId,
                'reference_code'  => $referenceCode,
            ];
        }

        $paymentId = NEW_ENTRY;
        $paymentAmountNew = $this->request->getPost('payment_amount_new');
        $paymentType = $this->request->getPost('payment_type_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $referenceCodeNew = $this->request->getPost('reference_code_new', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?: null;

        if ($paymentType != PAYMENT_TYPE_UNASSIGNED && !empty($paymentAmountNew)) {
            $paymentAmount = parse_decimals($paymentAmountNew);
            $cashRefund = 0;
            if ($paymentType == lang('Sales.cash_adjustment')) {
                $cashAdjustment = CASH_ADJUSTMENT_TRUE;
            } else {
                $cashAdjustment = CASH_ADJUSTMENT_FALSE;
                $amountTendered += $paymentAmount;
                $saleInfo = $this->sale->get_info($saleId)->getRowArray();

                if ($amountTendered > $saleInfo['amount_due']) {
                    $cashRefund = $amountTendered - $saleInfo['amount_due'];
                }
            }

            $saleData['payments'][] = [
                'payment_id'      => $paymentId,
                'payment_type'    => $paymentType,
                'payment_amount'  => $paymentAmount,
                'cash_refund'     => $cashRefund,
                'cash_adjustment' => $cashAdjustment,
                'employee_id'     => $employeeId,
                'reference_code'  => $referenceCodeNew,
            ];
        }

        if ($this->changesRewardsPayment($saleId, $saleData['payments'] ?? [])) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.rewards_edit_blocked'), 'id' => $saleId]);
        }

        if ($this->changesRewardsCustomer($saleId, (int) $saleData['customer_id'])) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.rewards_customer_blocked'), 'id' => $saleId]);
        }

        $inventory->update('POS ' . $saleId, ['trans_date' => $saleTime]);    // TODO: Reflection Exception
        if ($this->sale->update($saleId, $saleData, (int) $employeeId)) {
            return $this->response->setJSON(['success' => true, 'message' => lang('Sales.successfully_updated'), 'id' => $saleId]);
        } else {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.unsuccessfully_updated'), 'id' => $saleId]);
        }
    }

    /**
     * This is used to cancel a suspended pos sale, quote.
     * Completed sales (POS Sales or Invoiced Sales) can not be removed from the system
     * Work orders can be canceled but are not physically removed from the sales history.
     * Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postCancel(): ResponseInterface|string
    {
        $sale_id = $this->sale_lib->get_sale_id();
        if ($sale_id != NEW_ENTRY && $sale_id != '') {
            $sale_type = $this->sale_lib->getSaleType();

            if ($this->config['dinner_table_enable']) {
                $dinner_table = $this->sale_lib->get_dinner_table();
                $this->dinner_table->release($dinner_table);
            }

            if ($sale_type == SALE_TYPE_WORK_ORDER) {
                $this->sale->update_sale_status($sale_id, CANCELED);
            } else {
                $this->sale->delete($sale_id);
                $this->session->set('sale_id', NEW_ENTRY);
            }
        } else {
            $this->sale_lib->remove_temp_items();
        }

        $this->sale_lib->clear_all();
        return $this->reload();
    }

    /**
     * Discards the suspended sale. Used in app/Views/sales/quote.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function getDiscardSuspendedSale(): ResponseInterface|string
    {
        $suspended_id = $this->sale_lib->get_suspended_id();
        $this->sale_lib->clear_all();
        $this->sale->delete_suspended_sale($suspended_id);
        return $this->reload();
    }

    /**
     * Suspend the current sale.
     * If the current sale is already suspended then update the existing suspended sale otherwise create
     * it as a new suspended sale. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface|string
     * @noinspection PhpUnused
     */
    public function postSuspend(): ResponseInterface|string
    {
        $sale_id = $this->sale_lib->get_sale_id();
        $dinner_table = $this->sale_lib->get_dinner_table();
        $cart = $this->sale_lib->get_cart();
        $payments = $this->sale_lib->getPayments();
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $customer_id = $this->sale_lib->get_customer();
        $invoice_number = $this->sale_lib->get_invoice_number();
        $work_order_number = $this->sale_lib->get_work_order_number();
        $quote_number = $this->sale_lib->get_quote_number();
        $sale_type = $this->sale_lib->getSaleType();

        if ($sale_type == '') {
            $sale_type = SALE_TYPE_POS;
        }

        $comment = $this->sale_lib->get_comment();
        $sale_status = SUSPENDED;

        $data = [];
        $sales_taxes = [[], []];

        $saleIdNum = $this->sale->save_value($sale_id, $sale_status, $cart, $customer_id, $employee_id, $comment, $invoice_number, $work_order_number, $quote_number, $sale_type, $payments, $dinner_table, $sales_taxes, $this->sale_lib->getBillDiscountSettings());

        if ($saleIdNum === INSUFFICIENT_GIFTCARD_BALANCE) {
            $data['error'] = lang('Sales.insufficient_giftcard_balance');
        } elseif ($saleIdNum === INSUFFICIENT_REWARD_POINTS) {
            $data['error'] = lang('Sales.insufficient_reward_points');
        } elseif ($saleIdNum === NEW_ENTRY) {
            $data['error'] = lang('Sales.unsuccessfully_suspended_sale');
            $this->sale_lib->clear_all();
        } else {
            $data['success'] = lang('Sales.successfully_suspended_sale');
            $this->sale_lib->clear_all();
        }

        return $this->reload($data);
    }

    /**
     * List suspended sales
     * @return string
     */
    public function getSuspended(): string
    {
        $data = [];
        $customer_id = $this->sale_lib->get_customer();
        $data['suspended_sales'] = $this->sale->get_all_suspended($customer_id);
        return view('sales/suspended', $data);
    }

    /**
     * Unsuspended sales are now left in the tables and are only removed
     * when they are intentionally cancelled. Used in app/Views/sales/suspended.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postUnsuspend(): ResponseInterface|string
    {
        $personId = $this->session->get('person_id');

        if (!$this->employee->has_grant('reports_sales', $personId)) {
            return $this->response->setStatusCode(403)
                ->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        $saleId = $this->request->getPost('suspended_sale_id', FILTER_SANITIZE_NUMBER_INT);

        if ($saleId > 0 && $this->sale->getSaleStatus($saleId) == SUSPENDED) {
            $this->sale_lib->clear_all();
            $this->sale_lib->copy_entire_sale($saleId);
        }

        // Set current register mode to reflect that of unsuspended order type
        $this->change_register_mode($this->sale_lib->getSaleType());

        return $this->reload();
    }

    /**
     * Show Keyboard shortcut modal. Used in app/Views/sales/register.php
     *
     * @return string
     * @noinspection PhpUnused
     */
    public function getSalesKeyboardHelp(): string
    {
        return view('sales/help', [
            'keyboardShortcuts' => $this->sale_lib->getKeyShortcuts()
        ]);
    }

    /**
     * Check the validity of an invoice number. Used in app/Views/sales/form.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postCheckInvoiceNumber(): ResponseInterface
    {
        $sale_id = $this->request->getPost('sale_id', FILTER_SANITIZE_NUMBER_INT);
        $invoice_number = $this->request->getPost('invoice_number', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $exists = !empty($invoice_number) && $this->sale->check_invoice_number_exists($invoice_number, $sale_id);
        return $this->response->setJSON(!$exists ? 'true' : 'false');
    }

    /**
     * @param array $cart
     * @return array
     */
    public function get_filtered(array $cart): array
    {
        $filtered_cart = [];
        foreach ($cart as $id => $item) {
            if ($item['print_option'] == PRINT_ALL) // Always include
            {
                $filtered_cart[$id] = $item;
            } elseif ($item['print_option'] == PRINT_PRICED && $item['price'] != 0)  // Include only if the price is not zero
            {
                $filtered_cart[$id] = $item;
            }
            // print_option 2 is never included
        }

        return $filtered_cart;
    }

    /**
     * Update the item number in the register. Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postChangeItemNumber(): ResponseInterface
    {
        return $this->postChangeItemField('item_number', 'item_number');
    }

    /**
     * Change a given item name. Used in app/Views/sales/register.php.
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postChangeItemName(): ResponseInterface
    {
        return $this->response->setStatusCode(410);
    }

    /**
     * Update the given item description.  Used in app/Views/sales/register.php
     *
     * @return ResponseInterface
     * @noinspection PhpUnused
     */
    public function postChangeItemDescription(): ResponseInterface
    {
        return $this->postChangeItemField('item_description', 'description');
    }

    /**
     * Allowed for a temporary item already in the cart, or when the user holds the items grant.
     */
    private function postChangeItemField(string $requestKey, string $cartField): ResponseInterface
    {
        $itemId = (int) $this->request->getPost('item_id', FILTER_SANITIZE_NUMBER_INT);
        $fieldValue = $this->request->getPost($requestKey, FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $cart = $this->sale_lib->get_cart();
        $line = $this->search_cart_for_item_id($itemId, $cart);
        $itemInfo = $this->item->get_info($itemId);
        $isTempItem = isset($itemInfo->item_type) && (int) $itemInfo->item_type === ITEM_TEMP;

        if (!($isTempItem && $line !== null) && !$this->employee->has_grant('items', $this->employee->get_logged_in_employee_info()->person_id)) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Sales.not_authorized')]);
        }

        if ($cartField === 'item_number') {
            $this->item->update_item_number($itemId, $fieldValue);
        } else {
            $this->item->update_item_description($itemId, $fieldValue);
        }

        if ($line !== null) {
            $cart[$line][$cartField] = $fieldValue;
        }
        $this->sale_lib->set_cart($cart);

        return $this->response->setJSON(['success' => true]);
    }

    /**
     * A line restored from a receipt with a bill discount may only return fewer units at the original terms,
     * so its prorated allocation stays within what the customer was given.
     */
    private function isSmallerRestoredReturn(string $line, string $quantity, string $price, string $discount, ?string $discountType, ?string $discountedTotal): bool
    {
        $item = $this->sale_lib->get_cart()[$line];
        $original = (string) $item['restored_bill_discount']['quantity'];
        $precision = totals_decimals();
        $sign = bccomp($quantity, '0', 8);

        return $sign !== 0
            && $sign === bccomp($original, '0', 8)
            && bccomp(ltrim($quantity, '-'), ltrim($original, '-'), 8) <= 0
            && bccomp($price, (string) $item['price'], $precision) === 0
            && bccomp($discount, (string) $item['discount'], 4) === 0
            && ($discountType === null || (int) $discountType === (int) $item['discount_type'])
            && ($discountedTotal === null || bccomp($discountedTotal, (string) $item['discounted_total'], $precision) === 0);
    }

    /**
     * @param int $search_item_id
     * @param array $shopping_cart
     * @return int|string|null
     */
    public function search_cart_for_item_id(int $searchItemId, array $shoppingCart): int|string|null
    {
        foreach ($shoppingCart as $key => $item) {
            if ((string) $item['item_id'] === (string) $searchItemId) {
                return $key;
            }
        }

        return null;
    }
}
