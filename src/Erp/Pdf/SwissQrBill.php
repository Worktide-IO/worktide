<?php

declare(strict_types=1);

namespace App\Erp\Pdf;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/**
 * Swiss QR-bill (SIX "Swiss Implementation Guidelines QR-bill" 2.3): the
 * payment part that replaced the orange and red payment slips. Swiss and
 * Liechtenstein banking apps expect it for transfers to a CH/LI account.
 *
 * Only structured addresses (type S; the combined type K is no longer
 * accepted since November 2025). Reference:
 *  - QR-IBAN (IID 30000–31999) → QR reference (QRR, 27 digits, mod 10
 *    recursive) — mandatory for a QR-IBAN;
 *  - ordinary IBAN → ISO 11649 creditor reference (SCOR, "RF…") built from
 *    the invoice number, so payments can be matched automatically later.
 *
 * Returns null whenever a valid bill is impossible; the PDF then falls back
 * to the EPC code or prints none — a bill the bank app rejects is worse.
 */
final class SwissQrBill
{
    private const int MAX_AMOUNT_MINOR = 99_999_999_999; // 999 999 999.99
    private const int MAX_PAYLOAD = 997;

    public static function appliesTo(string $iban, string $currency): bool
    {
        $iban = self::compactIban($iban);

        return \in_array($currency, ['CHF', 'EUR'], true)
            && preg_match('/^(CH|LI)\d{7}[A-Z0-9]{12}$/', $iban) === 1
            && self::validIban($iban);
    }

    public static function isQrIban(string $iban): bool
    {
        $iid = (int) substr(self::compactIban($iban), 4, 5);

        return $iid >= 30000 && $iid <= 31999;
    }

    /**
     * @param array{name: string, street: ?string, buildingNumber?: ?string, postalCode: ?string, town: ?string, country: ?string}      $creditor
     * @param array{name: string, street: ?string, buildingNumber?: ?string, postalCode: ?string, town: ?string, country: ?string}|null $debtor
     *
     * @return array{payload: string, iban: string, referenceType: string, reference: string, message: string, creditor: list<string>, debtor: list<string>|null, amount: string, currency: string}|null
     */
    public static function build(array $creditor, string $iban, int $amountMinor, string $currency, ?array $debtor, string $documentNumber): ?array
    {
        $iban = self::compactIban($iban);
        if (!self::appliesTo($iban, $currency) || $amountMinor < 1 || $amountMinor > self::MAX_AMOUNT_MINOR) {
            return null;
        }
        $creditorFields = self::address($creditor);
        if ($creditorFields === null) {
            return null;
        }
        $debtorFields = $debtor !== null ? self::address($debtor) : null;

        if (self::isQrIban($iban)) {
            $type = 'QRR';
            $reference = self::qrReference($documentNumber);
        } else {
            $type = 'SCOR';
            $reference = self::creditorReference($documentNumber);
        }
        if ($reference === null) {
            return null;
        }
        $message = self::text($documentNumber, 140);
        $amount = \sprintf('%d.%02d', intdiv($amountMinor, 100), $amountMinor % 100);

        $lines = [
            'SPC', '0200', '1',
            $iban,
            ...$creditorFields,
            '', '', '', '', '', '', '', // ultimate creditor: reserved, must stay empty
            $amount,
            $currency,
            ...($debtorFields ?? ['', '', '', '', '', '', '']),
            $type,
            $reference,
            $message,
            'EPD',
        ];
        $payload = implode("\n", $lines);
        if (mb_strlen($payload) > self::MAX_PAYLOAD) {
            return null;
        }

        return [
            'payload' => $payload,
            'iban' => trim(chunk_split($iban, 4, ' ')),
            'referenceType' => $type,
            'reference' => self::formatReference($type, $reference),
            'message' => $message,
            'creditor' => self::printable($creditorFields),
            'debtor' => $debtorFields !== null ? self::printable($debtorFields) : null,
            'amount' => number_format($amountMinor / 100, 2, '.', ' '),
            'currency' => $currency,
        ];
    }

    /**
     * 46 × 46 mm code, no quiet zone (the layout keeps 5 mm around it), error
     * correction M, with the Swiss cross (7 × 7 mm) in the centre as the
     * guidelines require. Units are millimetres.
     */
    public static function svg(string $payload): string
    {
        $matrix = Encoder::encode($payload, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $n = $matrix->getWidth();
        $path = '';
        for ($y = 0; $y < $n; ++$y) {
            for ($x = 0; $x < $n; ++$x) {
                if ($matrix->get($x, $y) === 1) {
                    $path .= "M{$x} {$y}h1v1h-1z";
                }
            }
        }
        $scale = 46 / $n;
        // Swiss cross: 7 mm white square, 6 mm black square, cross 20/32 of it with arms 6/32 wide (flag proportions).
        $cross = '<rect x="19.5" y="19.5" width="7" height="7" fill="#fff"/>'
            . '<rect x="20" y="20" width="6" height="6" fill="#000"/>'
            . '<rect x="22.4375" y="21.125" width="1.125" height="3.75" fill="#fff"/>'
            . '<rect x="21.125" y="22.4375" width="3.75" height="1.125" fill="#fff"/>';

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 46 46" width="46mm" height="46mm" shape-rendering="crispEdges">'
            . '<g transform="scale(' . round($scale, 6) . ')"><path fill="#000" d="' . $path . '"/></g>'
            . $cross . '</svg>';
    }

    /**
     * ISO 11649: "RF" + two check digits + up to 21 alphanumerics, derived
     * from the invoice number ("RE-2027-00042" → RF..RE202700042).
     */
    public static function creditorReference(string $number): ?string
    {
        $core = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $number));
        if ($core === '' || \strlen($core) > 21) {
            return null;
        }
        $check = 98 - self::mod97($core . 'RF00');

        return \sprintf('RF%02d%s', $check, $core);
    }

    /**
     * QR reference: 26 digits + check digit (mod 10 recursive). The digits of
     * the invoice number, left-padded with zeros; the number range keeps them
     * unique per workspace.
     */
    public static function qrReference(string $number): ?string
    {
        $digits = (string) preg_replace('/\D/', '', $number);
        // All zeros only for the draft preview's placeholder "0" — a posted invoice always has a number.
        if ($digits === '' || \strlen($digits) > 26 || (ltrim($digits, '0') === '' && $number !== '0')) {
            return null;
        }
        $digits = str_pad($digits, 26, '0', \STR_PAD_LEFT);

        return $digits . self::mod10Recursive($digits);
    }

    public static function mod10Recursive(string $digits): int
    {
        $table = [0, 9, 4, 6, 8, 2, 7, 1, 3, 5];
        $carry = 0;
        foreach (str_split($digits) as $d) {
            $carry = $table[($carry + (int) $d) % 10];
        }

        return (10 - $carry) % 10;
    }

    /**
     * Structured address (type S): name, street, building number, postal
     * code, town, country. Name, postal code, town and country are required.
     *
     * @param array{name: string, street: ?string, buildingNumber?: ?string, postalCode: ?string, town: ?string, country: ?string} $a
     * @return list<string>|null
     */
    private static function address(array $a): ?array
    {
        $country = strtoupper(trim((string) ($a['country'] ?? '')));
        $fields = [
            'S',
            self::text($a['name'], 70),
            self::text((string) ($a['street'] ?? ''), 70),
            self::text((string) ($a['buildingNumber'] ?? ''), 16),
            self::text((string) ($a['postalCode'] ?? ''), 16),
            self::text((string) ($a['town'] ?? ''), 35),
            $country,
        ];
        if ($fields[1] === '' || $fields[4] === '' || $fields[5] === '' || preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            return null;
        }

        return $fields;
    }

    /**
     * The address lines as printed: name, street + number, country-postcode town.
     *
     * @param list<string> $f
     * @return list<string>
     */
    private static function printable(array $f): array
    {
        return array_values(array_filter([
            $f[1],
            trim($f[2] . ' ' . $f[3]),
            ($f[6] !== 'CH' && $f[6] !== 'LI' ? $f[6] . '-' : '') . $f[4] . ' ' . $f[5],
        ], static fn (string $l): bool => trim($l) !== ''));
    }

    /** QRR in blocks of 2 + 5×5, SCOR in blocks of 4 — as the guidelines print them. */
    private static function formatReference(string $type, string $ref): string
    {
        if ($type === 'QRR') {
            return substr($ref, 0, 2) . ' ' . trim(chunk_split(substr($ref, 2), 5, ' '));
        }

        return trim(chunk_split($ref, 4, ' '));
    }

    /**
     * Only the character set the guidelines allow (Latin incl. Latin-1
     * Supplement and Latin Extended-A, plus Ș ș Ț ț €); anything else
     * becomes a full stop rather than making the bill invalid.
     */
    private static function text(string $value, int $max): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        $value = (string) preg_replace('/[^\x{20}-\x{7E}\x{A0}-\x{17F}\x{218}-\x{21B}\x{20AC}]/u', '.', $value);

        return mb_substr($value, 0, $max);
    }

    private static function compactIban(string $iban): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $iban));
    }

    private static function validIban(string $iban): bool
    {
        return self::mod97(substr($iban, 4) . substr($iban, 0, 4)) === 1;
    }

    /** Remainder mod 97 of an alphanumeric string with letters as 10–35 (ISO 7064). */
    private static function mod97(string $value): int
    {
        $digits = '';
        foreach (str_split($value) as $ch) {
            $digits .= ctype_alpha($ch) ? (string) (\ord($ch) - 55) : $ch;
        }
        $rest = 0;
        foreach (str_split($digits, 7) as $chunk) {
            $rest = (int) (($rest . $chunk) % 97);
        }

        return $rest;
    }
}
