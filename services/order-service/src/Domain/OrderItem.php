<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Domain;

/** Line item with a price snapshot taken when the order was placed. */
final class OrderItem
{
    public function __construct(
        public readonly string $productId,
        public readonly string $name,
        public readonly int $unitPriceCents,
        public readonly int $quantity,
    ) {
        if ($quantity < 1) {
            throw new \DomainException('Quantity must be at least 1.');
        }
    }

    public function lineTotalCents(): int
    {
        return $this->unitPriceCents * $this->quantity;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'productId' => $this->productId,
            'name' => $this->name,
            'unitPriceCents' => $this->unitPriceCents,
            'quantity' => $this->quantity,
            'lineTotalCents' => $this->lineTotalCents(),
        ];
    }
}
