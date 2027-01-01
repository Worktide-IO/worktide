<?php

declare(strict_types=1);

namespace App\Erp\Pdf;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * EPC QR code ("GiroCode", AT: "Zahlen mit Code") for SEPA credit transfers —
 * banking apps in DE/AT read recipient, IBAN, amount and reference from it.
 *
 * Follows EPC069-12 version 002: UTF-8, BIC optional, error correction M,
 * at most 331 bytes. Returns null whenever a valid code is impossible (not
 * EUR, amount out of range, no usable IBAN) — the PDF then simply prints none;
 * a code the bank app rejects or misreads is worse than no code.
 */
final class EpcQrCode
{
    private const int MAX_BYTES = 331;
    private const int MAX_AMOUNT_MINOR = 99_999_999_999;

    public static function payload(string $name, string $iban, ?string $bic, int $amountMinor, string $currency, string $reference): ?string
    {
        $iban = strtoupper(preg_replace('/\s+/', '', $iban) ?? '');
        $bic = strtoupper(preg_replace('/\s+/', '', (string) $bic) ?? '');
        $name = self::field($name, 70);
        if ($currency !== 'EUR' || $amountMinor < 1 || $amountMinor > self::MAX_AMOUNT_MINOR || $name === '' || !self::validIban($iban)) {
            return null;
        }
        if ($bic !== '' && preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic) !== 1) {
            $bic = ''; // optional in version 002 — a malformed one would only break the code
        }

        $payload = implode("\n", [
            'BCD',
            '002',
            '1',        // UTF-8
            'SCT',
            $bic,
            $name,
            $iban,
            \sprintf('EUR%d.%02d', intdiv($amountMinor, 100), $amountMinor % 100),
            '',         // purpose code
            '',         // structured creditor reference (not used: free text below)
            self::field($reference, 140),
        ]);

        return \strlen($payload) <= self::MAX_BYTES ? $payload : null;
    }

    /** Inline SVG (no XML prolog), sized by the surrounding CSS; 2 modules of quiet zone built in. */
    public static function svg(string $payload): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(240, 2), new SvgImageBackEnd()));
        // The payload declares UTF-8 (character set 1); bacon's default is ISO-8859-1.
        $svg = $writer->writeString($payload, 'UTF-8', ErrorCorrectionLevel::M());

        return trim((string) preg_replace('/^<\?xml[^>]*>\s*/', '', $svg));
    }

    private static function field(string $value, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/[\r\n\t]+/', ' ', $value)), 0, $max);
    }

    /** ISO 13616 mod-97 check. */
    private static function validIban(string $iban): bool
    {
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) !== 1) {
            return false;
        }
        $digits = '';
        foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $ch) {
            $digits .= ctype_alpha($ch) ? (string) (\ord($ch) - 55) : $ch;
        }
        $rest = 0;
        foreach (str_split($digits, 7) as $chunk) {
            $rest = (int) (($rest . $chunk) % 97);
        }

        return $rest === 1;
    }
}
