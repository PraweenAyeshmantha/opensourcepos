<?php

namespace App\Controllers;

use App\Libraries\Email_lib;
use App\Models\Enums\PurchaseOrderStatus;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\Stock_location;
use App\Models\Supplier;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;

class Purchase_orders extends Secure_Controller
{
    private PurchaseOrder $purchaseOrder;
    private array $config;

    /**
     * @var list<int> Locations this employee may order for
     */
    private array $locationIds;

    public function __construct()
    {
        parent::__construct('purchase_orders');

        // Secure_Controller also accepts location grants without the module's own grant.
        if (! $this->employee->has_grant('purchase_orders', (int) $this->session->get('person_id'))) {
            throw new RedirectException('no_access/purchase_orders');
        }

        $this->purchaseOrder = model(PurchaseOrder::class);
        $this->config        = config(OSPOS::class)->settings;
        $this->locationIds   = array_keys(model(Stock_location::class)->get_allowed_locations('purchase_orders'));
    }

    public function getIndex(): string
    {
        return view('purchase_orders/manage', [
            'table_headers'   => transform_headers($this->orderHeaders(), true, false),
            'statuses'        => PurchaseOrderStatus::cases(),
            'low_stock_count' => $this->purchaseOrder->countLowStock($this->locationIds),
        ]);
    }

    public function getSearch(): ResponseInterface
    {
        $filters = [
            'search' => trim((string) $this->request->getGet('search')),
            'status' => array_values(array_intersect(
                array_map(static fn (PurchaseOrderStatus $status): string => $status->value, PurchaseOrderStatus::cases()),
                (array) $this->request->getGet('status'),
            )),
        ];
        $sort = $this->sanitizeSortColumn($this->orderHeaders(), $this->request->getGet('sort'), 'purchase_order_id');
        $rows = $this->purchaseOrder->getOrders(
            $this->locationIds,
            $filters,
            (int) $this->request->getGet('limit'),
            (int) $this->request->getGet('offset'),
            $sort,
            (string) $this->request->getGet('order') ?: 'desc',
        );

        return $this->response->setJSON([
            'total' => $this->purchaseOrder->countOrders($this->locationIds, $filters),
            'rows'  => array_map(static fn (array $row): array => [
                'purchase_order_id' => $row['purchase_order_id'],
                'company_name'      => $row['company_name'],
                'status'            => PurchaseOrderStatus::from($row['status'])->label(),
                'status_class'      => PurchaseOrderStatus::from($row['status'])->tagClass(),
                'created_at'        => to_datetime(strtotime($row['created_at'])),
                'sent_at'           => $row['sent_at'] === null ? '' : to_datetime(strtotime($row['sent_at'])),
                'line_count'        => $row['line_count'] ?? 0,
                'total'             => to_currency($row['total'] ?? '0'),
            ], $rows),
        ]);
    }

    /**
     * The low-stock page. bootstrap-table asks for its rows at <page>/search, which routes back here.
     */
    public function getLowStock(string $section = ''): ResponseInterface|string
    {
        if ($section === 'search') {
            return $this->searchLowStock();
        }

        return view('purchase_orders/low_stock', [
            'table_headers'   => transform_headers($this->lowStockHeaders(), false, false),
            'stock_locations' => model(Stock_location::class)->get_allowed_locations('purchase_orders'),
            'filter_options'  => $this->purchaseOrder->getLowStockFilterOptions($this->locationIds),
        ]);
    }

    public function postCreateDrafts(): ResponseInterface
    {
        $lineKeys = $this->request->getPost('ids');
        $result   = $this->purchaseOrder->createDrafts(
            (int) $this->session->get('person_id'),
            $this->locationIds,
            is_array($lineKeys) ? array_map(strval(...), $lineKeys) : null,
            $this->lowStockFilters($this->request->getPost(['search', 'supplier_id', 'category', 'location_id'])),
        );
        $created = count($result['order_ids']);
        $notes   = [];

        if ($created > 0) {
            $notes[] = lang('Purchase_orders.drafts_created', [$created]);
        }
        if ($result['without_supplier'] > 0) {
            $notes[] = lang('Purchase_orders.skipped_without_supplier', [$result['without_supplier']]);
        }
        if ($result['nothing_to_order'] > 0) {
            $notes[] = lang('Purchase_orders.skipped_nothing_to_order', [$result['nothing_to_order']]);
        }

        $message = $notes === [] ? lang('Purchase_orders.no_drafts_created') : implode(' ', $notes);

        if ($created > 0) {
            $this->session->setFlashdata('success', $message);
        }

        return $this->response->setJSON([
            'success' => $created > 0,
            'message' => $message,
            'url'     => site_url($created === 1 ? 'purchase_orders/view/' . $result['order_ids'][0] : 'purchase_orders'),
        ]);
    }

    public function getView(int $orderId = NEW_ENTRY): string
    {
        return $this->renderOrder($this->findOrder($orderId));
    }

    /**
     * Saves a draft's lines and, when asked, sends it in the same step so that no edit is left behind.
     */
    public function postSave(int $orderId = NEW_ENTRY): ResponseInterface
    {
        $order = $this->findOrder($orderId);

        if ($order['status'] !== PurchaseOrderStatus::Draft->value) {
            return $this->backToOrder($orderId, 'error', lang('Purchase_orders.not_a_draft'));
        }

        [$lines, $error] = $this->readPostedLines($order);

        if ($error !== null) {
            return $this->response->setBody($this->renderOrder(['lines' => $lines] + $order, $error));
        }
        if (! $this->purchaseOrder->saveLines($orderId, $lines)) {
            return $this->backToOrder($orderId, 'error', lang('Purchase_orders.save_failed'));
        }

        return match ($this->request->getPost('next')) {
            'email' => $this->emailOrder($orderId),
            'sent'  => $this->purchaseOrder->markSent($orderId)
                ? $this->backToOrder($orderId, 'success', lang('Purchase_orders.marked_sent'))
                : $this->backToOrder($orderId, 'error', lang('Purchase_orders.no_lines')),
            default => $this->backToOrder($orderId, 'success', lang('Purchase_orders.saved')),
        };
    }

    /**
     * Sends an order that is already open again. Drafts are emailed through postSave().
     */
    public function postEmail(int $orderId): RedirectResponse
    {
        $order = $this->findOrder($orderId);

        if (! PurchaseOrderStatus::from($order['status'])->isOpen()) {
            return $this->backToOrder($orderId, 'error', lang('Purchase_orders.not_open'));
        }

        return $this->emailOrder($orderId);
    }

    public function postCancel(int $orderId): RedirectResponse
    {
        $this->findOrder($orderId);

        return $this->purchaseOrder->cancel($orderId)
            ? $this->backToOrder($orderId, 'success', lang('Purchase_orders.cancelled'))
            : $this->backToOrder($orderId, 'error', lang('Purchase_orders.cannot_cancel'));
    }

    /**
     * Print view: the same sheet the supplier gets as a PDF.
     */
    public function getDocument(int $orderId): string
    {
        return view('purchase_orders/document', $this->documentData($this->findOrder($orderId)) + ['printable' => true]);
    }

    public function getPdf(int $orderId): ResponseInterface
    {
        $order = $this->findOrder($orderId);

        return $this->response
            ->setContentType('application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="PO-' . $orderId . '.pdf"')
            ->setBody($this->renderPdf($order));
    }

    public function getItemSearch(): ResponseInterface
    {
        $filters = ['search_custom' => false, 'is_deleted' => false];

        return $this->response->setJSON(model(Item::class)->get_stock_search_suggestions((string) $this->request->getGet('term'), $filters, true));
    }

    /**
     * What a new line in a draft starts with.
     */
    public function getLineInfo(int $itemId, int $locationId): ResponseInterface
    {
        $line = in_array($locationId, $this->locationIds, true) ? $this->purchaseOrder->getStockLine($itemId, $locationId) : null;

        if ($line === null) {
            return $this->response->setJSON(['success' => false, 'message' => lang('Purchase_orders.item_not_available')]);
        }

        return $this->response->setJSON([
            'success'     => true,
            'id'          => $line['id'],
            'item_id'     => (int) $line['item_id'],
            'location_id' => $locationId,
            'name'        => $line['name'],
            'item_number' => (string) $line['item_number'],
            'quantity'    => to_quantity_decimals($line['suggested'] === '0' ? '1' : $line['suggested']),
            'cost_price'  => to_currency_no_money($line['cost_price']),
        ]);
    }

    private function searchLowStock(): ResponseInterface
    {
        $filters = $this->lowStockFilters($this->request->getGet(['search', 'supplier_id', 'category', 'location_id']));
        $rows    = $this->purchaseOrder->getLowStock(
            $this->locationIds,
            $filters,
            (int) $this->request->getGet('limit'),
            (int) $this->request->getGet('offset'),
            $this->sanitizeSortColumn($this->lowStockHeaders(), $this->request->getGet('sort'), 'name'),
            (string) $this->request->getGet('order'),
        );
        $onOrder = $this->purchaseOrder->getOnOrder(array_column($rows, 'item_id'));

        return $this->response->setJSON([
            'total' => $this->purchaseOrder->countLowStock($this->locationIds, $filters),
            'rows'  => array_map(static fn (array $row): array => [
                'id'            => $row['id'],
                'name'          => $row['name'],
                'item_number'   => $row['item_number'],
                'category'      => $row['category'],
                'company_name'  => $row['company_name'],
                'location_name' => $row['location_name'],
                'quantity'      => to_quantity_decimals($row['quantity']),
                'reorder_level' => to_quantity_decimals($row['reorder_level']),
                'on_order'      => isset($onOrder[$row['id']]) ? to_quantity_decimals($onOrder[$row['id']]) : '',
                'suggested'     => to_quantity_decimals($row['suggested']),
                'cost_price'    => to_currency($row['cost_price']),
            ], $rows),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function lowStockFilters(array $input): array
    {
        return array_map(static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '', $input);
    }

    private function orderHeaders(): array
    {
        return [
            ['purchase_order_id' => lang('Purchase_orders.number')],
            ['company_name' => lang('Suppliers.supplier')],
            ['status' => lang('Purchase_orders.status')],
            ['created_at' => lang('Purchase_orders.created_at')],
            ['sent_at' => lang('Purchase_orders.sent_at')],
            ['line_count' => lang('Purchase_orders.lines')],
            ['total' => lang('Purchase_orders.total')],
        ];
    }

    private function lowStockHeaders(): array
    {
        return [
            ['name' => lang('Items.name')],
            ['item_number' => lang('Items.item_number')],
            ['category' => lang('Items.category')],
            ['company_name' => lang('Suppliers.supplier')],
            ['location_name' => lang('Purchase_orders.location')],
            ['quantity' => lang('Purchase_orders.in_stock')],
            ['reorder_level' => lang('Items.reorder_level')],
            ['on_order' => lang('Purchase_orders.on_order'), 'sortable' => false],
            ['suggested' => lang('Purchase_orders.suggested'), 'sortable' => false],
            ['cost_price' => lang('Items.cost_price')],
        ];
    }

    private function findOrder(int $orderId): array
    {
        return $this->purchaseOrder->getOrder($orderId, $this->locationIds) ?? throw PageNotFoundException::forPageNotFound();
    }

    private function renderOrder(array $order, ?string $error = null): string
    {
        $status    = PurchaseOrderStatus::from($order['status']);
        $personId  = (int) $this->session->get('person_id');
        $locations = model(Stock_location::class);

        return view('purchase_orders/view', [
            'order'           => $order,
            'status'          => $status,
            'error'           => $error ?? $this->session->getFlashdata('error'),
            'success'         => $this->session->getFlashdata('success'),
            'created_by'      => $this->employeeName((int) $order['employee_id']),
            'supplier_email'  => model(Supplier::class)->get_info((int) $order['supplier_id'])->email,
            'receivings'      => $this->purchaseOrder->getReceivings((int) $order['purchase_order_id']),
            'stock_locations' => $locations->get_allowed_locations('purchase_orders'),
            'can_receive'     => $status->isOpen()
                && $this->employee->has_grant('receivings', $personId)
                && array_diff(array_column($order['lines'], 'location_id'), array_keys($locations->get_allowed_locations('receivings'))) === [],
            'receiving_in_progress' => ! empty($this->session->get('recv_cart')),
        ]);
    }

    /**
     * @return array{0: array, 1: ?string} The lines and the first problem found. On a problem the lines carry
     *                                     what was typed, so the form can show it again.
     */
    private function readPostedLines(array $order): array
    {
        $posted      = $this->request->getPost('lines');
        $onOrder     = array_column($order['lines'], null, 'id');
        $lines       = [];
        $error       = null;
        $postedLines = is_array($posted) ? array_filter($posted, is_array(...)) : [];

        foreach ($postedLines as $postedLine) {
            $itemId     = (int) ($postedLine['item_id'] ?? 0);
            $locationId = (int) ($postedLine['location_id'] ?? 0);
            $key        = PurchaseOrder::lineKey($itemId, $locationId);

            // An item deleted since the draft was made may stay on it; a new line must be a current item.
            $known = $onOrder[$key] ?? (in_array($locationId, $this->locationIds, true) ? $this->purchaseOrder->getStockLine($itemId, $locationId) : null);

            if ($known === null || isset($lines[$key])) {
                $error ??= lang('Purchase_orders.item_not_available');

                continue;
            }

            $quantityInput = trim((string) ($postedLine['quantity'] ?? ''));
            $costInput     = trim((string) ($postedLine['cost_price'] ?? ''));
            $quantity      = parse_quantity($quantityInput);
            $cost          = parse_decimals($costInput);

            if (! is_numeric($quantity) || round((float) $quantity, (int) quantity_decimals()) <= 0) {
                $error ??= lang('Purchase_orders.invalid_quantity', [$known['name']]);
            }
            if (! is_numeric($cost) || $cost < 0) {
                $error ??= lang('Purchase_orders.invalid_cost', [$known['name']]);
            }

            $lines[$key] = [
                'id'             => $key,
                'item_id'        => $itemId,
                'location_id'    => $locationId,
                'name'           => $known['name'],
                'item_number'    => $known['item_number'],
                'quantity'       => sprintf('%.3F', round((float) $quantity, (int) quantity_decimals())),
                'cost_price'     => sprintf('%.2F', (float) $cost),
                'quantity_input' => $quantityInput,
                'cost_input'     => $costInput,
            ];
        }

        return [array_values($lines), $error];
    }

    private function emailOrder(int $orderId): RedirectResponse
    {
        $order = $this->findOrder($orderId);
        $email = (string) model(Supplier::class)->get_info((int) $order['supplier_id'])->email;

        if ($order['lines'] === []) {
            return $this->backToOrder($orderId, 'error', lang('Purchase_orders.no_lines'));
        }
        if ($email === '') {
            return $this->backToOrder($orderId, 'error', lang('Purchase_orders.no_supplier_email'));
        }
        if (! $this->sendDocument($order, $email)) {
            return $this->backToOrder($orderId, 'error', lang('Purchase_orders.email_failed', [$email]));
        }

        $this->purchaseOrder->markSent($orderId);

        return $this->backToOrder($orderId, 'success', lang('Purchase_orders.email_sent', [$email]));
    }

    private function sendDocument(array $order, string $email): bool
    {
        // The file name is what the supplier sees, so uniqueness comes from the directory.
        $directory = sys_get_temp_dir() . '/' . uniqid('ospos-po-', true);
        $filename  = $directory . '/PO-' . $order['purchase_order_id'] . '.pdf';

        if (! mkdir($directory, 0700)) {
            return false;
        }

        try {
            // A draft becomes sent by this email, so the supplier's copy must not say draft.
            $sentOrder = ['status' => PurchaseOrderStatus::Sent->value] + $order;
            if (file_put_contents($filename, $this->renderPdf($sentOrder)) === false) {
                return false;
            }

            $subject = lang('Purchase_orders.email_subject', [$order['purchase_order_id'], $this->config['company']]);
            $message = nl2br(esc(lang('Purchase_orders.email_message', [$order['purchase_order_id'], $this->config['company']])));

            return (new Email_lib())->sendEmail($email, $subject, $message, $filename);
        } finally {
            if (is_file($filename)) {
                unlink($filename);
            }
            rmdir($directory);
        }
    }

    private function renderPdf(array $order): string
    {
        helper('dompdf');

        return create_pdf(view('purchase_orders/document', $this->documentData($order) + ['printable' => false]));
    }

    private function documentData(array $order): array
    {
        $supplier = model(Supplier::class)->get_info((int) $order['supplier_id']);
        $lines    = [
            trim("{$supplier->first_name} {$supplier->last_name}"),
            $supplier->address_1,
            $supplier->address_2,
            trim("{$supplier->zip} {$supplier->city}"),
            $supplier->phone_number,
            $supplier->email,
        ];

        return [
            'order'          => $order,
            'status'         => PurchaseOrderStatus::from($order['status']),
            'supplier_lines' => array_map(html_entity_decode(...), array_filter($lines)),
            'show_locations' => count(array_unique(array_column($order['lines'], 'location_id'))) > 1,
            'logo'           => (new Email_lib())->buildLogoImgTag(),
            'config'         => $this->config,
        ];
    }

    private function employeeName(int $employeeId): string
    {
        $employee = $this->employee->get_info($employeeId);

        return trim("{$employee->first_name} {$employee->last_name}");
    }

    private function backToOrder(int $orderId, string $type, string $message): RedirectResponse
    {
        return redirect()->to("purchase_orders/view/{$orderId}")->with($type, $message);
    }
}
