<?php

declare(strict_types=1);

namespace KedaiMikro\Product\Tests\Unit;

use KedaiMikro\Product\Domain\Product;
use PHPUnit\Framework\TestCase;

final class ProductTest extends TestCase
{
    public function testCreateNormalisesSkuAndDefaultsCurrency(): void
    {
        $product = Product::create(' kopi-250 ', ' Kopi ', 'desc', 1890, 5);

        self::assertSame('KOPI-250', $product->sku);
        self::assertSame('Kopi', $product->name);
        self::assertSame('MYR', $product->currency);
        self::assertTrue($product->toArray()['inStock']);
    }

    public function testRejectsNonPositivePrice(): void
    {
        $this->expectException(\DomainException::class);
        Product::create('SKU-1', 'Name', '', 0, 1);
    }

    public function testRejectsNegativeStock(): void
    {
        $this->expectException(\DomainException::class);
        Product::create('SKU-1', 'Name', '', 100, -1);
    }
}
