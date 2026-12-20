<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Application;

use KedaiMikro\Common\Database\ProcessedEvents;
use KedaiMikro\Common\Messaging\Event;
use KedaiMikro\Common\Messaging\EventBus;
use KedaiMikro\Common\Support\Clock;
use KedaiMikro\Order\Domain\Order;
use KedaiMikro\Order\Domain\OrderRepository;
use PDO;
use Psr\Log\LoggerInterface;

/**
 * Saga step: completes the order once product-service has answered.
 *   stock.reserved → CONFIRMED, publishes order.confirmed
 *   stock.failed   → CANCELLED, publishes order.cancelled
 * Idempotent via processed_events + the aggregate's own state machine.
 */
final class HandleStockOutcome
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly OrderRepository $orders,
        private readonly EventBus $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(Event $event): void
    {
        $orderId = (string) ($event->data['orderId'] ?? '');

        $this->pdo->beginTransaction();
        try {
            if (!(new ProcessedEvents($this->pdo))->markProcessed($event->id, $event->type, Clock::now())) {
                $this->pdo->commit();
                $this->logger->info('Duplicate event ignored', ['eventId' => $event->id, 'orderId' => $orderId]);

                return;
            }
            $order = $this->orders->find($orderId);
            if ($order === null) {
                $this->pdo->commit();
                $this->logger->warning('Stock outcome for unknown order', ['orderId' => $orderId, 'type' => $event->type]);

                return;
            }
            $changed = $event->type === 'stock.reserved'
                ? $order->confirm()
                : $order->cancel((string) ($event->data['reason'] ?? 'Stock could not be reserved.'));
            if ($changed) {
                $this->orders->updateStatus($order);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        if ($changed) {
            $this->bus->publish($this->outcomeEvent($order, $event->correlationId));
            $this->logger->info('Order ' . strtolower($order->status()->value), ['orderId' => $orderId]);
        }
    }

    private function outcomeEvent(Order $order, string $correlationId): Event
    {
        $type = $order->cancelReason() === null ? 'order.confirmed' : 'order.cancelled';

        return Event::create($type, [
            'orderId' => $order->id,
            'status' => $order->status()->value,
            'customer' => ['name' => $order->customerName, 'email' => $order->customerEmail],
            'totalCents' => $order->totalCents(),
            'currency' => $order->currency,
            'reason' => $order->cancelReason(),
        ], PlaceOrder::SOURCE, $correlationId);
    }
}
