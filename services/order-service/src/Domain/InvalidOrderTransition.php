<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Domain;

final class InvalidOrderTransition extends \DomainException
{
    public static function between(OrderStatus $from, OrderStatus $to): self
    {
        return new self(sprintf('Cannot move order from %s to %s.', $from->value, $to->value));
    }
}
