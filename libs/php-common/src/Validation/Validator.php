<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Validation;

/**
 * Tiny, dependency-free validator. Each rule appends an error for the field
 * (first error wins). Call validate() at the end to throw if anything failed.
 */
final class Validator
{
    /** @var array<string, string> */
    private array $errors = [];

    /** @param array<string, mixed> $data */
    public function __construct(private readonly array $data)
    {
    }

    /** @param array<string, mixed> $data */
    public static function make(array $data): self
    {
        return new self($data);
    }

    public function required(string $field): self
    {
        $value = $this->data[$field] ?? null;
        if ($value === null || (is_string($value) && trim($value) === '')) {
            $this->fail($field, 'is required');
        }

        return $this;
    }

    public function string(string $field, int $min = 0, int $max = 255): self
    {
        if (!$this->present($field)) {
            return $this;
        }
        $value = $this->data[$field];
        if (!is_string($value)) {
            return $this->fail($field, 'must be a string');
        }
        $length = mb_strlen(trim($value));
        if ($length < $min || $length > $max) {
            $this->fail($field, sprintf('must be between %d and %d characters', $min, $max));
        }

        return $this;
    }

    public function integer(string $field, ?int $min = null, ?int $max = null): self
    {
        if (!$this->present($field)) {
            return $this;
        }
        $value = $this->data[$field];
        if (!is_int($value)) {
            return $this->fail($field, 'must be an integer');
        }
        if ($min !== null && $value < $min) {
            return $this->fail($field, sprintf('must be at least %d', $min));
        }
        if ($max !== null && $value > $max) {
            $this->fail($field, sprintf('must be at most %d', $max));
        }

        return $this;
    }

    public function email(string $field): self
    {
        if ($this->present($field) && filter_var($this->data[$field], FILTER_VALIDATE_EMAIL) === false) {
            $this->fail($field, 'must be a valid email address');
        }

        return $this;
    }

    public function regex(string $field, string $pattern, string $message): self
    {
        if ($this->present($field) && (!is_string($this->data[$field]) || !preg_match($pattern, $this->data[$field]))) {
            $this->fail($field, $message);
        }

        return $this;
    }

    /** Add a custom error (useful for nested structures). */
    public function fail(string $field, string $message): self
    {
        $this->errors[$field] ??= sprintf('%s %s.', $field, $message);

        return $this;
    }

    public function passes(): bool
    {
        return $this->errors === [];
    }

    /** @throws ValidationException */
    public function validate(): void
    {
        if ($this->errors !== []) {
            throw new ValidationException($this->errors);
        }
    }

    private function present(string $field): bool
    {
        return array_key_exists($field, $this->data) && $this->data[$field] !== null && !isset($this->errors[$field]);
    }
}
