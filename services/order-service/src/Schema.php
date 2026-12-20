<?php

declare(strict_types=1);

namespace KedaiMikro\Order;

use KedaiMikro\Common\Database\ProcessedEvents;

/** Portable DDL (SQLite / PostgreSQL / MySQL). Owned exclusively by order-service. */
final class Schema
{
    /** @return list<string> */
    public static function statements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS orders (
                id VARCHAR(36) NOT NULL PRIMARY KEY,
                customer_name VARCHAR(120) NOT NULL,
                customer_email VARCHAR(190) NOT NULL,
                status VARCHAR(16) NOT NULL,
                total_cents INTEGER NOT NULL,
                currency VARCHAR(3) NOT NULL,
                cancel_reason VARCHAR(500) NULL,
                created_at VARCHAR(32) NOT NULL,
                updated_at VARCHAR(32) NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS order_items (
                order_id VARCHAR(36) NOT NULL REFERENCES orders (id),
                line_no INTEGER NOT NULL,
                product_id VARCHAR(36) NOT NULL,
                name VARCHAR(120) NOT NULL,
                unit_price_cents INTEGER NOT NULL,
                quantity INTEGER NOT NULL,
                PRIMARY KEY (order_id, line_no)
            )',
            ProcessedEvents::SCHEMA,
        ];
    }
}
