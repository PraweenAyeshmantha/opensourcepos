<?php

namespace App\Libraries;

/**
 * Decides which parts of a cart need a manager's approval before the sale is completed.
 *
 * Only discounts the cashier added count: a line's discount is compared with the automatic discount the
 * register would have given it (the customer's or the store's default discount, or a running promotion if
 * that is larger). A bill discount always counts, because only a cashier can enter one.
 */
class ManagerApproval
{
    public const ACTION_DISCOUNT     = 'discount';
    public const ACTION_RETURN       = 'return';
    public const ACTION_REDEEM       = 'redeem';
    public const RETURNS_OFF         = 'off';
    public const RETURNS_NO_RECEIPT  = 'no_receipt';
    public const RETURNS_ALL         = 'all';
    public const RETURN_OPTIONS      = [self::RETURNS_OFF, self::RETURNS_NO_RECEIPT, self::RETURNS_ALL];
    public const OUTCOME_APPROVED    = 'approved';
    public const OUTCOME_SELF        = 'self';
    public const OUTCOME_FAILED_AUTH = 'failed_auth';
    public const OUTCOME_CODE        = 'code';
    private const SCALE              = 8;

    private readonly int $decimals;

    public function __construct(private readonly array $config, ?int $decimals = null)
    {
        $this->decimals = $decimals ?? totals_decimals();
    }

    public function enabled(): bool
    {
        return ! empty($this->config['approvals_enabled'])
            && ($this->discountRuleOn() || $this->returnRule() !== self::RETURNS_OFF);
    }

    /**
     * @param array    $cart             Cart lines as kept by Sale_lib
     * @param string   $baseDiscount     The customer's discount, or the store default when there is none
     * @param int      $baseDiscountType PERCENT or FIXED
     * @param callable $promotionPercent fn (array $line): ?string, the running promotion for the line's item
     *
     * @return list<array{action: string, amount: string, detail: array}>
     */
    public function requests(array $cart, string $baseDiscount, int $baseDiscountType, callable $promotionPercent): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $requests = [];
        $discount = $this->discountRequest($cart, $baseDiscount, $baseDiscountType, $promotionPercent);
        if ($discount !== null) {
            $requests[] = $discount;
        }
        $return = $this->returnRequest($cart);
        if ($return !== null) {
            $requests[] = $return;
        }

        return $requests;
    }

    private function discountRuleOn(): bool
    {
        return ! empty($this->config['approval_discount']);
    }

    private function returnRule(): string
    {
        $rule = (string) ($this->config['approval_returns'] ?? self::RETURNS_OFF);

        return in_array($rule, self::RETURN_OPTIONS, true) ? $rule : self::RETURNS_OFF;
    }

    private function discountRequest(array $cart, string $baseDiscount, int $baseDiscountType, callable $promotionPercent): ?array
    {
        if (! $this->discountRuleOn()) {
            return null;
        }

        $gross  = '0';
        $manual = '0';

        foreach ($cart as $item) {
            $quantity = (string) $item['quantity'];
            if (bccomp($quantity, '0', self::SCALE) <= 0) {
                continue;
            }
            $price = (string) $item['price'];
            $gross = bcadd($gross, bcmul($quantity, $price, self::SCALE), self::SCALE);

            $actual = $this->lineDiscount($quantity, $price, (string) $item['discount'], (int) $item['discount_type']);
            $manual = bcadd($manual, $this->positive((string) ($item['bill_discount'] ?? '0')), self::SCALE);
            if (bccomp($actual, '0', self::SCALE) <= 0) {
                continue;
            }

            $allowed = $this->lineDiscount($quantity, $price, $baseDiscount, $baseDiscountType);
            if (bccomp($actual, $allowed, self::SCALE) > 0) {
                $promotion = $promotionPercent($item);
                if ($promotion !== null) {
                    $promotionAmount = $this->lineDiscount($quantity, $price, (string) $promotion, PERCENT);
                    if (bccomp($promotionAmount, $allowed, self::SCALE) > 0) {
                        $allowed = $promotionAmount;
                    }
                }
            }
            $manual = bcadd($manual, $this->positive(bcsub($actual, $allowed, self::SCALE)), self::SCALE);
        }

        $manual = $this->round($manual);
        if (bccomp($manual, '0', self::SCALE) <= 0) {
            return null;
        }

        $percent      = bccomp($gross, '0', self::SCALE) > 0 ? bcdiv(bcmul($manual, '100', self::SCALE), $gross, 2) : '100.00';
        $percentLimit = $this->limit('approval_discount_percent');
        $amountLimit  = $this->limit('approval_discount_amount');
        $overPercent  = bccomp($percentLimit, '0', self::SCALE) > 0 && bccomp($percent, $percentLimit, self::SCALE) > 0;
        $overAmount   = bccomp($amountLimit, '0', self::SCALE) > 0 && bccomp($manual, $amountLimit, self::SCALE) > 0;
        $anyDiscount  = bccomp($percentLimit, '0', self::SCALE) === 0 && bccomp($amountLimit, '0', self::SCALE) === 0;

        if (! $anyDiscount && ! $overPercent && ! $overAmount) {
            return null;
        }

        return [
            'action' => self::ACTION_DISCOUNT,
            'amount' => $manual,
            'detail' => [
                'percent'       => $percent,
                'percent_limit' => $percentLimit,
                'amount_limit'  => $amountLimit,
                'gross'         => $this->round($gross),
            ],
        ];
    }

    private function returnRequest(array $cart): ?array
    {
        $rule = $this->returnRule();
        if ($rule === self::RETURNS_OFF) {
            return null;
        }

        $amount   = '0';
        $receipts = [];

        foreach ($cart as $item) {
            $quantity = (string) $item['quantity'];
            if (bccomp($quantity, '0', self::SCALE) >= 0) {
                continue;
            }
            $price  = (string) $item['price'];
            $refund = bcmul(ltrim($quantity, '-'), $price, self::SCALE);
            $refund = bcsub($refund, $this->lineDiscount($quantity, $price, (string) $item['discount'], (int) $item['discount_type']), self::SCALE);
            $refund = $this->positive(bcsub($refund, ltrim((string) ($item['bill_discount'] ?? '0'), '-'), self::SCALE));

            if (isset($item['return_receipt']['sale_id'])) {
                $receipts[(int) $item['return_receipt']['sale_id']] = true;
                if ($rule === self::RETURNS_NO_RECEIPT) {
                    // Only the quantity on the receipt is covered by it; more of the same item counts as without one.
                    $returned = ltrim($quantity, '-');
                    $covered  = (string) $item['return_receipt']['quantity'];
                    if (bccomp($returned, $covered, self::SCALE) <= 0) {
                        continue;
                    }
                    $refund = bcdiv(bcmul($refund, bcsub($returned, $covered, self::SCALE), self::SCALE), $returned, self::SCALE);
                }
            }
            $amount = bcadd($amount, $refund, self::SCALE);
        }

        $amount = $this->round($amount);
        $limit  = $this->limit('approval_return_amount');
        if (bccomp($amount, '0', self::SCALE) <= 0 || (bccomp($limit, '0', self::SCALE) > 0 && bccomp($amount, $limit, self::SCALE) <= 0)) {
            return null;
        }

        return [
            'action' => self::ACTION_RETURN,
            'amount' => $amount,
            'detail' => [
                'without_receipt' => $rule === self::RETURNS_NO_RECEIPT,
                'receipts'        => array_keys($receipts),
                'amount_limit'    => $limit,
            ],
        ];
    }

    /**
     * Same arithmetic as Sale_lib::get_item_discount, on the absolute quantity.
     */
    private function lineDiscount(string $quantity, string $price, string $discount, int $discountType): string
    {
        $quantity = ltrim($quantity, '-');
        if (! is_numeric($discount) || bccomp($discount, '0', self::SCALE) <= 0) {
            return '0';
        }
        $amount = $discountType === PERCENT
            ? bcdiv(bcmul(bcmul($quantity, $price, self::SCALE), $discount, self::SCALE), '100', self::SCALE)
            : bcmul($quantity, $discount, self::SCALE);

        return $this->round($amount);
    }

    private function limit(string $key): string
    {
        $value = (string) ($this->config[$key] ?? '0');

        return is_numeric($value) && bccomp($value, '0', self::SCALE) > 0 ? $value : '0';
    }

    private function positive(string $value): string
    {
        return bccomp($value, '0', self::SCALE) > 0 ? $value : '0';
    }

    private function round(string $value): string
    {
        $shift = bcpow('10', (string) $this->decimals, 0);
        $sign  = bccomp($value, '0', self::SCALE) < 0 ? '-' : '';
        $units = bcadd(bcmul(ltrim($value, '-'), $shift, self::SCALE), '0.5', 0);

        return $sign . bcdiv($units, $shift, $this->decimals);
    }
}
