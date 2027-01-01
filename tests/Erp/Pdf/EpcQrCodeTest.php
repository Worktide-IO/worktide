<?php

declare(strict_types=1);

namespace App\Tests\Erp\Pdf;

use App\Erp\Pdf\EpcQrCode;
use PHPUnit\Framework\TestCase;

final class EpcQrCodeTest extends TestCase
{
    public function testPayloadFollowsEpcVersion002(): void
    {
        self::assertSame(
            "BCD\n002\n1\nSCT\nCOBADEFFXXX\nMüller & Söhne GmbH\nDE89370400440532013000\nEUR1234.05\n\n\nRE-2027-00001",
            EpcQrCode::payload('Müller & Söhne GmbH', 'de89 3704 0044 0532 0130 00', 'cobadeffxxx', 123405, 'EUR', 'RE-2027-00001'),
        );
    }

    public function testNoCodeWhenABankAppCouldNotUseIt(): void
    {
        $ok = static fn (array $o = []) => EpcQrCode::payload(...array_replace(['Muster GmbH', 'DE89370400440532013000', null, 10000, 'EUR', 'RE-1'], $o));
        self::assertNotNull($ok());
        self::assertNull($ok([4 => 'CHF']), 'EPC is EUR only');
        self::assertNull($ok([3 => 0]), 'nothing to pay');
        self::assertNull($ok([3 => -500]), 'credit');
        self::assertNull($ok([3 => 100_000_000_000]), 'above 999,999,999.99');
        self::assertNotNull($ok([3 => 99_999_999_999]));
        self::assertNull($ok([1 => 'DE89370400440532013001']), 'IBAN check digits wrong');
        self::assertNull($ok([1 => '']), 'no IBAN in the company profile');
        self::assertNull($ok([0 => '  ']), 'no recipient name');
    }

    public function testFieldsAreSanitisedNotTrusted(): void
    {
        $p = (string) EpcQrCode::payload("Evil\nGmbH", 'DE89370400440532013000', 'NOT-A-BIC', 100, 'EUR', str_repeat('x', 200));
        $lines = explode("\n", $p);
        self::assertCount(11, $lines, 'a newline in a field would shift every following field');
        self::assertSame('Evil GmbH', $lines[5]);
        self::assertSame('', $lines[4], 'malformed BIC left out (optional in 002)');
        self::assertSame(140, mb_strlen($lines[10]));
        self::assertSame('EUR1.00', $lines[7]);
    }

    public function testSvgIsInlineable(): void
    {
        $svg = EpcQrCode::svg((string) EpcQrCode::payload('Muster GmbH', 'DE89370400440532013000', null, 100, 'EUR', 'RE-1'));
        self::assertStringStartsWith('<svg', $svg);
        self::assertStringNotContainsString('<?xml', $svg);
    }
}
