<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Domain;

/** Port used to snapshot product name & price when an order is placed. */
interface ProductCatalog
{
    public function find(string $productId): ?CatalogProduct;
}
