<?php

namespace App\Models;

use App\Libraries\OfflinePriceList;
use App\Libraries\OfflineSaleReader;
use App\Libraries\OfflineSigner;
use App\Libraries\Token_lib;
use CodeIgniter\Model;
use Config\OSPOS;
use RuntimeException;
use Throwable;

/**
 * Sales made while a computer was offline. The customer has already paid, so a sale is never refused for its content:
 * it is saved as it happened and flagged, or held here with everything that was sent when it cannot become a sale.
 */
class OfflineSale extends Model
{
    // What the computer is told. Only "refused" means that it must keep its copy.
    public const SAVED   = 'saved';
    public const HELD    = 'held';
    public const REFUSED = 'refused';

    // Why somebody should look at a saved sale.
    public const FLAG_PRICE       = 'price';     // A price, discount or tax that CloudPOS did not issue, or not recently
    public const FLAG_TOTAL       = 'total';     // The customer paid a different amount than the server calculates
    public const FLAG_STOCK       = 'stock';     // Stock went below zero
    public const FLAG_CLOCK       = 'clock';     // The sale time was impossible and had to be moved
    public const FLAG_PASS        = 'pass';      // No valid pass for that time
    public const FLAG_NUMBER      = 'number';    // The receipt number is not from this computer, or was used before
    public const FLAG_DEVICE      = 'device';    // The computer was removed
    public const FLAG_DUPLICATE   = 'duplicate'; // The same sale had already been completed online
    private const MAX_BYTES       = 200_000;
    private const CLOCK_TOLERANCE = 60;

    protected $table      = 'offline_sales';
    protected $primaryKey = 'offline_sale_id';

    /**
     * @param object $device   row of offline_devices
     * @param array  $sale     see OfflineSaleReader
     * @param int    $senderId the employee signed in while sending, who need not be the cashier
     *
     * @return array{status: string, sale_id: int|null, flags: list<string>, reason: string|null}
     */
    public function receive(object $device, array $sale, int $senderId): array
    {
        $uuid = $sale['id'] ?? null;

        if (! is_string($uuid) || ! Sale::isUuid($uuid)) {
            return $this->answer(self::REFUSED, reason: 'id');
        }

        if (($sale['v'] ?? null) !== OfflineSaleReader::VERSION) {
            return $this->answer(self::REFUSED, reason: 'version');
        }

        $payload = json_encode($sale, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($payload === false || strlen($payload) > self::MAX_BYTES) {
            return $this->answer(self::REFUSED, reason: 'size');
        }

        $claim = [
            'sale_uuid'      => $uuid,
            'device_id'      => (int) $device->device_id,
            'offline_number' => is_string($sale['number'] ?? null) ? mb_substr($sale['number'], 0, 24) : '',
            'sent_by'        => $senderId,
            'received_at'    => date('Y-m-d H:i:s'),
            'payload'        => $payload,
        ];

        // A second try is for two computers that locked the same items in a different order.
        $reason = 'failed';

        for ($try = 0; $try < 2 && $reason === 'failed'; $try++) {
            $reason = null;

            try {
                $saved = $this->store($device, $sale, $claim, $reason);
            } catch (Throwable $exception) {
                log_message('error', 'Offline sale ' . $uuid . ': ' . $exception->getMessage());
                $saved  = null;
                $reason = 'failed';
            }

            if ($saved !== null) {
                return $saved;
            }

            $this->cancelTransaction();
        }

        return $this->hold($claim, $reason);
    }

    /**
     * The sale behind an offline receipt number, or null when there is none or more than one.
     */
    public function findSaleId(string $number): ?int
    {
        $number = strtoupper(trim($number));

        if (! preg_match('/^T\d+-\d+$/D', $number)) {
            return null;
        }

        $sales = $this->db->table($this->table)->select('sale_id')->where('offline_number', $number)->where('sale_id IS NOT NULL')->limit(2)->get()->getResult();

        return count($sales) === 1 ? (int) $sales[0]->sale_id : null;
    }

    /**
     * What arrived, newest first, with everything that still needs somebody at the top.
     *
     * @return list<object>
     */
    public function latest(int $limit): array
    {
        return $this->db->table($this->table . ' o')
            ->select('o.offline_sale_id, o.offline_number, o.sale_id, o.made_at, o.received_at, o.flags, o.held_reason, o.checked_at, d.name AS device, d.code')
            ->select("TRIM(CONCAT(p.first_name, ' ', p.last_name)) AS cashier, TRIM(CONCAT(c.first_name, ' ', c.last_name)) AS checker", false)
            // Prices the cashier typed are normal, so they are shown but nobody has to check them. Quotes inside a
            // text are escaped in the payload, so only real keys match.
            ->select("(o.payload LIKE '%\"typed\":true%') AS has_typed_price, (o.payload LIKE '%\"one_off\":true%') AS has_one_off", false)
            ->join('offline_devices d', 'd.device_id = o.device_id')
            ->join('people p', 'p.person_id = o.employee_id', 'left')
            ->join('people c', 'c.person_id = o.checked_by', 'left')
            ->orderBy("(o.checked_at IS NULL AND (o.flags <> '' OR o.sale_id IS NULL))", 'DESC', false)
            ->orderBy('o.offline_sale_id', 'DESC')
            ->limit($limit)->get()->getResult();
    }

    public function countToCheck(): int
    {
        return $this->db->table($this->table)->where('checked_at', null)
            ->groupStart()->where('flags <>', '')->orWhere('sale_id', null)->groupEnd()
            ->countAllResults();
    }

    /**
     * Notes who looked at a sale. A held sale is not a sale yet, so it stays on the list until it is.
     */
    public function markChecked(int $offlineSaleId, int $employeeId): bool
    {
        $this->db->table($this->table)->where('sale_id IS NOT NULL')->where('checked_at', null)
            ->update(['checked_by' => $employeeId, 'checked_at' => date('Y-m-d H:i:s')], ['offline_sale_id' => $offlineSaleId]);

        return $this->db->affectedRows() === 1;
    }

    /**
     * Tries again to save a sale that was held, from the copy that was kept.
     *
     * @return array{status: string, sale_id: int|null, flags: list<string>, reason: string|null}|null null when it is not held
     */
    public function retry(int $offlineSaleId, int $senderId): ?array
    {
        $row = $this->db->table($this->table)->select('payload, device_id')->where('offline_sale_id', $offlineSaleId)->where('sale_id', null)->get()->getRow();

        if ($row === null) {
            return null;
        }
        $device = $this->db->table('offline_devices')->where('device_id', $row->device_id)->get()->getRow();

        return $this->receive($device, json_decode($row->payload, true), $senderId);
    }

    /**
     * Saves the sale and its record together, or returns null with the reason and an open transaction to cancel.
     */
    private function store(object $device, array $sale, array $claim, ?string &$reason): ?array
    {
        $this->db->transStart();

        // Waits here while another request is saving the same sale.
        $this->db->table($this->table)->ignore(true)->insert($claim);
        $row = $this->db->query('SELECT sale_id, flags FROM ' . $this->db->prefixTable($this->table) . ' WHERE sale_uuid = ? FOR UPDATE', [$claim['sale_uuid']])->getRow();

        if ($row === null) {
            $reason = 'failed';

            return null;
        }

        if ($row->sale_id !== null) {
            $this->db->transComplete();

            return $this->answer(self::SAVED, (int) $row->sale_id, $row->flags === '' ? [] : explode(',', $row->flags));
        }

        $online = model(Sale::class)->findByUuid($claim['sale_uuid']);

        if ($online !== null) {
            return $this->finish($claim, (int) $online->sale_id, (int) $online->employee_id, null, [self::FLAG_DUPLICATE], $reason);
        }

        $reader = new OfflineSaleReader();

        if ($reader->problem($sale) !== null) {
            $reason = 'unreadable_' . $reader->problem($sale);

            return null;
        }

        $signer = new OfflineSigner($device->signing_key, (int) $device->device_id);
        $pass   = $signer->readPass($sale['pass']);
        $flags  = $device->removed_at === null ? [] : [self::FLAG_DEVICE];
        $madeAt = $this->saleTime($sale['made_at'] + $sale['clock_offset'], $pass, $flags);

        if ($pass === null || $madeAt > $pass['expires_at']) {
            $flags[] = self::FLAG_PASS;
        }

        if (! preg_match('/^' . preg_quote((string) $device->code, '/') . '-\d{1,9}$/D', $sale['number']) || $this->isNumberUsed($claim)) {
            $flags[] = self::FLAG_NUMBER;
        }

        $cashierId  = $pass['employee_id'] ?? $claim['sent_by'];
        $locationId = $pass['location_id'] ?? model(Stock_location::class)->get_default_location_id('sales');
        $lines      = $this->cartLines($sale['lines'], $locationId, $cashierId, $signer, $madeAt, $flags);

        if ($lines === null) {
            $reason = 'item';

            return null;
        }

        $amounts = $reader->amounts($lines);

        if (! $this->isSameAmount(bcsub($sale['tendered'], $sale['change']), $amounts['cash_total'])) {
            $flags[] = self::FLAG_TOTAL;
        }

        $status   = COMPLETED;
        $time     = date('Y-m-d H:i:s', $madeAt);
        $payments = $this->payments($sale, bcsub($amounts['cash_total'], $amounts['total']));
        $saleId   = model(Sale::class)->save_value(
            NEW_ENTRY,
            $status,
            $lines,
            NEW_ENTRY,
            $cashierId,
            '',
            null,
            null,
            null,
            SALE_TYPE_POS,
            $payments,
            null,
            $amounts['taxes'],
            saleUuid: $claim['sale_uuid'],
            saleTime: $time,
        );

        if ($saleId <= 0) {
            $reason = 'failed';

            return null;
        }

        if ($this->isBelowZero($lines)) {
            $flags[] = self::FLAG_STOCK;
        }

        return $this->finish($claim, $saleId, $cashierId, $time, $flags, $reason);
    }

    private function finish(array $claim, int $saleId, int $cashierId, ?string $time, array $flags, ?string &$reason): ?array
    {
        $flags = array_values(array_unique($flags));

        $this->db->table($this->table)->update([
            'sale_id'     => $saleId,
            'employee_id' => $cashierId,
            'made_at'     => $time,
            'flags'       => implode(',', $flags),
            'held_reason' => null,
        ], ['sale_uuid' => $claim['sale_uuid']]);

        // The computer deletes its copy after this answer, so only a commit that worked may count as saved.
        if (! $this->db->transComplete()) {
            $reason = 'failed';

            return null;
        }

        return $this->answer(self::SAVED, $saleId, $flags);
    }

    /**
     * Keeps everything that was sent, so nothing is lost and it can be tried again.
     */
    private function hold(array $claim, ?string $reason): array
    {
        try {
            $this->db->table($this->table)->ignore(true)->insert($claim + ['held_reason' => $reason]);
            $row = $this->db->table($this->table)->select('sale_id, held_reason, flags')->where('sale_uuid', $claim['sale_uuid'])->get()->getRow();
        } catch (Throwable $exception) {
            log_message('error', 'Offline sale ' . $claim['sale_uuid'] . ' could not be held: ' . $exception->getMessage());
            $row = null;
        }

        if ($row === null) {
            return $this->answer(self::REFUSED, reason: 'failed');
        }

        if ($row->sale_id !== null) {
            return $this->answer(self::SAVED, (int) $row->sale_id, $row->flags === '' ? [] : explode(',', $row->flags));
        }

        return $this->answer(self::HELD, reason: $row->held_reason);
    }

    /**
     * The real time of the sale. A time in the future or before the pass was issued moves to the nearest possible one.
     */
    private function saleTime(int $madeAt, ?array $pass, array &$flags): int
    {
        $possible = min($madeAt, time());

        if ($pass !== null) {
            $possible = max($possible, $pass['issued_at']);
        }

        if (abs($possible - $madeAt) > self::CLOCK_TOLERANCE) {
            $flags[] = self::FLAG_CLOCK;
        }

        return $possible;
    }

    /**
     * @return list<array>|null null when an item does not exist at all; a deleted item is still sold
     */
    private function cartLines(array $sold, int $locationId, int $cashierId, OfflineSigner $signer, int $madeAt, array &$flags): ?array
    {
        $itemModel = model(Item::class);
        $lines     = [];

        foreach ($sold as $index => $line) {
            $isOneOff = isset($line['one_off']);

            if ($isOneOff) {
                $line['item_id'] = $this->createOneOffItem($line, $locationId);
            }

            $item = $itemModel->get_info($line['item_id']);

            if ((int) $item->item_id !== $line['item_id']) {
                return null;
            }

            $allowed = $isOneOff ? $this->isOneOffAllowed($line, $cashierId) : $this->isPriceIssued($line, $item, $signer);

            if (! $allowed || $madeAt - $line['listed_at'] > OfflineSigner::MAX_HOURS * 3600) {
                $flags[] = self::FLAG_PRICE;
            }

            $lines[] = [
                'item_id'       => $line['item_id'],
                'line'          => $index + 1,
                'name'          => empty(config('OSPOS')->settings['multi_pack_enabled']) ? $item->name : $item->name . NAME_SEPARATOR . $item->pack_name,
                'description'   => (string) $item->description,
                'serialnumber'  => $line['serial'] ?? '',
                'quantity'      => $line['quantity'],
                'price'         => $line['price'],
                'cost_price'    => $item->cost_price,
                'discount'      => $line['discount'],
                'discount_type' => $line['discount_type'],
                'bill_discount' => '0',
                'item_location' => $locationId,
                'stock_type'    => (int) $item->stock_type,
                'print_option'  => empty($line['hidden']) ? PRINT_YES : PRINT_NO,
                'taxes'         => $line['taxes'],
            ];
        }

        return $lines;
    }

    /**
     * Adds an item that is not in the shop's list, like the register does for a temporary item.
     */
    private function createOneOffItem(array $line, int $locationId): int
    {
        $item = [
            'name'                  => $line['name'],
            'description'           => '',
            'category'              => lang('Offline.one_off'),
            'item_type'             => ITEM_TEMP,
            'stock_type'            => HAS_NO_STOCK,
            'item_number'           => null,
            'cost_price'            => '0',
            'unit_price'            => $line['price'],
            'reorder_level'         => '0',
            'receiving_quantity'    => '0',
            'is_serialized'         => 0,
            'allow_alt_description' => 0,
        ];

        if (! model(Item::class)->save_value($item)) {
            throw new RuntimeException('The one-off item could not be added.');
        }

        $this->db->table('item_quantities')->ignore(true)->insert(['item_id' => $item['item_id'], 'location_id' => $locationId, 'quantity' => 0]);

        if ($line['taxes'] !== []) {
            $this->db->table('items_taxes')->ignore(true)->insertBatch(array_map(static fn (array $tax): array => ['item_id' => $item['item_id'], 'name' => $tax['name'], 'percent' => $tax['percent']], $line['taxes']));
        }

        return $item['item_id'];
    }

    /**
     * Online, only an employee who may add items can sell something that is not in the list.
     */
    private function isOneOffAllowed(array $line, int $cashierId): bool
    {
        $taxes = array_map(static fn (array $tax): array => ['name' => $tax['name'], 'percent' => $tax['percent']], $line['taxes']);

        return bccomp($line['price'], '0', 6) >= 0 && bccomp($line['discount'], '0', 6) === 0
            && $taxes === (new OfflinePriceList(config(OSPOS::class)->settings))->oneOffTaxes()
            && model(Employee::class)->has_grant('items', $cashierId);
    }

    /**
     * Whether CloudPOS issued this price. Two prices come from elsewhere: one inside a barcode from the shop's scale,
     * so the barcode is read again, and one the cashier typed, which only amount-entry items allow. For both, the
     * signature proves the discount and the taxes.
     */
    private function isPriceIssued(array $line, object $soldItem, OfflineSigner $signer): bool
    {
        if (! isset($line['barcode']) && ! isset($line['typed'])) {
            return $signer->isPriceSigned($line, $line['signature']);
        }

        if (bccomp(OfflinePriceList::cappedDiscount($line['listed_discount'], $line['discount_type'], $line['price']), $line['discount'], 6) !== 0
            || ! $signer->isPriceSigned(['price' => $line['listed_price'], 'discount' => $line['listed_discount']] + $line, $line['signature'])) {
            return false;
        }

        if (isset($line['typed'])) {
            return (int) $soldItem->item_type === ITEM_AMOUNT_ENTRY && bccomp($line['price'], '0', 6) >= 0;
        }

        $quantity = $price = null;
        $item     = $line['barcode'];
        (new Token_lib())->parse_barcode($quantity, $price, $item);
        $found = $price === null ? '' : model(Item::class)->get_info_by_id_or_number((string) $item);

        return $found !== '' && (int) $found->item_id === $line['item_id']
            && bccomp((string) $price, $line['price'], 6) === 0;
    }

    private function payments(array $sale, string $rounding): array
    {
        $payments = [[
            'payment_type'    => lang('Sales.cash'),
            'payment_amount'  => $sale['tendered'],
            'cash_refund'     => $sale['change'],
            'cash_adjustment' => CASH_ADJUSTMENT_FALSE,
        ]];

        if (bccomp($rounding, '0') !== 0) {
            $payments[] = [
                'payment_type'    => lang('Sales.cash_adjustment'),
                'payment_amount'  => $rounding,
                'cash_refund'     => 0,
                'cash_adjustment' => CASH_ADJUSTMENT_TRUE,
            ];
        }

        return $payments;
    }

    private function isSameAmount(string $paid, string $expected): bool
    {
        $decimals = totals_decimals();

        return number_format((float) $paid, $decimals, '.', '') === number_format((float) $expected, $decimals, '.', '');
    }

    private function isNumberUsed(array $claim): bool
    {
        return $this->db->table($this->table)
            ->where('offline_number', $claim['offline_number'])
            ->where('sale_uuid !=', $claim['sale_uuid'])
            ->countAllResults() > 0;
    }

    private function isBelowZero(array $lines): bool
    {
        $stocked = array_filter($lines, static fn (array $line): bool => $line['stock_type'] === HAS_STOCK);

        if ($stocked === []) {
            return false;
        }

        return $this->db->table('item_quantities')
            ->whereIn('item_id', array_column($stocked, 'item_id'))
            ->where('location_id', $lines[0]['item_location'])
            ->where('quantity <', 0)
            ->countAllResults() > 0;
    }

    private function cancelTransaction(): void
    {
        while ($this->db->transRollback()) {
            // Sale::save_value() may have stopped inside its own, nested transaction.
        }
        // Without this, every later sale in the same request would be rolled back as well.
        $this->db->resetTransStatus();
    }

    private function answer(string $status, ?int $saleId = null, array $flags = [], ?string $reason = null): array
    {
        return ['status' => $status, 'sale_id' => $saleId, 'flags' => $flags, 'reason' => $reason];
    }
}
