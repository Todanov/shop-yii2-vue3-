<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class ValidationException extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(private array $errors)
    {
        parent::__construct('Ошибка валидации запроса');
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
