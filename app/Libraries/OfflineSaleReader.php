<?php

namespace App\Libraries;

use App\Models\Enums\Rounding_mode;
use Config\OSPOS;

/**
 * Reads a sale that a computer made offline: checks its shape, and works out what its total should have been.
 *
 * A sale looks like this. Amounts are strings, so no browser rounding can creep in; times are seconds since 1970.
 *
 *     v             1
 *     id            the sale's unique ID
 *     number        the receipt number, such as T1-0007
 *     made_at       the computer's own clock
 *     clock_offset  server clock minus computer clock, measured while online
 *     pass          the signed pass, see OfflineSigner
 *     lines         item_id, quantity, price, discount, discount_type, taxes [name, percent], listed_at, signature
 *                   and, when the price is not the listed one: listed_price, listed_discount, and either the barcode
 *                   that held it, or typed (true) when the cashier typed the amount of an amount-entry item
 *                   Optional: serial, and hidden (true) for parts of a kit that the receipt leaves out.
 *                   A one-off item has one_off (true), item_id 0, an empty signature and a name.
 *     tendered      cash handed over
 *     change        cash given back
 */
class OfflineSaleReader
{
    public const VERSION    = 1;
    private const MAX_LINES = 500;
    private const MAX_TAXES = 20;

    // The length of sales_items.serialnumber.
    private const MAX_SERIAL = 30;

    /**
     * @return string|null what is wrong, or null when the sale can be read
     */
    public function problem(array $sale): ?string
    {
        foreach (['number', 'pass'] as $field) {
            if (! is_string($sale[$field] ?? null)) {
                return $field;
            }
        }

        if (! is_int($sale['made_at'] ?? null) || ! is_int($sale['clock_offset'] ?? null) || abs($sale['made_at']) > 99_999_999_999 || abs($sale['clock_offset']) > 99_999_999_999) {
            return 'time';
        }

        if (! $this->isAmount($sale['tendered'] ?? null) || ! $this->isAmount($sale['change'] ?? null) || bccomp($sale['change'], $sale['tendered']) > 0) {
            return 'payment';
        }

        $lines = $sale['lines'] ?? null;

        if (! is_array($lines) || $lines === [] || ! array_is_list($lines) || count($lines) > self::MAX_LINES) {
            return 'lines';
        }

        foreach ($lines as $line) {
            if (! is_array($line) || ! $this->isReadableLine($line)) {
                return 'lines';
            }
        }

        return null;
    }

    /**
     * @param list<array> $lines cart lines
     *
     * @return array{taxes: array, total: string, cash_total: string} cash_total is what the customer should have paid
     */
    public function amounts(array $lines): array
    {
        $saleLib = new Sale_lib();
        $taxes   = (new Tax_lib())->getTaxesForLines($lines);
        $total   = '0';

        foreach ($lines as $line) {
            $total = bcadd($total, $saleLib->get_item_total($line['quantity'], $line['price'], $line['discount'], $line['discount_type'], true));
        }

        foreach ($taxes[0] as $tax) {
            if ($tax['tax_type'] === Tax_lib::TAX_TYPE_EXCLUDED) {
                $total = bcadd($total, (string) $tax['sale_tax_amount']);
            }
        }

        // The same condition as Sale_lib::reset_cash_rounding(), which cannot be asked without changing the open sale.
        $rounded = cash_decimals() < totals_decimals() || (int) config(OSPOS::class)->settings['cash_rounding_code'] === Rounding_mode::HALF_FIVE;

        return ['taxes' => $taxes, 'total' => $total, 'cash_total' => $rounded ? $saleLib->check_for_cash_rounding($total) : $total];
    }

    private function isReadableLine(array $line): bool
    {
        $discountType = $line['discount_type'] ?? null;
        $taxes        = $line['taxes'] ?? null;

        if (isset($line['one_off'])) {
            if ($line['one_off'] !== true || ($line['item_id'] ?? null) !== 0 || ! is_string($line['name'] ?? null) || trim($line['name']) === '' || mb_strlen($line['name']) > 255) {
                return false;
            }
        } elseif (! is_int($line['item_id'] ?? null) || $line['item_id'] < 1) {
            return false;
        }

        if ((isset($line['typed']) && $line['typed'] !== true) || (isset($line['hidden']) && ! is_bool($line['hidden']))) {
            return false;
        }

        if (isset($line['serial']) && (! is_string($line['serial']) || mb_strlen($line['serial']) > self::MAX_SERIAL)) {
            return false;
        }

        if (! is_int($line['listed_at'] ?? null) || ! is_string($line['signature'] ?? null)) {
            return false;
        }

        if (! $this->isAmount($line['quantity'] ?? null) || bccomp($line['quantity'], '0', 6) <= 0 || ! $this->isPrice($line['price'] ?? null) || ! $this->isAmount($line['discount'] ?? null)) {
            return false;
        }

        if (! in_array($discountType, [PERCENT, FIXED], true) || bccomp($line['discount'], $discountType === PERCENT ? '100' : $line['price'], 6) > 0) {
            return false;
        }

        if (isset($line['barcode']) && (! is_string($line['barcode']) || strlen($line['barcode']) > 255)) {
            return false;
        }

        if ((isset($line['barcode']) || isset($line['typed'])) && (! $this->isPrice($line['listed_price'] ?? null) || ! $this->isAmount($line['listed_discount'] ?? null))) {
            return false;
        }

        if (! is_array($taxes) || ! array_is_list($taxes) || count($taxes) > self::MAX_TAXES) {
            return false;
        }

        foreach ($taxes as $tax) {
            if (! is_array($tax) || ! is_string($tax['name'] ?? null) || mb_strlen($tax['name']) > 255 || ! $this->isAmount($tax['percent'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * An item can have a price below zero, such as a bottle that is brought back.
     */
    private function isPrice(mixed $value): bool
    {
        return is_string($value) && $this->isAmount(str_starts_with($value, '-') ? substr($value, 1) : $value);
    }

    private function isAmount(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{1,12}(\.\d{1,6})?$/D', $value) === 1;
    }
}
