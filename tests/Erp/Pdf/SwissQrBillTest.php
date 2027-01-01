<?php

declare(strict_types=1);

namespace App\Tests\Erp\Pdf;

use App\Erp\Pdf\SwissQrBill;
use PHPUnit\Framework\TestCase;

/**
 * Payloads were cross-checked against the independent Python implementation
 * `qrbill` 1.3.1 (identical apart from the house number, which type S allows
 * inside the street line); the expected values below come from that run.
 */
final class SwissQrBillTest extends TestCase
{
    private const array CREDITOR = ['name' => 'Ärzte & Söhne GmbH', 'street' => 'Bahnhofstrasse 12', 'postalCode' => '8001', 'town' => 'Zürich', 'country' => 'CH'];
    private const array DEBTOR = ['name' => 'Müller, Hans', 'street' => 'Hauptstraße 5', 'postalCode' => '64283', 'town' => 'Darmstadt', 'country' => 'DE'];

    public function testQrIbanGetsAQrReference(): void
    {
        $bill = SwissQrBill::build(self::CREDITOR, 'CH44 3199 9123 0008 8901 2', 194975, 'CHF', self::DEBTOR, 'RE-2027-00042');
        self::assertNotNull($bill);
        $lines = explode("\n", $bill['payload']);
        self::assertCount(31, $lines);
        self::assertSame(['SPC', '0200', '1', 'CH4431999123000889012', 'S', 'Ärzte & Söhne GmbH', 'Bahnhofstrasse 12', '', '8001', 'Zürich', 'CH'], \array_slice($lines, 0, 11));
        self::assertSame(array_fill(0, 7, ''), \array_slice($lines, 11, 7), 'ultimate creditor stays empty');
        self::assertSame(['1949.75', 'CHF', 'S', 'Müller, Hans', 'Hauptstraße 5', '', '64283', 'Darmstadt', 'DE'], \array_slice($lines, 18, 9));
        self::assertSame(['QRR', '000000000000000002027000425', 'RE-2027-00042', 'EPD'], \array_slice($lines, 27));
        self::assertSame('00 00000 00000 00000 20270 00425', $bill['reference']);
        self::assertSame('1 949.75', $bill['amount']);
        self::assertSame(['Müller, Hans', 'Hauptstraße 5', 'DE-64283 Darmstadt'], $bill['debtor'], 'foreign postcode with country prefix');
        self::assertSame(['Ärzte & Söhne GmbH', 'Bahnhofstrasse 12', '8001 Zürich'], $bill['creditor'], 'no prefix for CH/LI');
    }

    public function testOrdinaryIbanGetsACreditorReference(): void
    {
        $bill = SwissQrBill::build(self::CREDITOR, 'CH9300762011623852957', 100, 'EUR', null, 'INV/2027/7');
        self::assertNotNull($bill);
        $lines = explode("\n", $bill['payload']);
        self::assertSame(['1.00', 'EUR'], \array_slice($lines, 18, 2));
        self::assertSame(array_fill(0, 7, ''), \array_slice($lines, 20, 7), 'no debtor → empty block');
        self::assertSame(['SCOR', 'RF41INV20277'], \array_slice($lines, 27, 2));
        self::assertNull($bill['debtor']);
        self::assertSame('RF77RE202700042', SwissQrBill::creditorReference('RE-2027-00042'));
        self::assertSame('RF91R99', SwissQrBill::creditorReference('R-99'));
    }

    public function testOnlySwissAndLiechtensteinAccountsInChfOrEur(): void
    {
        self::assertTrue(SwissQrBill::appliesTo('LI21 0881 0000 2324 013A A', 'CHF'));
        self::assertTrue(SwissQrBill::appliesTo('CH9300762011623852957', 'EUR'));
        self::assertFalse(SwissQrBill::appliesTo('CH9300762011623852957', 'USD'));
        self::assertFalse(SwissQrBill::appliesTo('CH9300762011623852958', 'CHF'), 'check digits');
        self::assertFalse(SwissQrBill::appliesTo('DE89370400440532013000', 'EUR'));
        self::assertTrue(SwissQrBill::isQrIban('CH4431999123000889012'));
        self::assertFalse(SwissQrBill::isQrIban('CH9300762011623852957'));
    }

    public function testNoBillRatherThanAnInvalidOne(): void
    {
        $iban = 'CH9300762011623852957';
        self::assertNull(SwissQrBill::build(self::CREDITOR, $iban, 0, 'CHF', null, 'R-1'), 'no amount');
        self::assertNull(SwissQrBill::build(self::CREDITOR, $iban, 100_000_000_000, 'CHF', null, 'R-1'), 'above 999 999 999.99');
        self::assertNotNull(SwissQrBill::build(self::CREDITOR, $iban, 99_999_999_999, 'CHF', null, 'R-1'));
        self::assertNull(SwissQrBill::build(['postalCode' => null] + self::CREDITOR, $iban, 100, 'CHF', null, 'R-1'), 'creditor needs postcode');
        self::assertNull(SwissQrBill::build(self::CREDITOR, $iban, 100, 'CHF', null, 'R-' . str_repeat('9', 21)), 'reference over 25 characters');
        self::assertNull(SwissQrBill::build(self::CREDITOR, 'CH4431999123000889012', 100, 'CHF', null, 'ohne-ziffern'), 'a QR-IBAN needs digits for the QR reference');

        // An incomplete debtor address is left out (the bill gets the blank box), not a reason to drop the bill.
        $bill = SwissQrBill::build(self::CREDITOR, $iban, 100, 'CHF', ['town' => null] + self::DEBTOR, 'R-1');
        self::assertNotNull($bill);
        self::assertNull($bill['debtor']);

        // Characters outside the permitted Latin set become a full stop instead of invalidating the bill.
        $bill = SwissQrBill::build(['name' => 'Łódź 東京 Shop'] + self::CREDITOR, $iban, 100, 'CHF', null, 'R-1');
        self::assertSame('Łódź .. Shop', explode("\n", (string) $bill['payload'])[5]);
    }

    public function testQrReferenceCheckDigit(): void
    {
        // Example from the SIX guidelines: 21 00000 00003 13947 14300 09017.
        self::assertSame(7, SwissQrBill::mod10Recursive('21000000000313947143000901'));
        self::assertSame('210000000003139471430009017', SwissQrBill::qrReference('21000000000313947143000901'));
    }

    public function testSvgCarriesTheSwissCross(): void
    {
        $svg = SwissQrBill::svg("SPC\n0200\n1");
        self::assertStringStartsWith('<svg', $svg);
        self::assertStringContainsString('width="46mm"', $svg);
        self::assertStringContainsString('<rect x="20" y="20" width="6" height="6" fill="#000"/>', $svg);
    }
}
