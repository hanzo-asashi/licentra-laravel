<?php

declare(strict_types=1);

namespace Licentra\LicentraLaravel\Exceptions;

use RuntimeException;
use Throwable;

class LicentraApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $errors
     * @param  array<string, mixed>  $responseBody
     */
    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly array $errors = [],
        public readonly array $responseBody = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
