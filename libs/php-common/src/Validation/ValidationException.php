<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Validation;

final class ValidationException extends \InvalidArgumentException
{
    /** @param array<string, string> $errors field => message */
    public function __construct(private readonly array $errors)
    {
        parent::__construct('The given data was invalid.');
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
