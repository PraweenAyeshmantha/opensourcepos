<?php

namespace App\Libraries;

/**
 * How a shop turns spending into points and points into money.
 *
 * Settings that are missing behave as rewards did before there were rules: the package percentage is earned,
 * a point is worth 1 and any part of a bill can be paid with points.
 */
class LoyaltyRules
{
    public const EARN_AMOUNT  = 'amount';
    public const EARN_PACKAGE = 'package';
    public const EARN_MODES   = [self::EARN_AMOUNT, self::EARN_PACKAGE];

    private const DOUBLE = 2;

    private readonly int $decimals;

    public function __construct(private readonly array $config, ?int $decimals = null)
    {
        $this->decimals = $decimals ?? totals_decimals();
    }

    /**
     * @param float $amount     negative on a refund, which takes points back
     * @param int   $multiplier what multiplierOn() gave for the day of the sale
     */
    public function pointsEarned(float $amount, float $packagePercent, int $multiplier = 1): float
    {
        $points = $this->earnMode() === self::EARN_AMOUNT
            ? $amount / $this->positive('loyalty_spend_per_point', 100) * (1 + $this->tierBonus($packagePercent) / 100)
            : $amount * $packagePercent / 100;

        return round($points * $multiplier, 2);
    }

    /**
     * 2 on the days a shop gives double points, both the first and the last day included.
     */
    public function multiplierOn(string $dateTime): int
    {
        $from = (string) ($this->config['loyalty_double_from'] ?? '');
        $to   = (string) ($this->config['loyalty_double_to'] ?? '');
        $day  = substr($dateTime, 0, 10);

        return $from !== '' && $to !== '' && $day >= $from && $day <= $to ? self::DOUBLE : 1;
    }

    public function pointsFor(float $amount): float
    {
        return round($amount / $this->pointValue(), 2);
    }

    public function valueOf(float $points): float
    {
        return $this->floor($points * $this->pointValue());
    }

    /**
     * The most of a bill that points can pay, whatever the customer's balance.
     */
    public function redeemLimit(float $billTotal): float
    {
        return $this->floor(max(0, $billTotal) * min(100, $this->positive('loyalty_redeem_max_percent', 100)) / 100);
    }

    public function minPoints(): float
    {
        return $this->positive('loyalty_redeem_min_points', 0);
    }

    /**
     * What points can still pay on a bill, or 0 when that would be fewer points than the shop allows at a time.
     *
     * @param float $alreadyPaid the part of the bill already paid with points
     */
    public function redeemable(float $balance, float $billTotal, float $amountDue, float $alreadyPaid = 0): float
    {
        $most      = min($this->valueOf($balance), $this->redeemLimit($billTotal));
        $available = min($amountDue, $most - $alreadyPaid);

        return $available > 0 && $this->meetsMinimum($alreadyPaid + $available) ? $available : 0.0;
    }

    public function meetsMinimum(float $amount): bool
    {
        return $this->pointsFor($amount) >= $this->minPoints();
    }

    public function approvalRequired(): bool
    {
        return ! empty($this->config['loyalty_redeem_approval']);
    }

    public function codeRequired(): bool
    {
        return ! empty($this->config['loyalty_redeem_code']);
    }

    /**
     * With tiers on, the package percentage is what a member earns on top of the shop's usual points.
     */
    private function tierBonus(float $packagePercent): float
    {
        return empty($this->config['loyalty_tiers']) ? 0.0 : max(0, $packagePercent);
    }

    private function earnMode(): string
    {
        return ($this->config['loyalty_earn_mode'] ?? '') === self::EARN_AMOUNT ? self::EARN_AMOUNT : self::EARN_PACKAGE;
    }

    private function pointValue(): float
    {
        return $this->positive('loyalty_point_value', 1);
    }

    private function positive(string $key, float $default): float
    {
        $value = $this->config[$key] ?? '';

        return is_numeric($value) && (float) $value > 0 ? (float) $value : $default;
    }

    private function floor(float $amount): float
    {
        $units = 10 ** $this->decimals;

        // Rounding first keeps 0.29 * 100 from becoming 28.
        return floor(round($amount * $units, 4)) / $units;
    }
}
