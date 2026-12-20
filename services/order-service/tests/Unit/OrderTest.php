<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Tests\Unit;

use KedaiMikro\Order\Domain\InvalidOrderTransition;
use KedaiMikro\Order\Domain\Order;
use KedaiMikro\Order\Domain\OrderItem;
use KedaiMikro\Order\Domain\OrderStatus;
use PHPUnit\Framework\TestCase;

final class OrderTest extends TestCase
{
    private function order(): Order
    {
        return Order::place('Aisyah', 'AISYAH@example.com', [
            new OrderItem('p1', 'Kopi', 1890, 2),
            new OrderItem('p2', 'Dodol', 3500, 1),
        ]);
    }

    public function testNewOrderIsPendingWithComputedTotal(): void
    {
        $order = $this->order();

        self::assertSame(OrderStatus::Pending, $order->status());
        self::assertSame(1890 * 2 + 3500, $order->totalCents());
        self::assertSame('aisyah@example.com', $order->customerEmail);
    }

    public function testConfirmIsIdempotent(): void
    {
        $order = $this->order();

        self::assertTrue($order->confirm());
        self::assertFalse($order->confirm(), 'second confirm is a no-op');
        self::assertSame(OrderStatus::Confirmed, $order->status());
    }

    public function testCancelStoresReason(): void
    {
        $order = $this->order();
        $order->cancel('Out of stock');

        self::assertSame(OrderStatus::Cancelled, $order->status());
        self::assertSame('Out of stock', $order->cancelReason());
    }

    public function testCannotConfirmACancelledOrder(): void
    {
        $order = $this->order();
        $order->cancel('Out of stock');

        $this->expectException(InvalidOrderTransition::class);
        $order->confirm();
    }

    public function testOrderNeedsItemsAndPositiveQuantity(): void
    {
        $this->expectException(\DomainException::class);
        Order::place('A', 'a@example.com', []);
    }

    public function testItemRejectsZeroQuantity(): void
    {
        $this->expectException(\DomainException::class);
        new OrderItem('p1', 'Kopi', 100, 0);
    }
}
