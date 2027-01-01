<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * VAT identification numbers: normalise and check them formally.
 *
 * DE, AT and CH are checked including their check digit — those are the
 * countries Worktide invoices in, and a typo there turns a reverse-charge
 * invoice into a wrong one. Other EU numbers get a shape check only (country
 * prefix + 2–12 characters); whether a number is *registered* is a different
 * question (VIES/UID register) and not answered here.
 *
 * Normalised form: uppercase, no spaces, dots or dashes; Swiss numbers without
 * the MWST/TVA/IVA suffix (CHE123456789). Printing "CHE-123.456.789 MWST" on
 * a document is a formatting concern of the document, not of the stored value.
 */
final class VatId
{
    private const EU_PREFIXES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'FR', 'HR', 'HU', 'IE',
        'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'XI',
    ];

    public static function normalize(string $raw): string
    {
        $compact = strtoupper((string) preg_replace('/[\s.\-]/', '', $raw));

        return (string) preg_replace('/^(CHE\d{9})(MWST|TVA|IVA)$/', '$1', $compact);
    }

    /** True for a well-formed number; $vatId must already be normalised. */
    public static function isValid(string $vatId): bool
    {
        if (preg_match('/^DE(\d{9})$/', $vatId, $m)) {
            return self::germanCheckDigitOk($m[1]);
        }
        if (preg_match('/^ATU(\d{8})$/', $vatId, $m)) {
            return self::austrianCheckDigitOk($m[1]);
        }
        if (preg_match('/^CHE(\d{9})$/', $vatId, $m)) {
            return self::swissCheckDigitOk($m[1]);
        }
        $prefix = substr($vatId, 0, 2);
        if ($prefix === 'DE' || $prefix === 'AT' || $prefix === 'CH') {
            return false; // own country format did not match
        }

        return \in_array($prefix, self::EU_PREFIXES, true)
            && preg_match('/^[A-Z]{2}[0-9A-Z+*]{2,12}$/', $vatId) === 1;
    }

    /** ISO 7064 MOD 11,10 over the first eight digits. */
    private static function germanCheckDigitOk(string $digits): bool
    {
        $product = 10;
        for ($i = 0; $i < 8; ++$i) {
            $sum = ((int) $digits[$i] + $product) % 10;
            if ($sum === 0) {
                $sum = 10;
            }
            $product = (2 * $sum) % 11;
        }
        $check = 11 - $product;
        if ($check === 10) {
            $check = 0;
        }

        return $check === (int) $digits[8];
    }

    /** Luhn-like: every second digit doubled (digit sum), offset 4. */
    private static function austrianCheckDigitOk(string $digits): bool
    {
        $sum = 0;
        for ($i = 0; $i < 7; ++$i) {
            $d = (int) $digits[$i];
            if ($i % 2 === 1) {
                $d *= 2;
                $d = intdiv($d, 10) + $d % 10;
            }
            $sum += $d;
        }
        $check = (10 - ($sum + 4) % 10) % 10;

        return $check === (int) $digits[7];
    }

    /** Swiss UID: weights 5,4,3,2,7,6,5,4, modulo 11; 10 is never issued. */
    private static function swissCheckDigitOk(string $digits): bool
    {
        $weights = [5, 4, 3, 2, 7, 6, 5, 4];
        $sum = 0;
        foreach ($weights as $i => $w) {
            $sum += (int) $digits[$i] * $w;
        }
        $check = 11 - $sum % 11;
        if ($check === 11) {
            $check = 0;
        }

        return $check !== 10 && $check === (int) $digits[8];
    }
}
