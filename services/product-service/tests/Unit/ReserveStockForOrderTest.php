<?php

declare(strict_types=1);

namespace KedaiMikro\Product\Tests\Unit;

use KedaiMikro\Common\Messaging\Event;
use KedaiMikro\Product\Domain\Product;
use KedaiMikro\Product\Tests\TestKernel;
use PHPUnit\Framework\TestCase;

final class ReserveStockForOrderTest extends TestCase
{
    use TestKernel;

    private Product $kopi;
    private Product $dodol;

    protected function setUp(): void
    {
        $this->bootKernel();
        $this->kernel->registerConsumers();
        $this->kopi = Product::create('KOPI', 'Kopi', '', 1890, 10);
        $this->dodol = Product::create('DODOL', 'Dodol', '', 3500, 1);
        $this->kernel->products()->add($this->kopi);
        $this->kernel->products()->add($this->dodol);
    }

    public function testReservesStockAndPublishesStockReserved(): void
    {
        $this->bus->publish($this->orderCreated('order-1', [[$this->kopi->id, 3], [$this->dodol->id, 1]]));
        $this->bus->consume();

        self::assertSame(7, $this->stockOf($this->kopi));
        self::assertSame(0, $this->stockOf($this->dodol));
        $reserved = $this->bus->publishedOfType('stock.reserved');
        self::assertCount(1, $reserved);
        self::assertSame('order-1', $reserved[0]->data['orderId']);
        self::assertSame('corr-order-1', $reserved[0]->correlationId, 'correlation id must flow through the saga');
    }

    public function testIsAllOrNothingWhenOneItemIsOutOfStock(): void
    {
        $this->bus->publish($this->orderCreated('order-2', [[$this->kopi->id, 2], [$this->dodol->id, 5]]));
        $this->bus->consume();

        self::assertSame(10, $this->stockOf($this->kopi), 'earlier line items must be rolled back');
        self::assertSame(1, $this->stockOf($this->dodol));
        $failed = $this->bus->publishedOfType('stock.failed');
        self::assertCount(1, $failed);
        self::assertStringContainsString('Insufficient stock for "Dodol"', $failed[0]->data['reason']);
    }

    public function testUnknownProductFails(): void
    {
        $this->bus->publish($this->orderCreated('order-3', [['00000000-0000-4000-8000-000000000000', 1]]));
        $this->bus->consume();

        self::assertCount(1, $this->bus->publishedOfType('stock.failed'));
    }

    public function testDuplicateDeliveryIsIgnored(): void
    {
        $event = $this->orderCreated('order-4', [[$this->kopi->id, 4]]);
        $this->bus->publish($event);
        $this->bus->publish($event); // at-least-once delivery: same event id twice
        $this->bus->consume();

        self::assertSame(6, $this->stockOf($this->kopi), 'stock must only be decremented once');
        self::assertCount(1, $this->bus->publishedOfType('stock.reserved'));
    }

    /** @param list<array{0: string, 1: int}> $lines */
    private function orderCreated(string $orderId, array $lines): Event
    {
        return Event::create('order.created', [
            'orderId' => $orderId,
            'items' => array_map(static fn (array $l) => ['productId' => $l[0], 'quantity' => $l[1]], $lines),
        ], 'order-service', 'corr-' . $orderId);
    }

    private function stockOf(Product $product): int
    {
        return $this->kernel->products()->find($product->id)->stock;
    }
}
