<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Domain;

use PDO;

final class OrderRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function add(Order $order): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'INSERT INTO orders (id, customer_name, customer_email, status, total_cents, currency, cancel_reason, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$order->id, $order->customerName, $order->customerEmail, $order->status()->value, $order->totalCents(),
                $order->currency, $order->cancelReason(), $order->createdAt, $order->updatedAt()]);

            $insertItem = $this->pdo->prepare(
                'INSERT INTO order_items (order_id, line_no, product_id, name, unit_price_cents, quantity) VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($order->items as $lineNo => $item) {
                $insertItem->execute([$order->id, $lineNo + 1, $item->productId, $item->name, $item->unitPriceCents, $item->quantity]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Persists a status change (call inside the consumer's transaction). */
    public function updateStatus(Order $order): void
    {
        $this->pdo->prepare('UPDATE orders SET status = ?, cancel_reason = ?, updated_at = ? WHERE id = ?')
            ->execute([$order->status()->value, $order->cancelReason(), $order->updatedAt(), $order->id]);
    }

    public function find(string $id): ?Order
    {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row ? Order::fromRows($row, $this->itemsFor([$id])[$id] ?? []) : null;
    }

    /** @return list<Order> newest first */
    public function latest(int $limit = 20): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM orders ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(100, $limit)));
        $stmt->execute();
        $rows = $stmt->fetchAll();
        $items = $this->itemsFor(array_column($rows, 'id'));

        return array_map(static fn (array $row) => Order::fromRows($row, $items[$row['id']] ?? []), $rows);
    }

    /**
     * @param list<string> $orderIds
     * @return array<string, list<array<string, mixed>>>
     */
    private function itemsFor(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $stmt = $this->pdo->prepare("SELECT * FROM order_items WHERE order_id IN ({$placeholders}) ORDER BY order_id, line_no");
        $stmt->execute($orderIds);
        $grouped = [];
        foreach ($stmt->fetchAll() as $row) {
            $grouped[$row['order_id']][] = $row;
        }

        return $grouped;
    }
}
