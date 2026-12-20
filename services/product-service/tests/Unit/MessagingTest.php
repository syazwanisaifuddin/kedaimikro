<?php

declare(strict_types=1);

namespace KedaiMikro\Product\Tests\Unit;

use KedaiMikro\Common\Messaging\Event;
use KedaiMikro\Common\Messaging\InMemoryEventBus;
use KedaiMikro\Common\Messaging\RoutingKey;
use KedaiMikro\Common\Support\RequestContext;
use PHPUnit\Framework\TestCase;

/** Covers the shared libs/php-common messaging primitives this service relies on. */
final class MessagingTest extends TestCase
{
    public function testRoutingKeyMatchingFollowsAmqpTopicRules(): void
    {
        self::assertTrue(RoutingKey::matches('order.created', 'order.created'));
        self::assertTrue(RoutingKey::matches('order.*', 'order.created'));
        self::assertFalse(RoutingKey::matches('order.*', 'order.item.added'));
        self::assertTrue(RoutingKey::matches('order.#', 'order.item.added'));
        self::assertTrue(RoutingKey::matches('#', 'stock.failed'));
        self::assertFalse(RoutingKey::matches('stock.*', 'order.created'));
    }

    public function testEventRoundTripsThroughJson(): void
    {
        $event = Event::create('order.created', ['orderId' => 'o1'], 'order-service', 'corr-9');
        $copy = Event::fromJson($event->toJson());

        self::assertEquals($event, $copy);
    }

    public function testEventInheritsCorrelationIdFromRequestContext(): void
    {
        RequestContext::setCorrelationId('from-http');
        try {
            self::assertSame('from-http', Event::create('x', [], 'test')->correlationId);
        } finally {
            RequestContext::reset();
        }
        $standalone = Event::create('x', [], 'test');
        self::assertSame($standalone->id, $standalone->correlationId, 'falls back to its own id');
    }

    public function testInMemoryBusOnlyDeliversToMatchingSubscribers(): void
    {
        $bus = new InMemoryEventBus();
        $received = [];
        $bus->subscribe('a', ['order.*'], function (Event $e) use (&$received) { $received[] = 'a:' . $e->type; });
        $bus->subscribe('b', ['stock.#'], function (Event $e) use (&$received) { $received[] = 'b:' . $e->type; });

        $bus->publish(Event::create('order.created', [], 't'));
        $bus->publish(Event::create('stock.failed', [], 't'));
        $bus->consume();

        self::assertSame(['a:order.created', 'b:stock.failed'], $received);
    }
}
