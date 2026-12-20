<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Infrastructure;

use KedaiMikro\Order\Domain\CatalogProduct;
use KedaiMikro\Order\Domain\ProductCatalog;

final class InMemoryProductCatalog implements ProductCatalog
{
    /** @var array<string, CatalogProduct> */
    private array $products = [];

    public function add(CatalogProduct $product): self
    {
        $this->products[$product->id] = $product;

        return $this;
    }

    public function find(string $productId): ?CatalogProduct
    {
        return $this->products[$productId] ?? null;
    }
}
