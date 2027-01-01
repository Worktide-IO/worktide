<?php

declare(strict_types=1);

namespace App\Erp\Banking;

/**
 * Reads ISO 20022 cash management messages as banks deliver them:
 * camt.053 (statement), camt.054 (debit/credit notification) and camt.052
 * (intraday report), every version from .001.02 to .001.13 — versions are
 * matched by local element names, so a new namespace needs no change.
 * A ZIP holding several such files (usual at German savings banks) is read
 * file by file.
 *
 * Only booked entries count (status BOOK); pending and informational ones
 * are skipped. A batch entry whose transaction details carry their own
 * amounts becomes one transaction per detail; otherwise the entry is one
 * transaction with the first detail's parties.
 */
final class CamtParser
{
    /** ISO 4217 currencies with no minor unit; three-decimal ones are not traded here. */
    private const array ZERO_DECIMALS = ['JPY', 'KRW', 'ISK', 'CLP', 'VND', 'XOF', 'XAF'];

    private const array CONTAINERS = [
        'BkToCstmrStmt' => ['Stmt', 'camt.053'],
        'BkToCstmrDbtCdtNtfctn' => ['Ntfctn', 'camt.054'],
        'BkToCstmrAcctRpt' => ['Rpt', 'camt.052'],
    ];

    /**
     * @return list<ParsedStatement>
     *
     * @throws NotACamtFileException
     */
    public function parse(string $bytes): array
    {
        if (str_starts_with($bytes, "PK\x03\x04")) {
            return $this->parseZip($bytes);
        }

        return $this->parseXml($bytes);
    }

    /** @return list<ParsedStatement> */
    private function parseZip(string $bytes): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'camt');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        try {
            if ($zip->open($tmp) !== true) {
                throw new NotACamtFileException('This ZIP archive cannot be opened.');
            }
            $names = [];
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $name = (string) $zip->getNameIndex($i);
                if (str_ends_with(strtolower($name), '.xml') && !str_starts_with(basename($name), '.')) {
                    $names[] = $name;
                }
            }
            // A zip bomb is a real risk with uploads: cap count and size before reading.
            if ($names === [] || \count($names) > 500) {
                throw new NotACamtFileException('The ZIP archive holds no camt files.');
            }
            sort($names);
            $out = [];
            foreach ($names as $name) {
                $stat = $zip->statName($name);
                if ($stat === false || $stat['size'] > 50_000_000) {
                    throw new NotACamtFileException('A file in the ZIP archive is too large.');
                }
                foreach ($this->parseXml((string) $zip->getFromName($name)) as $statement) {
                    $out[] = $statement;
                }
            }

            return $out;
        } finally {
            $zip->close();
            @unlink($tmp);
        }
    }

    /** @return list<ParsedStatement> */
    private function parseXml(string $xml): array
    {
        $doc = new \DOMDocument();
        // LIBXML_NONET: never fetch external entities or DTDs; no LIBXML_NOENT, so entities are not expanded.
        $previous = libxml_use_internal_errors(true);
        $ok = $xml !== '' && $doc->loadXML($xml, \LIBXML_NONET | \LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$ok || $doc->documentElement === null) {
            throw new NotACamtFileException('This is not a camt file (camt.052, camt.053 or camt.054).');
        }
        if ($doc->doctype !== null) {
            throw new NotACamtFileException('This is not a camt file (camt.052, camt.053 or camt.054).');
        }
        $xp = new \DOMXPath($doc);

        foreach (self::CONTAINERS as $container => [$item, $format]) {
            $root = $xp->query('/*[local-name()="Document"]/*[local-name()="' . $container . '"]')->item(0);
            if (!$root instanceof \DOMElement) {
                continue;
            }
            $messageId = self::text($xp, './*[local-name()="GrpHdr"]/*[local-name()="MsgId"]', $root);
            $out = [];
            foreach (self::children($root, $item) as $stmt) {
                $out[] = $this->statement($xp, $stmt, $format, $messageId);
            }

            return $out;
        }

        throw new NotACamtFileException('This is not a camt file (camt.052, camt.053 or camt.054).');
    }

    private function statement(\DOMXPath $xp, \DOMElement $stmt, string $format, ?string $messageId): ParsedStatement
    {
        $iban = self::text($xp, './*[local-name()="Acct"]/*[local-name()="Id"]/*[local-name()="IBAN"]', $stmt);
        $currency = self::text($xp, './*[local-name()="Acct"]/*[local-name()="Ccy"]', $stmt);
        $from = self::date(self::text($xp, './*[local-name()="FrToDt"]/*[local-name()="FrDtTm"]', $stmt));
        $to = self::date(self::text($xp, './*[local-name()="FrToDt"]/*[local-name()="ToDtTm"]', $stmt));

        $transactions = [];
        foreach (self::children($stmt, 'Ntry') as $entry) {
            foreach ($this->entry($xp, $entry, $iban) as $t) {
                $transactions[] = $t;
            }
        }
        if ($transactions !== []) {
            $dates = array_map(static fn (ParsedTransaction $t) => $t->bookingDate, $transactions);
            $from ??= min($dates);
            $to ??= max($dates);
        }

        return new ParsedStatement($format, $messageId, $iban === null ? null : strtoupper($iban), $currency, $from, $to, $transactions);
    }

    /** @return list<ParsedTransaction> */
    private function entry(\DOMXPath $xp, \DOMElement $entry, ?string $accountIban): array
    {
        // Sts is text up to v7 and Sts/Cd from v8 on.
        $status = self::text($xp, './*[local-name()="Sts"]/*[local-name()="Cd"]', $entry) ?? self::text($xp, './*[local-name()="Sts"]', $entry);
        if ($status !== null && strtoupper($status) !== 'BOOK') {
            return [];
        }
        $amountNode = self::child($entry, 'Amt');
        if ($amountNode === null) {
            return [];
        }
        $currency = strtoupper($amountNode->getAttribute('Ccy'));
        $credit = strtoupper((string) self::text($xp, './*[local-name()="CdtDbtInd"]', $entry)) === 'CRDT';
        $entryMinor = self::minor(trim($amountNode->textContent), $currency);
        $booking = self::date(self::text($xp, './*[local-name()="BookgDt"]/*[local-name()="Dt"]', $entry) ?? self::text($xp, './*[local-name()="BookgDt"]/*[local-name()="DtTm"]', $entry));
        $value = self::date(self::text($xp, './*[local-name()="ValDt"]/*[local-name()="Dt"]', $entry) ?? self::text($xp, './*[local-name()="ValDt"]/*[local-name()="DtTm"]', $entry));
        $booking ??= $value;
        if ($booking === null || $entryMinor === null || $currency === '') {
            return [];
        }
        $entryRef = self::text($xp, './*[local-name()="AcctSvcrRef"]', $entry);
        $info = self::text($xp, './*[local-name()="AddtlNtryInf"]', $entry);

        $details = [];
        foreach (self::children($entry, 'NtryDtls') as $nd) {
            foreach (self::children($nd, 'TxDtls') as $td) {
                $details[] = $td;
            }
        }

        // Split a batch only when every detail states its own amount and they add up.
        $split = \count($details) > 1;
        $amounts = [];
        if ($split) {
            foreach ($details as $td) {
                $a = self::detailAmount($xp, $td, $currency);
                if ($a === null) {
                    $split = false;
                    break;
                }
                $amounts[] = $a;
            }
            if ($split && array_sum($amounts) !== $entryMinor) {
                $split = false;
            }
        }

        $out = [];
        $parts = $split ? $details : [$details[0] ?? null];
        foreach ($parts as $i => $td) {
            $minor = $split ? $amounts[$i] : $entryMinor;
            $party = $credit ? 'Dbtr' : 'Cdtr';
            $name = $iban = $remittance = $reference = $e2e = $txRef = null;
            if ($td instanceof \DOMElement) {
                // Party name: RltdPties/Dbtr/Nm up to v7, RltdPties/Dbtr/Pty/Nm from v8; UltmtDbtr is who really paid.
                $name = self::text($xp, './*[local-name()="RltdPties"]/*[local-name()="Ultmt' . $party . '"]//*[local-name()="Nm"]', $td)
                    ?? self::text($xp, './*[local-name()="RltdPties"]/*[local-name()="' . $party . '"]//*[local-name()="Nm"]', $td);
                $iban = self::text($xp, './*[local-name()="RltdPties"]/*[local-name()="' . $party . 'Acct"]/*[local-name()="Id"]/*[local-name()="IBAN"]', $td);
                $lines = [];
                foreach ($xp->query('./*[local-name()="RmtInf"]/*[local-name()="Ustrd"]', $td) as $u) {
                    $lines[] = trim($u->textContent);
                }
                $remittance = $lines === [] ? null : implode(' ', array_filter($lines, static fn ($l) => $l !== ''));
                $reference = self::text($xp, './*[local-name()="RmtInf"]/*[local-name()="Strd"]/*[local-name()="CdtrRefInf"]/*[local-name()="Ref"]', $td);
                $e2e = self::text($xp, './*[local-name()="Refs"]/*[local-name()="EndToEndId"]', $td);
                if ($e2e !== null && strtoupper($e2e) === 'NOTPROVIDED') {
                    $e2e = null;
                }
                $txRef = self::text($xp, './*[local-name()="Refs"]/*[local-name()="AcctSvcrRef"]', $td)
                    ?? self::text($xp, './*[local-name()="Refs"]/*[local-name()="TxId"]', $td);
            }
            $remittance = $remittance !== null && $remittance !== '' ? $remittance : $info;

            $signed = $credit ? $minor : -$minor;
            $fingerprint = hash('sha256', implode('|', [
                $accountIban ?? '',
                $booking->format('Y-m-d'),
                (string) $signed,
                $currency,
                $entryRef ?? '',
                $txRef ?? '',
                $e2e ?? '',
                $iban ?? '',
                $remittance ?? '',
                // Two identical transactions in one entry (same payer, amount and text) stay two.
                (string) $i,
            ]));

            $out[] = new ParsedTransaction(
                $booking,
                $value,
                $signed,
                $currency,
                $name,
                $iban === null ? null : strtoupper(str_replace(' ', '', $iban)),
                $remittance,
                $reference === null ? null : str_replace(' ', '', $reference),
                $e2e,
                $fingerprint,
            );
        }

        return $out;
    }

    private static function detailAmount(\DOMXPath $xp, \DOMElement $td, string $currency): ?int
    {
        // v2–v7: AmtDtls/TxAmt/Amt; v8+: Amt directly under TxDtls.
        $node = $xp->query('./*[local-name()="Amt"]', $td)->item(0)
            ?? $xp->query('./*[local-name()="AmtDtls"]/*[local-name()="TxAmt"]/*[local-name()="Amt"]', $td)->item(0);
        if (!$node instanceof \DOMElement) {
            return null;
        }
        $ccy = strtoupper($node->getAttribute('Ccy'));
        if ($ccy !== '' && $ccy !== $currency) {
            return null;
        }

        return self::minor(trim($node->textContent), $currency);
    }

    /** "1234.5" → 123450 for EUR, without float rounding. */
    public static function minor(string $decimal, string $currency): ?int
    {
        if (preg_match('/^(\d{1,15})(?:\.(\d{1,5}))?$/', $decimal, $m) !== 1) {
            return null;
        }
        $places = \in_array($currency, self::ZERO_DECIMALS, true) ? 0 : 2;
        $fraction = str_pad($m[2] ?? '', $places, '0');
        if (\strlen($fraction) > $places && rtrim(substr($fraction, $places), '0') !== '') {
            return null;
        }

        return (int) ($m[1] . substr($fraction, 0, $places));
    }

    private static function date(?string $raw): ?\DateTimeImmutable
    {
        if ($raw === null || preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m) !== 1) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $m[1]);

        return $d === false ? null : $d;
    }

    private static function text(\DOMXPath $xp, string $path, \DOMNode $ctx): ?string
    {
        $n = $xp->query($path, $ctx)->item(0);
        if ($n === null) {
            return null;
        }
        $v = trim((string) preg_replace('/\s+/u', ' ', $n->textContent));

        return $v === '' ? null : $v;
    }

    private static function child(\DOMElement $parent, string $local): ?\DOMElement
    {
        foreach ($parent->childNodes as $c) {
            if ($c instanceof \DOMElement && $c->localName === $local) {
                return $c;
            }
        }

        return null;
    }

    /** @return list<\DOMElement> */
    private static function children(\DOMElement $parent, string $local): array
    {
        $out = [];
        foreach ($parent->childNodes as $c) {
            if ($c instanceof \DOMElement && $c->localName === $local) {
                $out[] = $c;
            }
        }

        return $out;
    }
}
