<?php

declare(strict_types=1);

namespace KedaiMikro\Product\Domain;

use KedaiMikro\Common\Support\Clock;
use PDO;

final class ProductRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<Product> */
    public function all(): array
    {
        $rows = $this->pdo->query('SELECT * FROM products ORDER BY name')->fetchAll();

        return array_map(Product::fromRow(...), $rows);
    }

    public function find(string $id): ?Product
    {
        $stmt = $this->pdo->prepare('SELECT * FROM products WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row ? Product::fromRow($row) : null;
    }

    public function skuExists(string $sku): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM products WHERE sku = ?');
        $stmt->execute([strtoupper($sku)]);

        return $stmt->fetchColumn() !== false;
    }

    public function add(Product $p): void
    {
        $this->pdo->prepare(
            'INSERT INTO products (id, sku, name, description, price_cents, currency, stock, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$p->id, $p->sku, $p->name, $p->description, $p->priceCents, $p->currency, $p->stock, $p->createdAt, $p->updatedAt]);
    }

    public function restock(string $id, int $quantity): void
    {
        $this->pdo->prepare('UPDATE products SET stock = stock + ?, updated_at = ? WHERE id = ?')
            ->execute([$quantity, Clock::now(), $id]);
    }

    /**
     * Atomically decrement stock only if enough is available.
     * The conditional UPDATE is the concurrency guard: no read-modify-write race.
     */
    public function tryDecrement(string $id, int $quantity): bool
    {
        $stmt = $this->pdo->prepare('UPDATE products SET stock = stock - ?, updated_at = ? WHERE id = ? AND stock >= ?');
        $stmt->execute([$quantity, Clock::now(), $id, $quantity]);

        return $stmt->rowCount() === 1;
    }
}
