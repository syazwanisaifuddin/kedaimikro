<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Domain;

/** Read-only view of a product, as seen from the order service. */
final class CatalogProduct
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly int $priceCents,
        public readonly string $currency,
    ) {
    }
}
