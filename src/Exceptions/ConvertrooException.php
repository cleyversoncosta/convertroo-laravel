<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Exceptions;

use RuntimeException;
use Throwable;

class ConvertrooException extends RuntimeException
{
    /**
     * @param  int  $status  HTTP status returned by Convertroo, or 0 when there was no response.
     * @param  array<string, mixed>  $errors  Validation errors returned by Convertroo, keyed by field.
     */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly array $errors = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }
}
