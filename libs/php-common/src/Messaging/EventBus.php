<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Messaging;

/**
 * Transport-agnostic publish/subscribe port.
 *
 * Semantics mirror a RabbitMQ topic exchange: every consumer group owns a
 * named queue bound to one or more routing keys ("order.*", "stock.#").
 * Delivery is at-least-once, so handlers MUST be idempotent.
 *
 * Implementations: AmqpEventBus (RabbitMQ), HttpEventBus (local dev broker),
 * InMemoryEventBus (tests).
 */
interface EventBus
{
    public function publish(Event $event): void;

    /**
     * Declare a durable queue bound to the given routing keys and register the handler.
     *
     * @param list<string>          $routingKeys
     * @param callable(Event): void $handler     throw to signal failure (message is retried / dead-lettered)
     */
    public function subscribe(string $queue, array $routingKeys, callable $handler): void;

    /**
     * Block and dispatch messages to subscribed handlers.
     *
     * @param callable(): bool|null $shouldStop polled between messages; return true to exit the loop
     */
    public function consume(?callable $shouldStop = null): void;
}
