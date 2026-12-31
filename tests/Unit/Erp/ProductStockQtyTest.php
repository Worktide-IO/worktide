<?php

declare(strict_types=1);

namespace App\Tests\Unit\Erp;

use App\Entity\Product;
use PHPUnit\Framework\TestCase;

final class ProductStockQtyTest extends TestCase
{
    public function testNormalisesToFourDecimals(): void
    {
        $p = new Product();
        self::assertSame('12.0000', $p->setStockQty(12)->getStockQty());
        self::assertSame('0.1000', $p->setStockQty(0.1)->getStockQty(), 'float goes through its shortest string, no binary noise');
        self::assertSame('2.5000', $p->setStockQty('2.5')->getStockQty());
        self::assertSame('1.2346', $p->setStockQty('1.23456')->getStockQty());
        self::assertSame('-3.0000', $p->setStockQty('-3')->getStockQty(), 'negative stock is possible (oversold)');
        self::assertNull($p->setStockQty(null)->getStockQty());
        self::assertNull($p->setStockQty('')->getStockQty());
    }

    public function testRejectsNonNumbers(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Product())->setStockQty('viele');
    }
}
