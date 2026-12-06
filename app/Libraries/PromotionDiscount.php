<?php

namespace App\Libraries;

use InvalidArgumentException;

class PromotionDiscount
{
    public static function choose(string $price, string $existingValue, int $existingType, string $promotionPercent): array
    {
        foreach ([$price, $existingValue, $promotionPercent] as $value) {
            if (! preg_match('/^\d+(?:\.\d{1,4})?$/D', $value)) {
                throw new InvalidArgumentException('Invalid discount value.');
            }
        }

        if (! in_array($existingType, [\PERCENT, \FIXED], true)
            || bccomp($promotionPercent, '100', 4) > 0
            || ($existingType === \PERCENT && bccomp($existingValue, '100', 4) > 0)) {
            throw new InvalidArgumentException('Discount exceeds its allowed range.');
        }

        $existingAmount = $existingType === \PERCENT
            ? bcdiv(bcmul($price, $existingValue, 8), '100', 8)
            : $existingValue;
        $promotionAmount = bcdiv(bcmul($price, $promotionPercent, 8), '100', 8);

        return bccomp($promotionAmount, $existingAmount, 8) > 0
            ? ['value' => $promotionPercent, 'type' => \PERCENT]
            : ['value' => $existingValue, 'type' => $existingType];
    }
}
