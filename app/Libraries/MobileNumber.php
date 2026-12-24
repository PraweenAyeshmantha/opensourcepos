<?php

namespace App\Libraries;

/**
 * One stored form (+94771234567) for the many ways a mobile number is typed.
 */
class MobileNumber
{
    private const COUNTRY = '94';

    /**
     * Local forms are read as Sri Lankan mobiles, including nine digits whose leading 0 a spreadsheet dropped.
     * Other countries need the + or 00 prefix.
     */
    public static function normalize(string $input): ?string
    {
        $input = trim($input);

        if (preg_match('/^\+?[\d\s().-]+$/', $input) !== 1) {
            return null;
        }

        $digits        = preg_replace('/\D/', '', $input);
        $international = $input[0] === '+' || str_starts_with($digits, '00');
        $digits        = $input[0] === '+' ? $digits : preg_replace('/^00/', '', $digits);

        if (preg_match('/^(?:' . self::COUNTRY . ')?0?(7\d{8})$/', $digits, $match) === 1) {
            return '+' . self::COUNTRY . $match[1];
        }

        if (! $international || str_starts_with($digits, self::COUNTRY)) {
            return null;
        }

        return preg_match('/^[1-9]\d{7,14}$/', $digits) === 1 ? '+' . $digits : null;
    }

    /**
     * The start of a stored number for a partly typed one, for search suggestions.
     */
    public static function searchPrefix(string $input): ?string
    {
        $digits = preg_replace('/[\s().-]/', '', $input);

        return preg_match('/^(?:0|\+?' . self::COUNTRY . ')(7\d{2,8})$/', $digits, $match) === 1
            ? '+' . self::COUNTRY . $match[1]
            : null;
    }

    public static function toLocal(string $mobile): string
    {
        return preg_replace('/^\+' . self::COUNTRY . '/', '0', $mobile);
    }
}
