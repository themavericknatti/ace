<?php

namespace Ace\Exceptions;

use Exception;

/**
 * Thrown when a Gate / Policy check denies the current action (HTTP 403).
 */
class AuthorizationException extends Exception
{
    protected string $ability = '';
    protected mixed $model = null;

    public function __construct(
        string $message = 'This action is unauthorized.',
        int $code = 403,
        ?\Throwable $previous = null,
        string $ability = '',
        mixed $model = null
    ) {
        parent::__construct($message, $code, $previous);
        $this->ability = $ability;
        $this->model = $model;
    }

    public static function forAbility(string $ability, mixed $model = null, string $message = 'This action is unauthorized.'): self
    {
        return new self($message, 403, null, $ability, $model);
    }

    public function getAbility(): string
    {
        return $this->ability;
    }

    public function getModel(): mixed
    {
        return $this->model;
    }
}
