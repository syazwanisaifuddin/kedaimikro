<?php

declare(strict_types=1);

namespace KedaiMikro\Product\Domain;

use KedaiMikro\Common\Support\Clock;
use KedaiMikro\Common\Support\Uuid;

final class Product
{
    public function __construct(
        public readonly string $id,
        public readonly string $sku,
        public readonly string $name,
        public readonly string $description,
        public readonly int $priceCents,
        public readonly string $currency,
        public readonly int $stock,
        public readonly string $createdAt,
        public readonly string $updatedAt,
    ) {
        if ($priceCents <= 0) {
            throw new \DomainException('Price must be positive.');
        }
        if ($stock < 0) {
            throw new \DomainException('Stock cannot be negative.');
        }
    }

    public static function create(string $sku, string $name, string $description, int $priceCents, int $stock, string $currency = 'MYR'): self
    {
        $now = Clock::now();

        return new self(Uuid::v4(), strtoupper(trim($sku)), trim($name), trim($description), $priceCents, $currency, $stock, $now, $now);
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['id'], (string) $row['sku'], (string) $row['name'], (string) $row['description'],
            (int) $row['price_cents'], (string) $row['currency'], (int) $row['stock'],
            (string) $row['created_at'], (string) $row['updated_at'],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name' => $this->name,
            'description' => $this->description,
            'priceCents' => $this->priceCents,
            'currency' => $this->currency,
            'stock' => $this->stock,
            'inStock' => $this->stock > 0,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
