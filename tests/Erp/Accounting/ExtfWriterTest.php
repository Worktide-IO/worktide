<?php

declare(strict_types=1);

namespace App\Tests\Erp\Accounting;

use App\Erp\Accounting\Datev\DatevBooking;
use App\Erp\Accounting\Datev\DatevExporter;
use App\Erp\Accounting\Datev\DocumentXmlWriter;
use App\Erp\Accounting\Datev\ExtfWriter;
use PHPUnit\Framework\TestCase;

final class ExtfWriterTest extends TestCase
{
    public function testHeaderColumnsAndRowsFollowTheFormat(): void
    {
        $csv = ExtfWriter::write([
            'consultant' => 1234567,
            'client' => 12345,
            'fiscalYearStart' => new \DateTimeImmutable('2027-01-01'),
            'accountLength' => 4,
            'from' => new \DateTimeImmutable('2027-01-01'),
            'to' => new \DateTimeImmutable('2027-01-31'),
            'label' => 'Worktide 01.01.27–31.01.27',
            'locked' => true,
            'currency' => 'EUR',
            'chart' => 'skr03',
            'exportedBy' => 'Jürgen "JD" Dörr',
            'createdAt' => new \DateTimeImmutable('2027-02-01 09:05:07.123456'),
        ], [
            new DatevBooking(11900, true, 'EUR', '10042', '8400', new \DateTimeImmutable('2027-01-15'), 're-2027/00001 ü', "Rechnung RE-2027-00001\nMüller", documentGuid: 'ABC', dueDate: new \DateTimeImmutable('2027-01-29'), serviceDate: new \DateTimeImmutable('2027-01-10')),
            new DatevBooking(5, false, 'EUR', '1200', '10042', new \DateTimeImmutable('2027-01-31'), '', str_repeat('x', 80), buKey: '3'),
        ]);

        self::assertStringEndsWith("\r\n", $csv);
        self::assertFalse(mb_check_encoding($csv, 'UTF-8') && str_contains($csv, 'Ã'), 'not double-encoded');
        $lines = explode("\r\n", rtrim(mb_convert_encoding($csv, 'UTF-8', 'Windows-1252'), "\r\n"));
        self::assertCount(4, $lines);

        $h = str_getcsv($lines[0], ';', '"', '');
        self::assertSame(['EXTF', '700', '21', 'Buchungsstapel', '13', '20270201090507123'], \array_slice($h, 0, 6));
        self::assertSame('Jürgen "JD" Dörr', $h[8], 'quotes doubled in the file, read back whole');
        self::assertSame(['1234567', '12345', '20270101', '4', '20270101', '20270131'], \array_slice($h, 10, 6));
        self::assertSame('1', $h[20], 'Festschreibung');
        self::assertSame('EUR', $h[21]);
        self::assertSame('03', $h[26], 'SKR 03');

        $cols = str_getcsv($lines[1], ';', '"', '');
        self::assertCount(125, $cols);
        self::assertSame('Umsatz (ohne Soll/Haben-Kz)', $cols[0]);
        self::assertSame('Beleglink', $cols[19]);

        $r = str_getcsv($lines[2], ';', '"', '');
        self::assertCount(125, $r);
        self::assertSame(['119,00', 'S', 'EUR', '', '', '', '10042', '8400', '', '1501', 'RE-2027/00001'], \array_slice($r, 0, 11));
        self::assertSame('Rechnung RE-2027-00001 Müller', $r[13], 'no line break inside a field');
        self::assertSame('BEDI "ABC"', $r[19]);
        self::assertSame(['1', '10012027', '', '29012027'], \array_slice($r, 113, 4));

        $r2 = str_getcsv($lines[3], ';', '"', '');
        self::assertSame(['0,05', 'H'], \array_slice($r2, 0, 2));
        self::assertSame('3', $r2[8]);
        self::assertSame(60, mb_strlen($r2[13]), 'Buchungstext at most 60');
        self::assertSame('', $r2[19]);
    }

    public function testAmountsAndBelegfeld(): void
    {
        self::assertSame('0,00', ExtfWriter::amount(0));
        self::assertSame('1234,56', ExtfWriter::amount(-123456), 'the sign lives in S/H');
        self::assertSame(str_repeat('A', 36), ExtfWriter::belegfeld(str_repeat('a', 40)));
    }

    public function testFiscalYear(): void
    {
        [$s, $e] = DatevExporter::fiscalYear(new \DateTimeImmutable('2027-03-15'), 7);
        self::assertSame(['2026-07-01', '2027-06-30'], [$s->format('Y-m-d'), $e->format('Y-m-d')]);
        [$s, $e] = DatevExporter::fiscalYear(new \DateTimeImmutable('2027-07-01'), 7);
        self::assertSame(['2027-07-01', '2028-06-30'], [$s->format('Y-m-d'), $e->format('Y-m-d')]);
        [$s, $e] = DatevExporter::fiscalYear(new \DateTimeImmutable('2027-12-31'), 1);
        self::assertSame(['2027-01-01', '2027-12-31'], [$s->format('Y-m-d'), $e->format('Y-m-d')]);
    }

    public function testDocumentXml(): void
    {
        $xml = DocumentXmlWriter::write([['guid' => 'G-1', 'file' => 'RE-1.pdf']], new \DateTimeImmutable('2027-02-01 10:00:00'), 'Worktide');
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($xml));
        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('d', 'http://xml.datev.de/bedi/tps/document/v05.0');
        self::assertSame('G-1', $xp->evaluate('string(//d:document/@guid)'));
        self::assertSame('RE-1.pdf', $xp->evaluate('string(//d:document/d:extension/@name)'));
        self::assertSame('5.0', $xp->evaluate('string(/d:archive/@version)'));
    }
}
