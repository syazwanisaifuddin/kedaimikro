<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Database;

use PDO;

/**
 * Idempotent-consumer helper backed by a `processed_events` table.
 *
 * Call markProcessed() inside the same transaction as the side effects:
 * it returns false when the event id was already handled, so a redelivered
 * message becomes a no-op. The primary key makes this safe under concurrency.
 */
final class ProcessedEvents
{
    public const SCHEMA = 'CREATE TABLE IF NOT EXISTS processed_events (
        event_id VARCHAR(36) NOT NULL PRIMARY KEY,
        event_type VARCHAR(64) NOT NULL,
        processed_at VARCHAR(32) NOT NULL
    )';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function markProcessed(string $eventId, string $eventType, string $at): bool
    {
        $check = $this->pdo->prepare('SELECT 1 FROM processed_events WHERE event_id = ?');
        $check->execute([$eventId]);
        if ($check->fetchColumn() !== false) {
            return false;
        }
        $this->pdo->prepare('INSERT INTO processed_events (event_id, event_type, processed_at) VALUES (?, ?, ?)')
            ->execute([$eventId, $eventType, $at]);

        return true;
    }
}
