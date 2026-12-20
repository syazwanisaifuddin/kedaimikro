<?php

declare(strict_types=1);

namespace KedaiMikro\Product;

use KedaiMikro\Common\Database\ProcessedEvents;

/** Portable DDL (SQLite / PostgreSQL / MySQL). This service owns these tables; nobody else touches them. */
final class Schema
{
    /** @return list<string> */
    public static function statements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS products (
                id VARCHAR(36) NOT NULL PRIMARY KEY,
                sku VARCHAR(40) NOT NULL UNIQUE,
                name VARCHAR(120) NOT NULL,
                description VARCHAR(500) NOT NULL,
                price_cents INTEGER NOT NULL CHECK (price_cents > 0),
                currency VARCHAR(3) NOT NULL,
                stock INTEGER NOT NULL CHECK (stock >= 0),
                created_at VARCHAR(32) NOT NULL,
                updated_at VARCHAR(32) NOT NULL
            )',
            ProcessedEvents::SCHEMA,
        ];
    }
}
