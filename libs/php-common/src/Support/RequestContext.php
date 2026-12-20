<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Support;

/**
 * Holds the correlation id of the unit of work currently being processed
 * (an HTTP request or a consumed event) so that logs and outgoing events
 * can carry it without threading it through every method call.
 */
final class RequestContext
{
    private static ?string $correlationId = null;

    public static function setCorrelationId(?string $id): void
    {
        self::$correlationId = $id;
    }

    public static function correlationId(): ?string
    {
        return self::$correlationId;
    }

    public static function reset(): void
    {
        self::$correlationId = null;
    }
}
