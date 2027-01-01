<?php

declare(strict_types=1);

namespace App\Erp\Accounting\Datev;

/**
 * DATEV-Format "Buchungsstapel" (EXTF, header version 700, category 21,
 * format version 13): the file a tax consultant imports into DATEV
 * Rechnungswesen.
 *
 * The rules the format imposes and the import enforces:
 *  - Windows-1252, fields separated by ";", CRLF line ends;
 *  - text fields in double quotes (quotes doubled), numbers bare with a
 *    decimal comma;
 *  - line 1 the header (who, for whom, which period), line 2 the 125
 *    column names, then one line per booking;
 *  - Belegdatum as DDMM — the year comes from the header period, so a batch
 *    never spans two fiscal years;
 *  - amounts always positive, the direction in Soll/Haben-Kennzeichen
 *    (seen from "Konto").
 */
final class ExtfWriter
{
    public const array COLUMNS = [
        'Umsatz (ohne Soll/Haben-Kz)', 'Soll/Haben-Kennzeichen', 'WKZ Umsatz', 'Kurs', 'Basis-Umsatz', 'WKZ Basis-Umsatz', 'Konto',
        'Gegenkonto (ohne BU-Schlüssel)', 'BU-Schlüssel', 'Belegdatum', 'Belegfeld 1', 'Belegfeld 2', 'Skonto', 'Buchungstext', 'Postensperre',
        'Diverse Adressnummer', 'Geschäftspartnerbank', 'Sachverhalt', 'Zinssperre', 'Beleglink', 'Beleginfo - Art 1', 'Beleginfo - Inhalt 1',
        'Beleginfo - Art 2', 'Beleginfo - Inhalt 2', 'Beleginfo - Art 3', 'Beleginfo - Inhalt 3', 'Beleginfo - Art 4', 'Beleginfo - Inhalt 4',
        'Beleginfo - Art 5', 'Beleginfo - Inhalt 5', 'Beleginfo - Art 6', 'Beleginfo - Inhalt 6', 'Beleginfo - Art 7', 'Beleginfo - Inhalt 7',
        'Beleginfo - Art 8', 'Beleginfo - Inhalt 8', 'KOST1 - Kostenstelle', 'KOST2 - Kostenstelle', 'Kost-Menge', 'EU-Land u. UStID (Bestimmung)',
        'EU-Steuersatz (Bestimmung)', 'Abw. Versteuerungsart', 'Sachverhalt L+L', 'Funktionsergänzung L+L', 'BU 49 Hauptfunktionstyp',
        'BU 49 Hauptfunktionsnummer', 'BU 49 Funktionsergänzung', 'Zusatzinformation - Art 1', 'Zusatzinformation- Inhalt 1',
        'Zusatzinformation - Art 2', 'Zusatzinformation- Inhalt 2', 'Zusatzinformation - Art 3', 'Zusatzinformation- Inhalt 3',
        'Zusatzinformation - Art 4', 'Zusatzinformation- Inhalt 4', 'Zusatzinformation - Art 5', 'Zusatzinformation- Inhalt 5',
        'Zusatzinformation - Art 6', 'Zusatzinformation- Inhalt 6', 'Zusatzinformation - Art 7', 'Zusatzinformation- Inhalt 7',
        'Zusatzinformation - Art 8', 'Zusatzinformation- Inhalt 8', 'Zusatzinformation - Art 9', 'Zusatzinformation- Inhalt 9',
        'Zusatzinformation - Art 10', 'Zusatzinformation- Inhalt 10', 'Zusatzinformation - Art 11', 'Zusatzinformation- Inhalt 11',
        'Zusatzinformation - Art 12', 'Zusatzinformation- Inhalt 12', 'Zusatzinformation - Art 13', 'Zusatzinformation- Inhalt 13',
        'Zusatzinformation - Art 14', 'Zusatzinformation- Inhalt 14', 'Zusatzinformation - Art 15', 'Zusatzinformation- Inhalt 15',
        'Zusatzinformation - Art 16', 'Zusatzinformation- Inhalt 16', 'Zusatzinformation - Art 17', 'Zusatzinformation- Inhalt 17',
        'Zusatzinformation - Art 18', 'Zusatzinformation- Inhalt 18', 'Zusatzinformation - Art 19', 'Zusatzinformation- Inhalt 19',
        'Zusatzinformation - Art 20', 'Zusatzinformation- Inhalt 20', 'Stück', 'Gewicht', 'Zahlweise', 'Forderungsart', 'Veranlagungsjahr',
        'Zugeordnete Fälligkeit', 'Skontotyp', 'Auftragsnummer', 'Buchungstyp', 'USt-Schlüssel (Anzahlungen)', 'EU-Mitgliedstaat (Anzahlungen)',
        'Sachverhalt L+L (Anzahlungen)', 'EU-Steuersatz (Anzahlungen)', 'Erlöskonto (Anzahlungen)', 'Herkunft-Kz', 'Leerfeld', 'KOST-Datum',
        'SEPA-Mandatsreferenz', 'Skontosperre', 'Gesellschaftername', 'Beteiligtennummer', 'Identifikationsnummer', 'Zeichnernummer',
        'Postensperre bis', 'Bezeichnung SoBil-Sachverhalt', 'Kennzeichen SoBil-Buchung', 'Festschreibung', 'Leistungsdatum',
        'Datum Zuord. Steuerperiode', 'Fälligkeit', 'Generalumkehr (GU)', 'Steuersatz', 'Land', 'Abrechnungsreferenz', 'BVV-Position',
        'EU-Mitgliedstaat u. UStID (Ursprung)', 'EU-Steuersatz (Ursprung)', 'Abw. Skontokonto',
    ];

    private const int BELEGLINK = 19;
    private const int FESTSCHREIBUNG = 113;
    private const int LEISTUNGSDATUM = 114;
    private const int FAELLIGKEIT = 116;

    /**
     * @param array{consultant: int, client: int, fiscalYearStart: \DateTimeImmutable, accountLength: int, from: \DateTimeImmutable, to: \DateTimeImmutable, label: string, locked: bool, currency: string, chart: string, exportedBy: string, createdAt: \DateTimeImmutable} $header
     * @param list<DatevBooking> $bookings
     */
    public static function write(array $header, array $bookings): string
    {
        $lines = [self::header($header), implode(';', self::COLUMNS)];
        foreach ($bookings as $b) {
            $lines[] = self::row($b, $header['locked']);
        }

        $csv = implode("\r\n", $lines) . "\r\n";
        // Characters Windows-1252 lacks become "?" rather than failing the export.
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $csv);

        return $converted === false ? (string) mb_convert_encoding($csv, 'Windows-1252', 'UTF-8') : $converted;
    }

    /** @param array<string, mixed> $h */
    private static function header(array $h): string
    {
        $fields = [
            self::text('EXTF'), '700', '21', self::text('Buchungsstapel'), '13',
            $h['createdAt']->format('YmdHis') . substr($h['createdAt']->format('u'), 0, 3),
            '', self::text('WT'), self::text(self::clip($h['exportedBy'], 25)), self::text(''),
            (string) $h['consultant'], (string) $h['client'],
            $h['fiscalYearStart']->format('Ymd'), (string) $h['accountLength'],
            $h['from']->format('Ymd'), $h['to']->format('Ymd'),
            self::text(self::clip($h['label'], 30)), self::text(''),
            '1', '0', $h['locked'] ? '1' : '0', self::text($h['currency']),
            '', self::text(''), '', '',
            self::text(substr($h['chart'], -2)), '', '', self::text(''), self::text(''),
        ];

        return implode(';', $fields);
    }

    private static function row(DatevBooking $b, bool $locked): string
    {
        $f = array_fill(0, \count(self::COLUMNS), '');
        $f[0] = self::amount($b->amountMinor);
        $f[1] = self::text($b->debit ? 'S' : 'H');
        $f[2] = self::text($b->currency);
        $f[6] = $b->account;
        $f[7] = $b->contraAccount;
        $f[8] = self::text($b->buKey ?? '');
        $f[9] = $b->date->format('dm');
        $f[10] = self::text(self::belegfeld($b->reference));
        $f[13] = self::text(self::clip($b->text, 60));
        $f[self::BELEGLINK] = self::text($b->documentGuid !== null ? 'BEDI "' . $b->documentGuid . '"' : '');
        $f[self::FESTSCHREIBUNG] = $locked ? '1' : '0';
        $f[self::LEISTUNGSDATUM] = $b->serviceDate?->format('dmY') ?? '';
        $f[self::FAELLIGKEIT] = $b->dueDate?->format('dmY') ?? '';

        return implode(';', $f);
    }

    /** 12345 → "123,45" */
    public static function amount(int $minor): string
    {
        $abs = abs($minor);

        return intdiv($abs, 100) . ',' . str_pad((string) ($abs % 100), 2, '0', \STR_PAD_LEFT);
    }

    /** Belegfeld 1: at most 36 of A–Z 0–9 $ & % * + - / (DATEV's open-item key). */
    public static function belegfeld(string $value): string
    {
        return substr((string) preg_replace('~[^A-Z0-9$&%*+\-/]~', '', strtoupper($value)), 0, 36);
    }

    private static function text(string $value): string
    {
        // No line breaks inside a field: the import reads line by line.
        return '"' . str_replace('"', '""', str_replace(["\r", "\n"], ' ', $value)) . '"';
    }

    private static function clip(string $value, int $max): string
    {
        return mb_substr(trim($value), 0, $max);
    }
}
