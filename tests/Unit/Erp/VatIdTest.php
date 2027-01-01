<?php

declare(strict_types=1);

namespace App\Tests\Unit\Erp;

use App\Erp\VatId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Expected results taken from python-stdnum (de.vat, at.uid, ch.uid). */
final class VatIdTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function numbers(): iterable
    {
        yield 'DE valid' => ['DE136695976', true];
        yield 'DE valid 2' => ['DE811907980', true];
        yield 'DE wrong check digit' => ['DE136695970', false];
        yield 'DE sequence' => ['DE123456789', false];
        yield 'DE too short' => ['DE13669597', false];
        yield 'AT valid' => ['ATU13585627', true];
        yield 'AT valid 2' => ['ATU57194903', true];
        yield 'AT wrong check digit' => ['ATU13585626', false];
        yield 'AT without U' => ['AT13585627', false];
        yield 'CH valid' => ['CHE116281710', true];
        yield 'CH valid 2' => ['CHE100155212', true];
        yield 'CH wrong check digit' => ['CHE116281711', false];
        yield 'other EU shape' => ['FR40303265045', true];
        yield 'unknown prefix' => ['US123456789', false];
        yield 'garbage' => ['HALLO', false];
    }

    #[DataProvider('numbers')]
    public function testValidity(string $vatId, bool $valid): void
    {
        self::assertSame($valid, VatId::isValid($vatId));
    }

    public function testNormalize(): void
    {
        self::assertSame('DE136695976', VatId::normalize(' de 136 695 976 '));
        self::assertSame('ATU13585627', VatId::normalize('ATU-135.856.27'));
        self::assertSame('CHE116281710', VatId::normalize('CHE-116.281.710 MWST'));
        self::assertSame('CHE116281710', VatId::normalize('che-116.281.710 tva'));
    }
}
