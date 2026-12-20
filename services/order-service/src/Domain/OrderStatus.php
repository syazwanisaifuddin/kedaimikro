<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Domain;

enum OrderStatus: string
{
    case Pending = 'PENDING';
    case Confirmed = 'CONFIRMED';
    case Cancelled = 'CANCELLED';

    public function isFinal(): bool
    {
        return $this !== self::Pending;
    }
}
