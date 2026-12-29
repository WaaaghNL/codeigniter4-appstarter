<?php

declare(strict_types=1);

namespace App\Exceptions;

use CodeIgniter\Exceptions\RuntimeException;

/**
 * The input is not valid. Nothing was saved. The messages are safe to show to the user.
 */
final class InvalidUserInputException extends RuntimeException
{
    /**
     * @param array<array-key, string> $errors
     */
    public function __construct(private readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }

    /**
     * @return array<array-key, string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
