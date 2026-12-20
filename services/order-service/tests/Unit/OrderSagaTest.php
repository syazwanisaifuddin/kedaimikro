<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Tests\Unit;

use KedaiMikro\Common\Messaging\Event;
use KedaiMikro\Order\Application\PlaceOrder;
use KedaiMikro\Order\Domain\OrderStatus;
use KedaiMikro\Order\Tests\TestKernel;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class OrderSagaTest extends TestCase
{
    use TestKernel;

    protected function setUp(): void
    {
        $this->bootKernel();
        $this->kernel->registerConsumers();
    }

    private function place(): string
    {
        $order = (new PlaceOrder($this->kernel->orders(), $this->kernel->catalog, $this->bus, new NullLogger()))($this->validOrder());

        return $order->id;
    }

    public function testPlacingAnOrderPublishesOrderCreated(): void
    {
        $id = $this->place();

        $created = $this->bus->publishedOfType('order.created');
        self::assertCount(1, $created);
        self::assertSame($id, $created[0]->data['orderId']);
        self::assertSame([['productId' => self::KOPI, 'quantity' => 2], ['productId' => self::DODOL, 'quantity' => 1]], $created[0]->data['items']);
        self::assertSame(7280, $created[0]->data['totalCents']);
    }

    public function testStockReservedConfirmsOrder(): void
    {
        $id = $this->place();
        $this->bus->publish(Event::create('stock.reserved', ['orderId' => $id], 'product-service', 'corr-1'));
        $this->bus->consume();

        self::assertSame(OrderStatus::Confirmed, $this->kernel->orders()->find($id)->status());
        $confirmed = $this->bus->publishedOfType('order.confirmed');
        self::assertCount(1, $confirmed);
        self::assertSame('corr-1', $confirmed[0]->correlationId);
        self::assertSame('aisyah@example.com', $confirmed[0]->data['customer']['email']);
    }

    public function testStockFailedCancelsOrderWithReason(): void
    {
        $id = $this->place();
        $this->bus->publish(Event::create('stock.failed', ['orderId' => $id, 'reason' => 'Insufficient stock'], 'product-service'));
        $this->bus->consume();

        $order = $this->kernel->orders()->find($id);
        self::assertSame(OrderStatus::Cancelled, $order->status());
        self::assertSame('Insufficient stock', $order->cancelReason());
        self::assertCount(1, $this->bus->publishedOfType('order.cancelled'));
    }

    public function testDuplicateOutcomeEventIsProcessedOnce(): void
    {
        $id = $this->place();
        $event = Event::create('stock.reserved', ['orderId' => $id], 'product-service');
        $this->bus->publish($event);
        $this->bus->publish($event);
        $this->bus->consume();

        self::assertCount(1, $this->bus->publishedOfType('order.confirmed'));
    }

    public function testOutcomeForUnknownOrderIsIgnored(): void
    {
        $this->bus->publish(Event::create('stock.reserved', ['orderId' => 'missing'], 'product-service'));
        $this->bus->consume();

        self::assertCount(0, $this->bus->publishedOfType('order.confirmed'));
    }

    public function testLateConflictingOutcomeFailsLoudly(): void
    {
        $id = $this->place();
        $this->bus->publish(Event::create('stock.failed', ['orderId' => $id, 'reason' => 'x'], 'product-service'));
        $this->bus->consume();

        // A different event trying to confirm a cancelled order is a bug upstream: throw so the broker dead-letters it.
        $this->expectException(\DomainException::class);
        $this->bus->publish(Event::create('stock.reserved', ['orderId' => $id], 'product-service'));
        $this->bus->consume();
    }
}
