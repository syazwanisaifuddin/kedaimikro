<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Messaging;

use KedaiMikro\Common\Support\Clock;
use KedaiMikro\Common\Support\RequestContext;
use KedaiMikro\Common\Support\Uuid;

/**
 * Immutable event envelope shared by every service (PHP and Node use the same JSON shape):
 *
 *   { "id", "type", "occurredAt", "correlationId", "source", "data": { ... } }
 *
 * The event type doubles as the routing key (e.g. "order.created").
 */
final class Event
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly array $data,
        public readonly string $source,
        public readonly string $correlationId,
        public readonly string $occurredAt,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function create(string $type, array $data, string $source, ?string $correlationId = null): self
    {
        $id = Uuid::v4();

        return new self(
            $id,
            $type,
            $data,
            $source,
            $correlationId ?? RequestContext::correlationId() ?? $id,
            Clock::now(),
        );
    }

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        foreach (['id', 'type', 'data'] as $key) {
            if (!array_key_exists($key, $payload)) {
                throw new \InvalidArgumentException("Event payload is missing '{$key}'.");
            }
        }

        return new self(
            (string) $payload['id'],
            (string) $payload['type'],
            (array) $payload['data'],
            (string) ($payload['source'] ?? 'unknown'),
            (string) ($payload['correlationId'] ?? $payload['id']),
            (string) ($payload['occurredAt'] ?? Clock::now()),
        );
    }

    public static function fromJson(string $json): self
    {
        return self::fromArray((array) json_decode($json, true, 512, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'occurredAt' => $this->occurredAt,
            'correlationId' => $this->correlationId,
            'source' => $this->source,
            'data' => $this->data,
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
