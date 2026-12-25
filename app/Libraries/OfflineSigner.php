<?php

namespace App\Libraries;

/**
 * Signs what a register keeps for selling offline: the prices, and the pass that says who may sell. The key belongs
 * to one computer and never leaves the server, so a sale that returns a valid signature proves where it came from.
 */
class OfflineSigner
{
    public const MAX_HOURS = 24;

    public function __construct(private readonly string $key, private readonly int $deviceId)
    {
    }

    /**
     * @param array{item_id: int, price: string, discount: string, discount_type: int, taxes: list<array{name: string, percent: string}>, listed_at: int} $line
     */
    public function signPrice(array $line): string
    {
        $taxes = array_map(static fn (array $tax): array => [$tax['name'], $tax['percent']], $line['taxes']);

        return $this->sign('price', [$line['item_id'], $line['price'], $line['discount'], $line['discount_type'], $taxes, $line['listed_at']]);
    }

    public function isPriceSigned(array $line, string $signature): bool
    {
        return hash_equals($this->signPrice($line), $signature);
    }

    /**
     * @param int|null $lockAt when the shop's plan locks it, or null when it does not
     */
    public function issuePass(int $employeeId, int $locationId, int $now, ?int $lockAt = null): string
    {
        $expiresAt = $now + self::MAX_HOURS * 3600;
        $pass      = [$this->deviceId, $employeeId, $locationId, $now, $lockAt === null ? $expiresAt : min($expiresAt, $lockAt)];

        return implode('.', $pass) . '.' . $this->sign('pass', $pass);
    }

    /**
     * An expired pass is still returned: the sale is accepted and flagged, so the caller compares the times.
     *
     * @return array{employee_id: int, location_id: int, issued_at: int, expires_at: int}|null null when it is not ours
     */
    public function readPass(string $pass): ?array
    {
        if (! preg_match('/^(\d{1,10})\.(\d{1,10})\.(\d{1,10})\.(\d{1,11})\.(\d{1,11})\.([0-9a-f]{64})$/D', $pass, $parts)) {
            return null;
        }

        $values = array_map(intval(...), array_slice($parts, 1, 5));

        if ($values[0] !== $this->deviceId || ! hash_equals($this->sign('pass', $values), $parts[6])) {
            return null;
        }

        return ['employee_id' => $values[1], 'location_id' => $values[2], 'issued_at' => $values[3], 'expires_at' => $values[4]];
    }

    private function sign(string $purpose, array $values): string
    {
        return hash_hmac('sha256', json_encode([$purpose, $this->deviceId, $values], JSON_THROW_ON_ERROR), $this->key);
    }
}
