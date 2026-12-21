<?php

namespace App\Models;

use App\Models\Enums\PurchaseOrderStatus;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;
use Config\OSPOS;

/**
 * Purchase orders and the low-stock list they start from. Quantities are always stock units. What has been
 * received is never stored on the order: it is read from the receivings linked to it, so stock and order
 * progress cannot disagree and deleting a receiving also takes its quantities off the order.
 */
class PurchaseOrder extends Model
{
    private const QUANTITY_SCALE = 3;
    private const LOW_STOCK_SORT = [
        'name'          => 'items.name',
        'item_number'   => 'items.item_number',
        'category'      => 'items.category',
        'company_name'  => 'suppliers.company_name',
        'location_name' => 'stock_locations.location_name',
        'quantity'      => 'item_quantities.quantity',
        'reorder_level' => 'items.reorder_level',
        'cost_price'    => 'items.cost_price',
    ];
    private const ORDER_SORT = [
        'purchase_order_id' => 'purchase_orders.purchase_order_id',
        'company_name'      => 'suppliers.company_name',
        'status'            => 'purchase_orders.status',
        'created_at'        => 'purchase_orders.created_at',
        'sent_at'           => 'purchase_orders.sent_at',
        'line_count'        => 'totals.line_count',
        'total'             => 'totals.total',
    ];

    protected $table         = 'purchase_orders';
    protected $primaryKey    = 'purchase_order_id';
    protected $returnType    = 'array';
    protected $allowedFields = ['supplier_id', 'employee_id', 'status', 'created_at', 'sent_at'];

    /**
     * Reorder level minus stock plus the buffer, never negative. Rounded up to the shop's quantity decimals so
     * a fractional shortfall is still covered.
     */
    public static function suggestQuantity(string $reorderLevel, string $stock, string $buffer, int $decimals): string
    {
        $shortfall = bcadd(bcsub($reorderLevel, $stock, self::QUANTITY_SCALE), $buffer, self::QUANTITY_SCALE);

        if (bccomp($shortfall, '0', self::QUANTITY_SCALE) <= 0) {
            return '0';
        }

        $rounded = bcadd($shortfall, '0', $decimals);

        return bccomp($rounded, $shortfall, self::QUANTITY_SCALE) < 0
            ? bcadd($rounded, bcdiv('1', bcpow('10', (string) $decimals), $decimals), $decimals)
            : $rounded;
    }

    public static function lineKey(int|string $itemId, int|string $locationId): string
    {
        return (int) $itemId . '-' . (int) $locationId;
    }

    /**
     * @param list<int>                                                                             $locationIds
     * @param array{search?: string, supplier_id?: string, category?: string, location_id?: string} $filters
     */
    public function countLowStock(array $locationIds, array $filters = []): int
    {
        return $locationIds === [] ? 0 : $this->lowStockBuilder($locationIds, $filters)->countAllResults();
    }

    /**
     * @param list<int> $locationIds
     */
    public function getLowStock(array $locationIds, array $filters = [], int $limit = 0, int $offset = 0, string $sort = 'name', string $order = 'asc'): array
    {
        if ($locationIds === []) {
            return [];
        }

        $builder = $this->lowStockBuilder($locationIds, $filters);
        $this->selectStockColumns($builder);
        $builder->orderBy(self::LOW_STOCK_SORT[$sort] ?? self::LOW_STOCK_SORT['name'], $order === 'desc' ? 'desc' : 'asc');
        $builder->orderBy('items.item_id', 'asc');
        $builder->orderBy('item_quantities.location_id', 'asc');

        if ($limit > 0) {
            $builder->limit($limit, $offset);
        }

        return array_map($this->withSuggestion(...), $builder->get()->getResultArray());
    }

    /**
     * One item at one location, low or not, in the shape getLowStock() returns.
     */
    public function getStockLine(int $itemId, int $locationId): ?array
    {
        $builder = $this->db->table('items');
        $builder->join('item_quantities', "item_quantities.item_id = items.item_id AND item_quantities.location_id = {$locationId}", 'left');
        $builder->join('suppliers', 'suppliers.person_id = items.supplier_id AND suppliers.deleted = 0', 'left');
        $builder->select('items.item_id, items.name, items.pack_name, items.item_number, items.category, items.cost_price, items.reorder_level');
        $builder->select('item_quantities.quantity, suppliers.person_id AS supplier_id, suppliers.company_name');
        $builder->where('items.item_id', $itemId);
        $builder->where('items.deleted', 0);
        $builder->where('items.stock_type', HAS_STOCK);
        $row = $builder->get()->getRowArray();

        if ($row === null) {
            return null;
        }

        $row['location_id'] = $locationId;
        $row['quantity'] ??= '0';

        return $this->withSuggestion($row);
    }

    /**
     * Suppliers and categories that have something on the low-stock list, for its filters.
     *
     * @param list<int> $locationIds
     *
     * @return array{suppliers: array<int, string>, categories: list<string>}
     */
    public function getLowStockFilterOptions(array $locationIds): array
    {
        $suppliers  = [];
        $categories = [];

        if ($locationIds !== []) {
            $builder = $this->lowStockBuilder($locationIds, []);
            $builder->select('items.category, suppliers.person_id AS supplier_id, suppliers.company_name')->distinct();

            foreach ($builder->get()->getResultArray() as $row) {
                $categories[] = $row['category'];
                if ($row['supplier_id'] !== null) {
                    $suppliers[(int) $row['supplier_id']] = html_entity_decode($row['company_name']);
                }
            }
            $categories = array_unique($categories);
            natcasesort($suppliers);
            natcasesort($categories);
        }

        return ['suppliers' => $suppliers, 'categories' => array_values($categories)];
    }

    /**
     * What drafts and open orders still have to bring in, by line key.
     *
     * @param list<int|string> $itemIds
     *
     * @return array<string, string>
     */
    public function getOnOrder(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        $lines = $this->db->table('purchase_orders_items')
            ->select('purchase_orders_items.*')
            ->join('purchase_orders', 'purchase_orders.purchase_order_id = purchase_orders_items.purchase_order_id')
            ->whereIn('purchase_orders.status', $this->statusValues([PurchaseOrderStatus::Draft, ...PurchaseOrderStatus::open()]))
            ->whereIn('purchase_orders_items.item_id', $itemIds)
            ->get()->getResultArray();
        $received = $this->getReceivedQuantities(array_column($lines, 'purchase_order_id'));
        $onOrder  = [];

        foreach ($lines as $line) {
            $key         = self::lineKey($line['item_id'], $line['location_id']);
            $outstanding = $this->outstanding($line['quantity'], $received[(int) $line['purchase_order_id']][$key] ?? '0');

            $onOrder[$key] = bcadd($onOrder[$key] ?? '0', $outstanding, self::QUANTITY_SCALE);
        }

        return $onOrder;
    }

    /**
     * Creates one draft per supplier from the low-stock list.
     *
     * @param list<int>         $locationIds
     * @param list<string>|null $lineKeys    Selected rows; null takes every row that matches the filters
     *
     * @return array{order_ids: list<int>, without_supplier: int, nothing_to_order: int}
     */
    public function createDrafts(int $employeeId, array $locationIds, ?array $lineKeys, array $filters = []): array
    {
        $result     = ['order_ids' => [], 'without_supplier' => 0, 'nothing_to_order' => 0];
        $bySupplier = [];

        foreach ($this->getLowStock($locationIds, $filters) as $row) {
            if ($lineKeys !== null && ! in_array($row['id'], $lineKeys, true)) {
                continue;
            }
            if ($row['supplier_id'] === null) {
                $result['without_supplier']++;
            } elseif (bccomp($row['suggested'], '0', self::QUANTITY_SCALE) <= 0) {
                $result['nothing_to_order']++;
            } else {
                $bySupplier[(int) $row['supplier_id']][] = ['quantity' => $row['suggested']] + $row;
            }
        }

        $this->db->transStart();

        foreach ($bySupplier as $supplierId => $lines) {
            $this->db->table('purchase_orders')->insert([
                'supplier_id' => $supplierId,
                'employee_id' => $employeeId,
                'status'      => PurchaseOrderStatus::Draft->value,
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
            $orderId = (int) $this->db->insertID();
            $this->insertLines($orderId, $lines);
            $result['order_ids'][] = $orderId;
        }

        $this->db->transComplete();

        if (! $this->db->transStatus()) {
            $result['order_ids'] = [];
        }

        return $result;
    }

    /**
     * @param list<int>                                     $locationIds
     * @param array{search?: string, status?: list<string>} $filters
     */
    public function countOrders(array $locationIds, array $filters = []): int
    {
        return $this->orderBuilder($locationIds, $filters)->countAllResults();
    }

    /**
     * @param list<int> $locationIds
     */
    public function getOrders(array $locationIds, array $filters = [], int $limit = 0, int $offset = 0, string $sort = 'purchase_order_id', string $order = 'desc'): array
    {
        $lines   = $this->db->prefixTable('purchase_orders_items');
        $builder = $this->orderBuilder($locationIds, $filters);
        $builder->select('purchase_orders.*, suppliers.company_name, totals.line_count, totals.total');
        $builder->join(
            "(SELECT purchase_order_id, COUNT(*) AS line_count, SUM(quantity * cost_price) AS total FROM {$lines} GROUP BY purchase_order_id) AS totals",
            'totals.purchase_order_id = purchase_orders.purchase_order_id',
            'left',
        );
        $builder->orderBy(self::ORDER_SORT[$sort] ?? self::ORDER_SORT['purchase_order_id'], $order === 'asc' ? 'asc' : 'desc');
        $builder->orderBy('purchase_orders.purchase_order_id', 'desc');

        if ($limit > 0) {
            $builder->limit($limit, $offset);
        }

        return array_map(static fn (array $row): array => ['company_name' => html_entity_decode($row['company_name'] ?? '')] + $row, $builder->get()->getResultArray());
    }

    /**
     * An order with its lines, or null when it does not exist or has a line at a location outside the list.
     *
     * @param list<int> $locationIds
     */
    public function getOrder(int $orderId, array $locationIds): ?array
    {
        $builder = $this->orderBuilder($locationIds, []);
        $builder->select('purchase_orders.*, suppliers.company_name');
        $builder->where('purchase_orders.purchase_order_id', $orderId);
        $order = $builder->get()->getRowArray();

        if ($order === null) {
            return null;
        }

        $order['company_name'] = html_entity_decode($order['company_name'] ?? '');
        $order['lines']        = $this->getLines($orderId);
        $order['total']        = '0';

        foreach ($order['lines'] as $line) {
            $order['total'] = bcadd($order['total'], bcmul($line['quantity'], $line['cost_price'], 5), 5);
        }

        return $order;
    }

    /**
     * Lines with the received and outstanding quantity of each.
     */
    public function getLines(int $orderId): array
    {
        $rows = $this->db->table('purchase_orders_items')
            ->select('purchase_orders_items.*, items.name, items.pack_name, items.item_number, stock_locations.location_name')
            ->join('items', 'items.item_id = purchase_orders_items.item_id')
            ->join('stock_locations', 'stock_locations.location_id = purchase_orders_items.location_id')
            ->where('purchase_orders_items.purchase_order_id', $orderId)
            ->orderBy('items.name', 'asc')
            ->orderBy('items.item_id', 'asc')
            ->orderBy('purchase_orders_items.location_id', 'asc')
            ->get()->getResultArray();
        $received = $this->getReceivedQuantities([$orderId])[$orderId] ?? [];

        return array_map(function (array $line) use ($received): array {
            $line['id']          = self::lineKey($line['item_id'], $line['location_id']);
            $line['name']        = $this->itemLabel($line);
            $line['received']    = $received[$line['id']] ?? '0';
            $line['outstanding'] = $this->outstanding($line['quantity'], $line['received']);

            return $line;
        }, $rows);
    }

    /**
     * Receivings booked against the order, oldest first.
     */
    public function getReceivings(int $orderId): array
    {
        return $this->db->table('receivings')
            ->select('receiving_id, receiving_time, reference')
            ->where('purchase_order_id', $orderId)
            ->orderBy('receiving_id', 'asc')
            ->get()->getResultArray();
    }

    /**
     * Open orders whose every line is at one of the locations, for the picker in Receivings.
     *
     * @param list<int> $locationIds
     */
    public function getOpenOrders(array $locationIds): array
    {
        return $this->getOrders($locationIds, ['status' => $this->statusValues(PurchaseOrderStatus::open())], 0, 0, 'purchase_order_id', 'asc');
    }

    /**
     * Replaces the lines of a draft.
     *
     * @param list<array{item_id: int, location_id: int, quantity: string, cost_price: string}> $lines
     */
    public function saveLines(int $orderId, array $lines): bool
    {
        $this->db->transStart();
        $isDraft = $this->lockStatus($orderId) === PurchaseOrderStatus::Draft;

        if ($isDraft) {
            $this->db->table('purchase_orders_items')->where('purchase_order_id', $orderId)->delete();
            $this->insertLines($orderId, $lines);
        }

        $this->db->transComplete();

        return $isDraft && $this->db->transStatus();
    }

    /**
     * Marks a draft as sent. An empty draft stays a draft.
     */
    public function markSent(int $orderId): bool
    {
        $hasLines = $this->db->table('purchase_orders_items')->where('purchase_order_id', $orderId)->countAllResults() > 0;

        return $hasLines && $this->changeStatus($orderId, PurchaseOrderStatus::Sent, [PurchaseOrderStatus::Draft], ['sent_at' => date('Y-m-d H:i:s')]);
    }

    public function cancel(int $orderId): bool
    {
        return $this->changeStatus($orderId, PurchaseOrderStatus::Cancelled, PurchaseOrderStatus::cases());
    }

    /**
     * Reads the status under a row lock, so two tills receiving the same order wait for each other. Call it
     * inside a transaction.
     */
    public function lockStatus(int $orderId): ?PurchaseOrderStatus
    {
        $orders = $this->db->prefixTable('purchase_orders');
        $row    = $this->db->query("SELECT status FROM {$orders} WHERE purchase_order_id = ? FOR UPDATE", [$orderId])->getRow();

        return $row === null ? null : PurchaseOrderStatus::from($row->status);
    }

    /**
     * Brings the status in line with the receivings linked to the order. Drafts and cancelled orders stay as they are.
     */
    public function refreshStatus(int $orderId): void
    {
        $this->db->transStart();
        $status = $this->lockStatus($orderId);

        if ($status !== null && ! in_array($status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::Cancelled], true)) {
            $anyReceived = false;
            $complete    = true;

            foreach ($this->getLines($orderId) as $line) {
                $anyReceived = $anyReceived || bccomp($line['received'], '0', self::QUANTITY_SCALE) > 0;
                $complete    = $complete && bccomp($line['outstanding'], '0', self::QUANTITY_SCALE) === 0;
            }

            $next = match (true) {
                $complete    => PurchaseOrderStatus::Received,
                $anyReceived => PurchaseOrderStatus::PartiallyReceived,
                default      => PurchaseOrderStatus::Sent,
            };

            if ($next !== $status) {
                $this->changeStatus($orderId, $next, [$status]);
            }
        }

        $this->db->transComplete();
    }

    /**
     * Compares a receiving cart with what the order still expects. An item or location that is not on the order
     * counts as fully over.
     *
     * @return list<array{name: string, location: string, outstanding: string, receiving: string}>
     */
    public function getOverReceipts(int $orderId, array $cart): array
    {
        $outstanding = array_column($this->getLines($orderId), 'outstanding', 'id');
        $receiving   = [];

        foreach ($cart as $line) {
            $key      = self::lineKey($line['item_id'], $line['item_location']);
            $packSize = (float) $line['receiving_quantity'] === 0.0 ? 1.0 : (float) $line['receiving_quantity'];

            $receiving[$key] ??= ['name' => $line['name'], 'location' => $line['stock_name'], 'outstanding' => $outstanding[$key] ?? '0', 'receiving' => '0'];
            $receiving[$key]['receiving'] = bcadd($receiving[$key]['receiving'], sprintf('%.3F', (float) $line['quantity'] * $packSize), self::QUANTITY_SCALE);
        }

        return array_values(array_filter(
            $receiving,
            static fn (array $line): bool => bccomp($line['receiving'], $line['outstanding'], self::QUANTITY_SCALE) > 0,
        ));
    }

    /**
     * @param list<PurchaseOrderStatus> $from
     */
    private function changeStatus(int $orderId, PurchaseOrderStatus $next, array $from, array $extra = []): bool
    {
        $from = array_filter($from, static fn (PurchaseOrderStatus $status): bool => $status->canBecome($next));

        $this->db->table('purchase_orders')
            ->where('purchase_order_id', $orderId)
            ->whereIn('status', $this->statusValues($from))
            ->update(['status' => $next->value] + $extra);

        return $this->db->affectedRows() === 1;
    }

    /**
     * @param list<PurchaseOrderStatus> $statuses
     *
     * @return list<string>
     */
    private function statusValues(array $statuses): array
    {
        return array_map(static fn (PurchaseOrderStatus $status): string => $status->value, array_values($statuses));
    }

    private function insertLines(int $orderId, array $lines): void
    {
        if ($lines === []) {
            return;
        }

        $this->db->table('purchase_orders_items')->insertBatch(array_map(static fn (array $line): array => [
            'purchase_order_id' => $orderId,
            'item_id'           => $line['item_id'],
            'location_id'       => $line['location_id'],
            'quantity'          => $line['quantity'],
            'cost_price'        => $line['cost_price'],
        ], $lines));
    }

    /**
     * Stock units received per order and line key.
     *
     * @param list<int|string> $orderIds
     *
     * @return array<int, array<string, string>>
     */
    private function getReceivedQuantities(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $lines = $this->db->prefixTable('receivings_items');
        // Receiving::save_value() counts a pack size of zero as one.
        $units = "{$lines}.quantity_purchased * IF({$lines}.receiving_quantity = 0, 1, {$lines}.receiving_quantity)";
        $rows  = $this->db->table('receivings_items')
            ->select('receivings.purchase_order_id, receivings_items.item_id, receivings_items.item_location')
            ->select("SUM({$units}) AS received", false)
            ->join('receivings', 'receivings.receiving_id = receivings_items.receiving_id')
            ->whereIn('receivings.purchase_order_id', array_values(array_unique($orderIds)))
            ->groupBy(['receivings.purchase_order_id', 'receivings_items.item_id', 'receivings_items.item_location'])
            ->get()->getResultArray();
        $received = [];

        foreach ($rows as $row) {
            $received[(int) $row['purchase_order_id']][self::lineKey($row['item_id'], $row['item_location'])] = bcadd($row['received'], '0', self::QUANTITY_SCALE);
        }

        return $received;
    }

    private function outstanding(string $ordered, string $received): string
    {
        $outstanding = bcsub($ordered, $received, self::QUANTITY_SCALE);

        return bccomp($outstanding, '0', self::QUANTITY_SCALE) > 0 ? $outstanding : '0';
    }

    /**
     * Same rule as the Low Inventory report: stocked, not deleted, at or below the reorder level.
     */
    private function lowStockBuilder(array $locationIds, array $filters): BaseBuilder
    {
        $prefix  = $this->db->getPrefix();
        $builder = $this->db->table('item_quantities');
        $builder->join('items', 'items.item_id = item_quantities.item_id');
        $builder->join('stock_locations', 'stock_locations.location_id = item_quantities.location_id');
        $builder->join('suppliers', 'suppliers.person_id = items.supplier_id AND suppliers.deleted = 0', 'left');
        $builder->where('items.deleted', 0);
        $builder->where('items.stock_type', HAS_STOCK);
        $builder->where('stock_locations.deleted', 0);
        $builder->where("{$prefix}item_quantities.quantity <= {$prefix}items.reorder_level", null, false);
        $builder->whereIn('item_quantities.location_id', $locationIds);

        if (($filters['search'] ?? '') !== '') {
            $builder->groupStart();
            $builder->like('items.name', $filters['search']);
            $builder->orLike('items.item_number', $filters['search']);
            $builder->groupEnd();
        }
        if (($filters['category'] ?? '') !== '') {
            $builder->where('items.category', $filters['category']);
        }
        if (($filters['location_id'] ?? '') !== '') {
            $builder->where('item_quantities.location_id', (int) $filters['location_id']);
        }
        if (($filters['supplier_id'] ?? '') === 'none') {
            $builder->where('suppliers.person_id', null);
        } elseif (($filters['supplier_id'] ?? '') !== '') {
            $builder->where('suppliers.person_id', (int) $filters['supplier_id']);
        }

        return $builder;
    }

    private function selectStockColumns(BaseBuilder $builder): void
    {
        $builder->select('items.item_id, items.name, items.pack_name, items.item_number, items.category, items.cost_price, items.reorder_level');
        $builder->select('item_quantities.quantity, item_quantities.location_id, stock_locations.location_name');
        $builder->select('suppliers.person_id AS supplier_id, suppliers.company_name');
    }

    private function withSuggestion(array $row): array
    {
        $buffer = (string) (config(OSPOS::class)->settings['purchase_order_buffer'] ?? '0');

        $row['id']           = self::lineKey($row['item_id'], $row['location_id']);
        $row['name']         = $this->itemLabel($row);
        $row['company_name'] = html_entity_decode($row['company_name'] ?? '');
        $row['suggested']    = self::suggestQuantity($row['reorder_level'], $row['quantity'], is_numeric($buffer) ? $buffer : '0', (int) quantity_decimals());

        return $row;
    }

    private function itemLabel(array $row): string
    {
        return empty(config(OSPOS::class)->settings['multi_pack_enabled']) ? $row['name'] : $row['name'] . NAME_SEPARATOR . $row['pack_name'];
    }

    private function orderBuilder(array $locationIds, array $filters): BaseBuilder
    {
        $prefix  = $this->db->getPrefix();
        $allowed = $locationIds === [] ? '0' : implode(',', array_map(intval(...), $locationIds));
        $builder = $this->db->table('purchase_orders');
        $builder->join('suppliers', 'suppliers.person_id = purchase_orders.supplier_id');
        $builder->where("NOT EXISTS (SELECT 1 FROM {$prefix}purchase_orders_items AS hidden_lines
            WHERE hidden_lines.purchase_order_id = {$prefix}purchase_orders.purchase_order_id AND hidden_lines.location_id NOT IN ({$allowed}))", null, false);

        if (($filters['status'] ?? []) !== []) {
            $builder->whereIn('purchase_orders.status', $filters['status']);
        }
        if (($filters['search'] ?? '') !== '') {
            $builder->groupStart();
            $builder->like('suppliers.company_name', $filters['search']);
            if (preg_match('/^\D*(\d+)\s*$/', $filters['search'], $matches) === 1) {
                $builder->orWhere('purchase_orders.purchase_order_id', (int) $matches[1]);
            }
            $builder->groupEnd();
        }

        return $builder;
    }
}
