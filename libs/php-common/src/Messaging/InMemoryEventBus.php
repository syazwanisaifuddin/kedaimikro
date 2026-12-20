<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Messaging;

/**
 * Synchronous, in-process bus for unit/integration tests.
 * Published events are recorded and queued for matching subscribers;
 * consume() drains the queues (handlers may publish further events).
 */
final class InMemoryEventBus implements EventBus
{
    /** @var list<Event> */
    public array $published = [];

    /** @var array<string, array{keys: list<string>, handler: callable, pending: list<Event>}> */
    private array $queues = [];

    public function publish(Event $event): void
    {
        $this->published[] = $event;
        foreach ($this->queues as &$queue) {
            foreach ($queue['keys'] as $key) {
                if (RoutingKey::matches($key, $event->type)) {
                    $queue['pending'][] = $event;
                    break;
                }
            }
        }
    }

    public function subscribe(string $queue, array $routingKeys, callable $handler): void
    {
        $this->queues[$queue] = ['keys' => $routingKeys, 'handler' => $handler, 'pending' => []];
    }

    public function consume(?callable $shouldStop = null): void
    {
        do {
            $delivered = false;
            foreach (array_keys($this->queues) as $name) {
                while ($this->queues[$name]['pending'] !== []) {
                    $event = array_shift($this->queues[$name]['pending']);
                    ($this->queues[$name]['handler'])($event);
                    $delivered = true;
                    if ($shouldStop !== null && $shouldStop()) {
                        return;
                    }
                }
            }
        } while ($delivered);
    }

    /** @return list<Event> */
    public function publishedOfType(string $type): array
    {
        return array_values(array_filter($this->published, static fn (Event $e) => $e->type === $type));
    }
}
