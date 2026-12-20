<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Messaging;

use Psr\Log\LoggerInterface;

/**
 * Chooses the transport from the environment:
 *   EVENT_BUS=amqp   AMQP_URL=amqp://guest:guest@rabbitmq:5672/   (docker-compose)
 *   EVENT_BUS=http   DEV_BROKER_URL=http://127.0.0.1:8090          (local, no docker)
 *   EVENT_BUS=memory                                              (tests)
 */
final class EventBusFactory
{
    public static function fromEnv(LoggerInterface $logger): EventBus
    {
        $driver = getenv('EVENT_BUS') ?: 'http';

        return match ($driver) {
            'amqp' => new AmqpEventBus(getenv('AMQP_URL') ?: 'amqp://guest:guest@localhost:5672/', $logger),
            'http' => new HttpEventBus(getenv('DEV_BROKER_URL') ?: 'http://127.0.0.1:8090', $logger),
            'memory' => new InMemoryEventBus(),
            default => throw new \InvalidArgumentException("Unknown EVENT_BUS driver '{$driver}'."),
        };
    }
}
