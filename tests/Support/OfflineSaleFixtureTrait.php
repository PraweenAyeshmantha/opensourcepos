<?php

namespace Tests\Support;

use App\Libraries\OfflineSigner;
use App\Models\OfflineDevice;
use App\Models\Sale;

/**
 * Builds sales the way a computer selling offline will send them.
 */
trait OfflineSaleFixtureTrait
{
    private int $offlineNumber = 0;

    protected function createOfflineDevice(string $name = 'Counter 1'): object
    {
        return model(OfflineDevice::class)->findByToken(model(OfflineDevice::class)->register($name, 1)['token']);
    }

    protected function signerFor(object $device): OfflineSigner
    {
        return new OfflineSigner($device->signing_key, (int) $device->device_id);
    }

    /**
     * @param array<string, mixed> $changes
     */
    protected function offlineLine(object $device, int $itemId, string $quantity = '1', string $price = '100.00', array $changes = []): array
    {
        $line = $changes + [
            'item_id'       => $itemId,
            'quantity'      => $quantity,
            'price'         => $price,
            'discount'      => '0',
            'discount_type' => PERCENT,
            'taxes'         => [],
            'listed_at'     => time() - 3600,
        ];

        return $line + ['signature' => $this->signerFor($device)->signPrice($line)];
    }

    /**
     * @param list<array>          $lines
     * @param array<string, mixed> $changes
     */
    protected function offlineSale(object $device, int $cashierId, array $lines, string $tendered, string $change = '0', array $changes = []): array
    {
        return $changes + [
            'v'            => 1,
            'id'           => Sale::newUuid(),
            'number'       => sprintf('%s-%04d', $device->code, ++$this->offlineNumber),
            'made_at'      => time() - 1800,
            'clock_offset' => 0,
            'pass'         => $this->signerFor($device)->issuePass($cashierId, 1, time() - 7200),
            'lines'        => $lines,
            'tendered'     => $tendered,
            'change'       => $change,
        ];
    }
}
