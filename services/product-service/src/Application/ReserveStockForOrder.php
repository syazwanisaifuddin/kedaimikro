<?php

declare(strict_types=1);

namespace KedaiMikro\Product\Application;

use KedaiMikro\Common\Database\ProcessedEvents;
use KedaiMikro\Common\Messaging\Event;
use KedaiMikro\Common\Messaging\EventBus;
use KedaiMikro\Common\Support\Clock;
use KedaiMikro\Product\Domain\ProductRepository;
use PDO;
use Psr\Log\LoggerInterface;

/**
 * Saga participant: reacts to `order.created`.
 *
 * All-or-nothing: either every line item is reserved (stock decremented) and
 * `stock.reserved` is published, or nothing changes and `stock.failed` is published.
 * Idempotent: a redelivered event id is detected via `processed_events` and ignored.
 */
final class ReserveStockForOrder
{
    public const SOURCE = 'product-service';

    public function __construct(
        private readonly PDO $pdo,
        private readonly ProductRepository $products,
        private readonly EventBus $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(Event $event): void
    {
        $orderId = (string) ($event->data['orderId'] ?? '');
        $items = (array) ($event->data['items'] ?? []);

        $this->pdo->beginTransaction();
        try {
            if (!(new ProcessedEvents($this->pdo))->markProcessed($event->id, $event->type, Clock::now())) {
                $this->pdo->commit();
                $this->logger->info('Duplicate event ignored', ['eventId' => $event->id, 'orderId' => $orderId]);

                return;
            }

            $this->pdo->exec('SAVEPOINT reserve_stock');
            $failure = $this->reserve($items);
            if ($failure !== null) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT reserve_stock');
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $outcome = $failure === null
            ? Event::create('stock.reserved', ['orderId' => $orderId, 'items' => $items], self::SOURCE, $event->correlationId)
            : Event::create('stock.failed', ['orderId' => $orderId, 'reason' => $failure], self::SOURCE, $event->correlationId);
        $this->bus->publish($outcome);

        $this->logger->info($outcome->type, ['orderId' => $orderId, 'reason' => $failure]);
    }

    /**
     * @param array<int, mixed> $items
     * @return string|null failure reason, or null when everything was reserved
     */
    private function reserve(array $items): ?string
    {
        if ($items === []) {
            return 'Order has no items.';
        }
        foreach ($items as $item) {
            $productId = (string) ($item['productId'] ?? '');
            $quantity = (int) ($item['quantity'] ?? 0);
            $product = $this->products->find($productId);
            if ($product === null) {
                return "Product {$productId} does not exist.";
            }
            if ($quantity <= 0 || !$this->products->tryDecrement($productId, $quantity)) {
                return sprintf('Insufficient stock for "%s" (requested %d, available %d).', $product->name, $quantity, $product->stock);
            }
        }

        return null;
    }
}
