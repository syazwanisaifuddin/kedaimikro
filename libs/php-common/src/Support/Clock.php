<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Support;

final class Clock
{
    /** ISO-8601 UTC timestamp with milliseconds, e.g. 2026-12-20T10:15:30.123Z */
    public static function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    }
}
