<?php

namespace App\Support;

/**
 * EAN-13 codes for products without a manufacturer barcode. The 200 prefix is
 * the GS1 range reserved for in-store use, so they never clash with retail codes.
 */
final class InternalBarcode
{
    public static function forProduct(int $productId): string
    {
        $body = '200'.str_pad((string) $productId, 9, '0', STR_PAD_LEFT);
        return $body.self::checkDigit($body);
    }

    public static function checkDigit(string $twelveDigits): int
    {
        $sum = 0;
        foreach (str_split($twelveDigits) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
        }
        return (10 - $sum % 10) % 10;
    }

    public static function isValidEan13(string $code): bool
    {
        return (bool) preg_match('/^\d{13}$/', $code) && self::checkDigit(substr($code, 0, 12)) === (int) $code[12];
    }
}
