<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Messaging;

use KedaiMikro\Common\Support\RequestContext;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Adapter for the tiny local dev broker (tools/dev-broker), which emulates a
 * RabbitMQ topic exchange over HTTP so the whole system runs with plain
 * `php -S` + `node` processes and no Docker.
 *
 * Protocol: POST /publish, PUT /queues/{q}, GET /queues/{q}/messages (long-poll), POST /queues/{q}/ack|nack.
 */
final class HttpEventBus implements EventBus
{
    /** @var array<string, callable> */
    private array $handlers = [];

    public function __construct(
        private readonly string $brokerUrl,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly int $waitMs = 5000,
    ) {
    }

    public function publish(Event $event): void
    {
        $this->request('POST', '/publish', ['routingKey' => $event->type, 'message' => $event->toArray()]);
    }

    public function subscribe(string $queue, array $routingKeys, callable $handler): void
    {
        $this->request('PUT', '/queues/' . rawurlencode($queue), ['bindings' => array_values($routingKeys)]);
        $this->handlers[$queue] = $handler;
    }

    public function consume(?callable $shouldStop = null): void
    {
        while ($shouldStop === null || !$shouldStop()) {
            foreach ($this->handlers as $queue => $handler) {
                try {
                    $batch = $this->request('GET', sprintf('/queues/%s/messages?max=10&waitMs=%d', rawurlencode($queue), $this->waitMs));
                } catch (\RuntimeException $e) {
                    $this->logger->warning('Broker unreachable, retrying', ['error' => $e->getMessage()]);
                    sleep(1);
                    continue;
                }
                foreach ($batch['messages'] ?? [] as $delivery) {
                    $this->dispatch($queue, $handler, $delivery);
                }
            }
        }
    }

    /** @param array{deliveryTag: string, message: array<string, mixed>} $delivery */
    private function dispatch(string $queue, callable $handler, array $delivery): void
    {
        $event = Event::fromArray($delivery['message']);
        RequestContext::setCorrelationId($event->correlationId);
        try {
            $handler($event);
            $this->request('POST', '/queues/' . rawurlencode($queue) . '/ack', ['deliveryTag' => $delivery['deliveryTag']]);
        } catch (\Throwable $e) {
            $this->logger->error('Handler failed, message will be redelivered', ['eventId' => $event->id, 'type' => $event->type, 'exception' => $e]);
            $this->request('POST', '/queues/' . rawurlencode($queue) . '/nack', ['deliveryTag' => $delivery['deliveryTag']]);
        } finally {
            RequestContext::reset();
        }
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
            'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
            'timeout' => ($this->waitMs / 1000) + 5,
            'ignore_errors' => true,
        ]]);
        $response = @file_get_contents(rtrim($this->brokerUrl, '/') . $path, false, $context);
        if ($response === false) {
            throw new \RuntimeException("Dev broker request failed: {$method} {$path}");
        }
        $status = (int) preg_replace('/^HTTP\/\S+ (\d+).*/', '$1', $http_response_header[0] ?? 'HTTP/1.1 500');
        if ($status >= 400) {
            throw new \RuntimeException("Dev broker returned {$status} for {$method} {$path}: {$response}");
        }

        return $response === '' ? [] : (array) json_decode($response, true);
    }
}
