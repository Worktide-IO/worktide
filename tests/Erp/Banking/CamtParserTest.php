<?php

declare(strict_types=1);

namespace App\Tests\Erp\Banking;

use App\Erp\Banking\CamtParser;
use App\Erp\Banking\NotACamtFileException;
use App\Erp\Banking\ParsedTransaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** ERP E4b — reading camt.052/053/054 as banks deliver them. */
final class CamtParserTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/fixtures/';

    public function testStatementVersion2WithBatchFeeAndPendingEntry(): void
    {
        $statements = (new CamtParser())->parse((string) file_get_contents(self::FIXTURES . 'camt053_v02.xml'));
        self::assertCount(1, $statements);
        $s = $statements[0];
        self::assertSame('camt.053', $s->format);
        self::assertSame('STMT-2026-12-30-001', $s->messageId);
        self::assertSame('DE89370400440532013000', $s->accountIban);
        self::assertSame('EUR', $s->currency);
        self::assertSame('2026-12-30', $s->fromDate?->format('Y-m-d'));

        $t = $s->transactions;
        self::assertCount(4, $t, 'single + batch split in two + fee; the pending entry is skipped');

        self::assertSame(11900, $t[0]->amountMinor);
        self::assertSame('Kunde GmbH', $t[0]->counterpartyName);
        self::assertSame('DE02120300000000202051', $t[0]->counterpartyIban, 'IBAN without spaces');
        self::assertSame('Rechnung RE-2026-00001 vielen Dank', $t[0]->remittance, 'remittance lines joined');
        self::assertSame('E2E-4711', $t[0]->endToEndId);
        self::assertSame('2026-12-30', $t[0]->valueDate?->format('Y-m-d'));

        self::assertSame([10025, 20025], [$t[1]->amountMinor, $t[2]->amountMinor], 'a batch with own amounts is split');
        self::assertSame(['Erste AG', 'Zweite KG'], [$t[1]->counterpartyName, $t[2]->counterpartyName]);
        self::assertNotSame($t[1]->fingerprint, $t[2]->fingerprint);

        self::assertSame(-490, $t[3]->amountMinor, 'debits are negative');
        self::assertSame('Kontoführungsgebühr Dezember', $t[3]->remittance, 'without details the entry info is the text');
        self::assertNull($t[3]->counterpartyName);
    }

    public function testNotificationVersion8WithQrReference(): void
    {
        $s = (new CamtParser())->parse((string) file_get_contents(self::FIXTURES . 'camt054_v08_ch.xml'))[0];
        self::assertSame('camt.054', $s->format);
        self::assertSame('CH4431999123000889012', $s->accountIban);
        self::assertNull($s->currency);
        self::assertCount(1, $s->transactions, 'INFO entries are skipped');
        $t = $s->transactions[0];
        self::assertSame(125000, $t->amountMinor);
        self::assertSame('CHF', $t->currency);
        self::assertSame('Muster Holding AG', $t->counterpartyName, 'the ultimate debtor is who paid');
        self::assertSame('CH9300762011623852957', $t->counterpartyIban);
        self::assertSame('000000000000002027000000427', $t->reference, 'reference without blanks');
        self::assertNull($t->endToEndId, 'NOTPROVIDED is no reference');
        self::assertSame('2026-12-30', $s->fromDate?->format('Y-m-d'), 'period taken from the entries');
    }

    public function testTheSameTransactionHasTheSameFingerprintInAnotherMessage(): void
    {
        $xml = (string) file_get_contents(self::FIXTURES . 'camt053_v02.xml');
        $a = (new CamtParser())->parse($xml)[0]->transactions;
        $b = (new CamtParser())->parse(str_replace(['STMT-2026-12-30-001', 'camt.053.001.02'], ['OTHER-MSG', 'camt.053.001.04'], $xml))[0]->transactions;
        self::assertSame(array_map(static fn (ParsedTransaction $t) => $t->fingerprint, $a), array_map(static fn (ParsedTransaction $t) => $t->fingerprint, $b));
    }

    public function testBatchWhoseAmountsDoNotAddUpStaysOneTransaction(): void
    {
        $xml = str_replace('<Amt Ccy="EUR">200.25</Amt>', '<Amt Ccy="EUR">199.25</Amt>', (string) file_get_contents(self::FIXTURES . 'camt053_v02.xml'));
        $t = (new CamtParser())->parse($xml)[0]->transactions;
        self::assertCount(3, $t);
        self::assertSame(30050, $t[1]->amountMinor);
        self::assertSame('Erste AG', $t[1]->counterpartyName, 'parties of the first detail');
    }

    public function testTwoIdenticalTransactionsInOneBatchStayTwo(): void
    {
        $xml = (string) file_get_contents(self::FIXTURES . 'camt053_v02.xml');
        $xml = str_replace(['200.25', 'Zweite KG', '300.50'], ['100.25', 'Erste AG', '200.50'], $xml);
        $t = (new CamtParser())->parse($xml)[0]->transactions;
        self::assertSame([10025, 10025], [$t[1]->amountMinor, $t[2]->amountMinor]);
        self::assertNotSame($t[1]->fingerprint, $t[2]->fingerprint, 'otherwise the second is dropped as a duplicate');
    }

    public function testZipWithSeveralFiles(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ziptest');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('b/notification.xml', (string) file_get_contents(self::FIXTURES . 'camt054_v08_ch.xml'));
        $zip->addFromString('a/statement.xml', (string) file_get_contents(self::FIXTURES . 'camt053_v02.xml'));
        $zip->addFromString('readme.txt', 'not a statement');
        $zip->addFromString('__MACOSX/._statement.xml', 'junk');
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        $statements = (new CamtParser())->parse($bytes);
        self::assertSame(['camt.053', 'camt.054'], array_map(static fn ($s) => $s->format, $statements), 'sorted by name, non-XML and dot files skipped');
    }

    /** @return iterable<string, array{string}> */
    public static function notCamt(): iterable
    {
        yield 'empty' => [''];
        yield 'garbage' => ['%PDF-1.7 …'];
        yield 'other iso message' => ['<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.001.001.09"><CstmrCdtTrfInitn/></Document>'];
        yield 'external entity' => ['<?xml version="1.0"?><!DOCTYPE d [<!ENTITY x SYSTEM "file:///etc/passwd">]><Document><BkToCstmrStmt><Stmt><Ntry><AddtlNtryInf>&x;</AddtlNtryInf></Ntry></Stmt></BkToCstmrStmt></Document>'];
        yield 'zip without xml' => [self::zipWith(['a.txt' => 'x'])];
    }

    #[DataProvider('notCamt')]
    public function testRejectsWhatIsNoCamtFile(string $bytes): void
    {
        $this->expectException(NotACamtFileException::class);
        (new CamtParser())->parse($bytes);
    }

    public function testMinorUnits(): void
    {
        self::assertSame(123450, CamtParser::minor('1234.5', 'EUR'));
        self::assertSame(100, CamtParser::minor('1', 'EUR'));
        self::assertSame(7, CamtParser::minor('0.07', 'CHF'));
        self::assertSame(1500, CamtParser::minor('1500', 'JPY'));
        self::assertSame(100, CamtParser::minor('1.000', 'EUR'), 'trailing zeros beyond the minor unit are fine');
        self::assertNull(CamtParser::minor('1.005', 'EUR'), 'a fraction of a cent is not');
        self::assertNull(CamtParser::minor('-5.00', 'EUR'), 'the sign comes from CdtDbtInd');
        self::assertNull(CamtParser::minor('1,50', 'EUR'));
    }

    /** @param array<string, string> $files */
    private static function zipWith(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ziptest');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}
