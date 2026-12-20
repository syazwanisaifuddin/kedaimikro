<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Http;

final class ApiException extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function notFound(string $what): self
    {
        return new self(404, 'not_found', "{$what} not found.");
    }
}
