<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Messaging;

use KedaiMikro\Common\Support\RequestContext;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * RabbitMQ adapter (production / docker-compose).
 *
 * Topology:
 *   exchange "kedaimikro.events" (topic, durable)
 *     └─ queue "<service>" (durable, bound to routing keys, dead-letters to "kedaimikro.dlx")
 *   exchange "kedaimikro.dlx" (fanout) └─ queue "kedaimikro.dead-letters"
 *
 * Messages are persistent and acknowledged manually after the handler succeeds.
 */
final class AmqpEventBus implements EventBus
{
    public const EXCHANGE = 'kedaimikro.events';
    public const DLX = 'kedaimikro.dlx';

    private ?AMQPStreamConnection $connection = null;
    private ?AMQPChannel $channel = null;

    public function __construct(
        private readonly string $url,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function publish(Event $event): void
    {
        $message = new AMQPMessage($event->toJson(), [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'message_id' => $event->id,
            'correlation_id' => $event->correlationId,
            'type' => $event->type,
            'app_id' => $event->source,
        ]);
        $this->channel()->basic_publish($message, self::EXCHANGE, $event->type);
    }

    public function subscribe(string $queue, array $routingKeys, callable $handler): void
    {
        $channel = $this->channel();
        $channel->queue_declare($queue, false, true, false, false, false, new AMQPTable([
            'x-dead-letter-exchange' => self::DLX,
        ]));
        foreach ($routingKeys as $key) {
            $channel->queue_bind($queue, self::EXCHANGE, $key);
        }
        $channel->basic_qos(0, 10, false);
        $channel->basic_consume($queue, $queue . '@' . gethostname(), false, false, false, false,
            function (AMQPMessage $message) use ($handler): void {
                $event = Event::fromJson($message->getBody());
                RequestContext::setCorrelationId($event->correlationId);
                try {
                    $handler($event);
                    $message->ack();
                } catch (\Throwable $e) {
                    // Redelivered once; on the second failure the message goes to the dead-letter queue.
                    $requeue = !$message->isRedelivered();
                    $this->logger->error('Handler failed', ['eventId' => $event->id, 'type' => $event->type, 'requeue' => $requeue, 'exception' => $e]);
                    $message->nack($requeue);
                } finally {
                    RequestContext::reset();
                }
            });
    }

    public function consume(?callable $shouldStop = null): void
    {
        $channel = $this->channel();
        while ($channel->is_consuming() && ($shouldStop === null || !$shouldStop())) {
            try {
                $channel->wait(null, false, 5);
            } catch (AMQPTimeoutException) {
                // idle tick: lets $shouldStop be evaluated
            }
        }
    }

    public function __destruct()
    {
        try {
            $this->channel?->close();
            $this->connection?->close();
        } catch (\Throwable) {
        }
    }

    private function channel(): AMQPChannel
    {
        if ($this->channel !== null) {
            return $this->channel;
        }
        $parts = parse_url($this->url) ?: [];
        $this->connection = new AMQPStreamConnection(
            $parts['host'] ?? 'localhost',
            $parts['port'] ?? 5672,
            urldecode($parts['user'] ?? 'guest'),
            urldecode($parts['pass'] ?? 'guest'),
            isset($parts['path']) && $parts['path'] !== '/' ? urldecode(substr($parts['path'], 1)) : '/',
        );
        $this->channel = $this->connection->channel();
        $this->channel->exchange_declare(self::EXCHANGE, 'topic', false, true, false);
        $this->channel->exchange_declare(self::DLX, 'fanout', false, true, false);
        $this->channel->queue_declare('kedaimikro.dead-letters', false, true, false, false);
        $this->channel->queue_bind('kedaimikro.dead-letters', self::DLX);

        return $this->channel;
    }
}
